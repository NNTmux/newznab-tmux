//! One NNTP connection. See the crate docs for how PHP's `NNTPService` maps onto it.

use std::time::Duration;

use nntmux_core::config::{NntpServerConfig, TlsConfig};
use rustls_pki_types::ServerName;
use tokio::io::{AsyncBufReadExt, AsyncRead, AsyncWrite, AsyncWriteExt, BufReader};
use tokio::net::TcpStream;
use tokio::time::timeout;

use crate::compressed::read_compressed_lines;
use crate::error::{NntpError, Result};
use crate::overview::{self, OverviewRecord};
use crate::response::{Status, code};
use crate::tls;

/// `doConnect()` uses a 5 second connect timeout.
const CONNECT_TIMEOUT: Duration = Duration::from_secs(5);
/// `doConnect()` sleeps 0.4 seconds between attempts.
const RETRY_BACKOFF: Duration = Duration::from_millis(400);

/// Everything a connection needs. Built from the `NNTP_*` config and the ingestion
/// settings (`nntp_retries`).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ClientSettings {
    pub host: String,
    pub port: u16,
    /// TLS on the connection (`NNTP_SSLENABLED`).
    pub tls: bool,
    pub tls_config: TlsConfig,
    /// Empty means the server needs no login.
    pub username: String,
    pub password: String,
    pub connect_timeout: Duration,
    pub socket_timeout: Duration,
    /// Total connection attempts. Values below one are treated as one.
    pub attempts: u32,
    pub retry_backoff: Duration,
    /// Request `XFEATURE COMPRESS GZIP` for overviews (`NNTP_COMPRESSED_HEADERS`).
    pub compressed_overview: bool,
}

impl ClientSettings {
    #[must_use]
    pub fn from_config(
        server: &NntpServerConfig,
        tls_config: &TlsConfig,
        attempts: u32,
        compressed_overview: bool,
    ) -> Self {
        Self {
            host: server.server.clone(),
            port: server.port(),
            tls: server.ssl,
            tls_config: tls_config.clone(),
            username: server.username.clone(),
            password: server.password.clone(),
            connect_timeout: CONNECT_TIMEOUT,
            socket_timeout: Duration::from_secs(server.socket_timeout_secs),
            attempts,
            retry_backoff: RETRY_BACKOFF,
            compressed_overview,
        }
    }
}

/// One line of `LIST ACTIVE`.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ActiveGroup {
    pub name: String,
    pub high: u64,
    pub low: u64,
    /// `y`, `n`, `m` or a server-specific flag, as sent.
    pub status: String,
}

/// The reply to `GROUP`.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct GroupSummary {
    pub count: u64,
    pub first: u64,
    pub last: u64,
}

trait Transport: AsyncRead + AsyncWrite + Unpin + Send + Sync {}

impl<T: AsyncRead + AsyncWrite + Unpin + Send + Sync> Transport for T {}

pub struct NntpClient {
    settings: ClientSettings,
    stream: BufReader<Box<dyn Transport>>,
    posting_allowed: bool,
    group: Option<String>,
    overview_format: Option<Vec<String>>,
    compression_wanted: bool,
    compression_supported: bool,
    compression_active: bool,
}

impl NntpClient {
    /// Connect, read the greeting and log in. Retries follow `doConnect()`: any
    /// retryable failure waits [`ClientSettings::retry_backoff`] and tries again,
    /// until `attempts` is used up.
    pub async fn connect(settings: ClientSettings) -> Result<Self> {
        let attempts = settings.attempts.max(1);
        let mut attempt = 1;
        loop {
            match Self::open(settings.clone()).await {
                Ok(client) => return Ok(client),
                Err(err) if err.is_retryable() && attempt < attempts => {
                    attempt += 1;
                    tokio::time::sleep(settings.retry_backoff).await;
                }
                Err(err) => return Err(err),
            }
        }
    }

    /// Whether the greeting allowed posting (`200`) rather than read-only (`201`).
    #[must_use]
    pub fn posting_allowed(&self) -> bool {
        self.posting_allowed
    }

    /// The group selected by the last successful [`Self::select_group`].
    #[must_use]
    pub fn group(&self) -> Option<&str> {
        self.group.as_deref()
    }

    /// `GROUP`. A `411` returns [`NntpError::NoSuchGroup`]; the caller decides whether
    /// to mark the group inactive.
    pub async fn select_group(&mut self, group: &str) -> Result<GroupSummary> {
        validate_token("group name", group)?;
        let status = self.command(&format!("GROUP {group}")).await?;
        match status.code {
            code::GROUP_SELECTED => {
                let summary = parse_group_summary(&status)?;
                self.group = Some(group.to_owned());
                Ok(summary)
            }
            code::NO_SUCH_GROUP => Err(NntpError::NoSuchGroup(group.to_owned())),
            _ => Err(unexpected(status)),
        }
    }

    /// `LIST ACTIVE`: every group the server carries. Lines that don't have a name, two
    /// article numbers and a status are skipped, so one odd entry can't fail the whole list.
    pub async fn list_active(&mut self) -> Result<Vec<ActiveGroup>> {
        let status = self.command("LIST ACTIVE").await?;
        if status.code != code::LIST_FOLLOWS {
            return Err(unexpected(status));
        }
        let lines = self.read_multiline().await?;
        Ok(lines
            .iter()
            .filter_map(|line| parse_active_line(line))
            .collect())
    }

    /// The field names of `LIST OVERVIEW.FMT`, fetched once per connection.
    pub async fn overview_format(&mut self) -> Result<&[String]> {
        if self.overview_format.is_none() {
            let status = self.command("LIST OVERVIEW.FMT").await?;
            if status.code != code::LIST_FOLLOWS {
                return Err(unexpected(status));
            }
            let lines = self.read_multiline().await?;
            self.overview_format = Some(
                lines
                    .iter()
                    .map(|line| overview::field_name(line))
                    .filter(|name| !name.is_empty())
                    .collect(),
            );
        }
        Ok(self.overview_format.as_deref().unwrap_or_default())
    }

    /// `XOVER range` for the selected group.
    ///
    /// Compression is requested once per connection when it is enabled. Two failures
    /// are retried. If a compressed body can't be read, the client reconnects once
    /// without compression (PHP's behaviour). A lost connection is retried up to
    /// `attempts` times with a backoff, reselecting the group each time.
    pub async fn xover(&mut self, range: &str) -> Result<Vec<OverviewRecord>> {
        let mut reconnects_left = self.settings.attempts.max(1) - 1;
        let mut plain_fallback_used = false;
        loop {
            let err = match self.xover_once(range).await {
                Ok(records) => return Ok(records),
                Err(err) => err,
            };

            if matches!(err, NntpError::Decompression { .. })
                && self.compression_active
                && !plain_fallback_used
            {
                plain_fallback_used = true;
                self.compression_wanted = false;
                let mut single_reconnect = 1;
                self.reconnect(&mut single_reconnect).await?;
            } else if err.is_connection_lost() && reconnects_left > 0 {
                reconnects_left -= 1;
                tokio::time::sleep(self.settings.retry_backoff).await;
                self.reconnect(&mut reconnects_left).await?;
            } else {
                return Err(err);
            }
        }
    }

    /// `QUIT`, ignoring errors. The connection is closed either way.
    pub async fn quit(mut self) {
        let _ = timeout(self.settings.socket_timeout, self.command("QUIT")).await;
    }

    async fn open(settings: ClientSettings) -> Result<Self> {
        let transport = dial(&settings).await?;
        let mut client = Self {
            settings,
            stream: BufReader::new(transport),
            posting_allowed: false,
            group: None,
            overview_format: None,
            compression_wanted: false,
            compression_supported: true,
            compression_active: false,
        };
        client.compression_wanted = client.settings.compressed_overview;
        client.read_greeting().await?;
        client.authenticate().await?;
        Ok(client)
    }

    /// Replace the connection, keeping the group selection and what the server already told us
    /// about compression. `budget` is how many more failed reconnects may be retried.
    async fn reconnect(&mut self, budget: &mut u32) -> Result<()> {
        loop {
            match self.open_same_group().await {
                Ok(fresh) => {
                    *self = fresh;
                    return Ok(());
                }
                Err(err) if err.is_connection_lost() && *budget > 0 => {
                    *budget -= 1;
                    tokio::time::sleep(self.settings.retry_backoff).await;
                }
                Err(err) => return Err(err),
            }
        }
    }

    async fn open_same_group(&self) -> Result<Self> {
        let mut fresh = Self::open(self.settings.clone()).await?;
        fresh.compression_supported = self.compression_supported;
        fresh.compression_wanted = self.compression_wanted;
        if let Some(group) = &self.group {
            fresh.select_group(group).await?;
        }
        Ok(fresh)
    }

    async fn xover_once(&mut self, range: &str) -> Result<Vec<OverviewRecord>> {
        if self.group.is_none() {
            return Err(NntpError::Config("select a group before XOVER".to_owned()));
        }
        validate_token("range", range)?;
        self.ensure_compression().await?;
        let format = self.overview_format().await?.to_vec();

        let status = self.command(&format!("XOVER {range}")).await?;
        if status.code != code::OVERVIEW_FOLLOWS {
            return Err(unexpected(status));
        }
        let compressed =
            self.compression_active && status.text.to_ascii_uppercase().contains("COMPRESS=GZIP");
        let lines = if compressed {
            read_compressed_lines(&mut self.stream, self.settings.socket_timeout).await?
        } else {
            self.read_multiline().await?
        };
        Ok(overview::build_records(&format, &lines))
    }

    /// `XFEATURE COMPRESS GZIP`, sent at most once per connection. A refusal turns
    /// compression off for good, as PHP does.
    async fn ensure_compression(&mut self) -> Result<()> {
        if !self.compression_wanted || !self.compression_supported || self.compression_active {
            return Ok(());
        }
        let status = self.command("XFEATURE COMPRESS GZIP").await?;
        if status.code == code::COMPRESSION_ENABLED {
            self.compression_active = true;
        } else {
            self.compression_supported = false;
        }
        Ok(())
    }

    async fn read_greeting(&mut self) -> Result<()> {
        let status = self.read_status().await?;
        match status.code {
            code::POSTING_ALLOWED => self.posting_allowed = true,
            code::POSTING_PROHIBITED => self.posting_allowed = false,
            _ => return Err(unexpected(status)),
        }
        Ok(())
    }

    /// `AUTHINFO USER` then `AUTHINFO PASS`, skipped when no username is configured.
    /// The password is never logged or put into an error message.
    async fn authenticate(&mut self) -> Result<()> {
        if self.settings.username.is_empty() {
            return Ok(());
        }
        reject_control_characters("username", &self.settings.username)?;
        reject_control_characters("password", &self.settings.password)?;

        let status = self
            .command(&format!("AUTHINFO USER {}", self.settings.username))
            .await?;
        match status.code {
            code::AUTH_ACCEPTED => return Ok(()),
            code::AUTH_PASSWORD_REQUIRED => {}
            _ => return Err(auth_failure(status)),
        }

        let status = self
            .command(&format!("AUTHINFO PASS {}", self.settings.password))
            .await?;
        if status.code == code::AUTH_ACCEPTED {
            Ok(())
        } else {
            Err(auth_failure(status))
        }
    }

    async fn command(&mut self, command: &str) -> Result<Status> {
        self.send(command).await?;
        self.read_status().await
    }

    async fn send(&mut self, command: &str) -> Result<()> {
        let line = format!("{command}\r\n");
        let socket_timeout = self.settings.socket_timeout;
        let writer = self.stream.get_mut();
        timeout(socket_timeout, async {
            writer.write_all(line.as_bytes()).await?;
            writer.flush().await
        })
        .await
        .map_err(|_| NntpError::Timeout)??;
        Ok(())
    }

    async fn read_status(&mut self) -> Result<Status> {
        let line = self.read_line().await?;
        Status::parse(&line)
    }

    async fn read_line(&mut self) -> Result<String> {
        let mut buffer = Vec::new();
        let read = timeout(
            self.settings.socket_timeout,
            self.stream.read_until(b'\n', &mut buffer),
        )
        .await
        .map_err(|_| NntpError::Timeout)??;
        if read == 0 {
            return Err(NntpError::Closed);
        }
        while matches!(buffer.last(), Some(b'\n' | b'\r')) {
            buffer.pop();
        }
        Ok(String::from_utf8_lossy(&buffer).into_owned())
    }

    /// A dot-terminated block. Lines starting with `..` are unstuffed.
    async fn read_multiline(&mut self) -> Result<Vec<String>> {
        let mut lines = Vec::new();
        loop {
            let line = self.read_line().await?;
            if line == "." {
                return Ok(lines);
            }
            lines.push(match line.strip_prefix("..") {
                Some(rest) => format!(".{rest}"),
                None => line,
            });
        }
    }
}

async fn dial(settings: &ClientSettings) -> Result<Box<dyn Transport>> {
    let tcp = timeout(
        settings.connect_timeout,
        TcpStream::connect((settings.host.as_str(), settings.port)),
    )
    .await
    .map_err(|_| NntpError::Timeout)?
    .map_err(|source| NntpError::Connect {
        host: settings.host.clone(),
        port: settings.port,
        source,
    })?;
    tcp.set_nodelay(true)?;

    if !settings.tls {
        return Ok(Box::new(tcp));
    }

    let connector = tls::connector(&settings.tls_config)?;
    let name = ServerName::try_from(settings.host.clone()).map_err(|err| {
        NntpError::Config(format!("invalid TLS host name {}: {err}", settings.host))
    })?;
    let stream = timeout(settings.connect_timeout, connector.connect(name, tcp))
        .await
        .map_err(|_| NntpError::Timeout)?
        .map_err(|err| NntpError::Tls(err.to_string()))?;
    Ok(Box::new(stream))
}

fn parse_active_line(line: &str) -> Option<ActiveGroup> {
    let mut fields = line.split_whitespace();
    let name = fields.next()?;
    let high = fields.next()?.parse().ok()?;
    let low = fields.next()?.parse().ok()?;
    let status = fields.next()?;
    Some(ActiveGroup {
        name: name.to_owned(),
        high,
        low,
        status: status.to_owned(),
    })
}

fn parse_group_summary(status: &Status) -> Result<GroupSummary> {
    let numbers: Vec<u64> = status
        .text
        .split_whitespace()
        .take(3)
        .map(str::parse)
        .collect::<std::result::Result<_, _>>()
        .map_err(|_| unexpected(status.clone()))?;
    match numbers.as_slice() {
        [count, first, last] => Ok(GroupSummary {
            count: *count,
            first: *first,
            last: *last,
        }),
        _ => Err(unexpected(status.clone())),
    }
}

/// Group names and ranges are single tokens. Whitespace or control characters would
/// change the command, so they are rejected before anything reaches the socket.
fn validate_token(what: &str, value: &str) -> Result<()> {
    if value.is_empty()
        || value
            .bytes()
            .any(|byte| byte.is_ascii_whitespace() || byte.is_ascii_control())
    {
        return Err(NntpError::Config(format!("invalid {what}")));
    }
    Ok(())
}

/// Credentials may contain spaces, as PHP sends them, but a line break would start a
/// second command.
fn reject_control_characters(what: &str, value: &str) -> Result<()> {
    if value.bytes().any(|byte| byte.is_ascii_control()) {
        return Err(NntpError::Config(format!(
            "{what} contains a control character"
        )));
    }
    Ok(())
}

fn unexpected(status: Status) -> NntpError {
    NntpError::Protocol {
        code: status.code,
        text: status.text,
    }
}

fn auth_failure(status: Status) -> NntpError {
    NntpError::Auth {
        code: status.code,
        text: status.text,
    }
}
