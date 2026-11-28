//! Shared building blocks for the NNTmux Rust indexer.
//!
//! The indexer reads and writes the same MariaDB schema as the Laravel
//! application, so everything here mirrors the PHP behaviour it replaces
//! (`config/nntmux_nntp.php`, `App\Support\Utf8`, `App\Services\RegexService`,
//! `App\Services\Binaries\BinaryHandler`, ...).

pub mod config;
pub mod db;
pub mod env;
pub mod error;
pub mod hashing;
pub mod naming_regex;
pub mod php_regex;
pub mod text;
pub mod utf8;

pub use error::{Error, Result};
