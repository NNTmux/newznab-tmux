use thiserror::Error;

pub type Result<T> = std::result::Result<T, Error>;

#[derive(Debug, Error)]
pub enum Error {
    #[error("invalid value for environment variable {name}: {message}")]
    InvalidEnv { name: String, message: String },

    #[error("invalid PHP regular expression: {0}")]
    InvalidRegex(String),

    #[error("database error: {0}")]
    Database(#[from] sqlx::Error),

    #[error("configuration row {table} (id = 1) is missing")]
    MissingConfiguration { table: &'static str },
}
