use thiserror::Error;

pub type Result<T> = std::result::Result<T, NntpError>;

#[derive(Debug, Error)]
pub enum NntpError {
    #[error("NNTP configuration: {0}")]
    Config(String),

    #[error("TLS setup failed: {0}")]
    Tls(String),

    #[error("cannot connect to {host}:{port}: {source}")]
    Connect {
        host: String,
        port: u16,
        #[source]
        source: std::io::Error,
    },

    #[error("timed out waiting for the NNTP server")]
    Timeout,

    #[error("the NNTP server closed the connection")]
    Closed,

    #[error("NNTP I/O error: {0}")]
    Io(#[from] std::io::Error),

    #[error("unexpected NNTP reply {code}: {text}")]
    Protocol { code: u16, text: String },

    #[error("authentication failed ({code}): {text}")]
    Auth { code: u16, text: String },

    #[error("no such group: {0}")]
    NoSuchGroup(String),

    #[error("could not decompress {what}: {message}")]
    Decompression { what: &'static str, message: String },
}

impl NntpError {
    /// The connection is unusable, so a new one may succeed. Mirrors the reconnect
    /// paths of `NNTPService::_checkConnection()`.
    #[must_use]
    pub fn is_connection_lost(&self) -> bool {
        matches!(
            self,
            Self::Timeout | Self::Closed | Self::Io(_) | Self::Connect { .. }
        )
    }

    /// Failures that `doConnect()` retries with a backoff. Configuration and no-such-group
    /// errors would fail the same way every time, so they are not retried.
    #[must_use]
    pub fn is_retryable(&self) -> bool {
        !matches!(self, Self::Config(_) | Self::Tls(_) | Self::NoSuchGroup(_))
    }
}
