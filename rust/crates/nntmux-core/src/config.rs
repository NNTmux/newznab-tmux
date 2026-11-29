//! Process configuration read from the same environment variables as Laravel
//! (`config/database.php`, `config/nntmux_nntp.php`, `config/nntmux.php`).
//!
//! Runtime tunables that admins edit in the UI (threads, message limits, ...)
//! live in the database instead; see [`crate::db`].

use crate::Result;
use crate::env;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DbConfig {
    pub host: String,
    pub port: u16,
    pub socket: Option<String>,
    pub database: String,
    pub username: String,
    pub password: String,
}

impl DbConfig {
    pub fn from_env() -> Result<Self> {
        Ok(Self {
            host: env::string_or("DB_HOST", "127.0.0.1"),
            port: env::parse_or("DB_PORT", 3306)?,
            socket: env::get("DB_SOCKET").filter(|socket| !socket.is_empty()),
            database: env::string_or("DB_DATABASE", "nntmux"),
            username: env::string_or("DB_USERNAME", "nntmux"),
            password: env::string_or("DB_PASSWORD", ""),
        })
    }
}

/// One NNTP provider (primary or alternate).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct NntpServerConfig {
    pub server: String,
    port: Option<u16>,
    pub username: String,
    pub password: String,
    pub ssl: bool,
    pub socket_timeout_secs: u64,
    pub connections: u32,
}

impl NntpServerConfig {
    /// PHP leaves `NNTP_PORT` empty by default and lets the client choose:
    /// 563 for TLS, 119 for plain TCP.
    #[must_use]
    pub fn port(&self) -> u16 {
        self.port.unwrap_or(if self.ssl { 563 } else { 119 })
    }

    #[must_use]
    pub fn is_configured(&self) -> bool {
        !self.server.is_empty()
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct NntpConfig {
    pub primary: NntpServerConfig,
    pub alternate: NntpServerConfig,
    pub compressed_headers: bool,
    pub use_alternate_server: bool,
}

impl NntpConfig {
    pub fn from_env() -> Result<Self> {
        Ok(Self {
            primary: Self::server_from_env("")?,
            alternate: Self::server_from_env("_A")?,
            compressed_headers: env::bool_or("NNTP_COMPRESSED_HEADERS", false)?,
            use_alternate_server: env::bool_or("USE_ALTERNATE_NNTP_SERVER", false)?,
        })
    }

    fn server_from_env(suffix: &str) -> Result<NntpServerConfig> {
        let key = |base: &str| format!("{base}{suffix}");
        let port = match env::get(&key("NNTP_PORT")) {
            Some(raw) if !raw.trim().is_empty() => Some(env::parse_or(&key("NNTP_PORT"), 0u16)?),
            _ => None,
        };
        Ok(NntpServerConfig {
            server: env::string_or(&key("NNTP_SERVER"), ""),
            port,
            username: env::string_or(&key("NNTP_USERNAME"), ""),
            password: env::string_or(&key("NNTP_PASSWORD"), ""),
            ssl: env::bool_or(&key("NNTP_SSLENABLED"), false)?,
            socket_timeout_secs: env::parse_or(&key("NNTP_SOCKET_TIMEOUT"), 120)?,
            connections: env::parse_or(&key("NNTP_CONNECTIONS"), 1)?,
        })
    }
}

/// Certificate checks for TLS connections (`config/nntmux_ssl.php`).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct TlsConfig {
    pub verify_peer: bool,
    pub verify_host: bool,
    pub allow_self_signed: bool,
    /// PEM bundle that replaces the built-in trust roots (`SSL_CAFILE`).
    pub cafile: Option<String>,
    /// `SSL_CAPATH`. Not supported by the Rust client yet; setting it is an error.
    pub capath: Option<String>,
}

impl TlsConfig {
    pub fn from_env() -> Result<Self> {
        Ok(Self {
            verify_peer: env::bool_or("SSL_VERIFY_PEER", true)?,
            verify_host: env::bool_or("SSL_VERIFY_HOST", true)?,
            allow_self_signed: env::bool_or("SSL_ALLOW_SELF_SIGNED", false)?,
            cafile: env::get("SSL_CAFILE").filter(|path| !path.trim().is_empty()),
            capath: env::get("SSL_CAPATH").filter(|path| !path.trim().is_empty()),
        })
    }
}

/// Collection/binary/part (CBP) storage tuning, clamped exactly like
/// `App\Services\Binaries\BinariesConfig::fromConfig()`.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct CbpConfig {
    pub header_chunk_size: usize,
    pub sql_chunk_size: usize,
    pub reconcile_batch_size: usize,
    pub nzb_stream_rows: usize,
    pub obfuscated_enabled: bool,
}

impl CbpConfig {
    pub fn from_env() -> Result<Self> {
        Ok(Self {
            header_chunk_size: clamp(env::parse_or("CBP_HEADER_CHUNK_SIZE", 500)?, 50, 2000),
            sql_chunk_size: clamp(env::parse_or("CBP_SQL_CHUNK_SIZE", 500)?, 50, 1000),
            reconcile_batch_size: clamp(env::parse_or("CBP_RECONCILE_BATCH_SIZE", 500)?, 50, 2000),
            nzb_stream_rows: clamp(env::parse_or("CBP_NZB_STREAM_ROWS", 5000)?, 500, 20_000),
            obfuscated_enabled: env::bool_or("CBP_OBFUSCATED_ENABLED", false)?,
        })
    }
}

fn clamp(value: i64, low: usize, high: usize) -> usize {
    usize::try_from(value.max(0)).map_or(low, |value| value.clamp(low, high))
}

/// Settings from `config/nntmux.php` that shape worker execution.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct RuntimeConfig {
    /// Hard limit for one worker task (`NN_CONCURRENCY_TIMEOUT`, falling back to
    /// `NN_MULTIPROCESSING_MAX_CHILD_TIME`, default 1800 s).
    pub worker_timeout_secs: u64,
}

impl RuntimeConfig {
    pub fn from_env() -> Result<Self> {
        let fallback = env::parse_or("NN_MULTIPROCESSING_MAX_CHILD_TIME", 1800)?;
        let worker_timeout_secs = match env::get("NN_CONCURRENCY_TIMEOUT") {
            Some(raw) if !raw.trim().is_empty() => {
                env::parse_or("NN_CONCURRENCY_TIMEOUT", fallback)?
            }
            _ => fallback,
        };
        Ok(Self {
            worker_timeout_secs,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn chunk_sizes_are_clamped_like_php() {
        assert_eq!(clamp(10, 50, 2000), 50);
        assert_eq!(clamp(500, 50, 2000), 500);
        assert_eq!(clamp(99_999, 50, 1000), 1000);
        assert_eq!(clamp(-5, 50, 1000), 50);
    }

    #[test]
    fn default_nntp_port_depends_on_tls() {
        let mut server = NntpServerConfig {
            server: "news.example.com".into(),
            port: None,
            username: String::new(),
            password: String::new(),
            ssl: false,
            socket_timeout_secs: 120,
            connections: 1,
        };
        assert_eq!(server.port(), 119);
        server.ssl = true;
        assert_eq!(server.port(), 563);
        server.port = Some(443);
        assert_eq!(server.port(), 443);
    }
}
