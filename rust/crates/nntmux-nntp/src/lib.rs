//! NNTP client for the Rust indexer, ported from `App\Services\NNTP\NNTPService`
//! and its `doConnect()`, `getXOVER()` and `_getXFeatureTextResponse()` paths.
//!
//! One [`NntpClient`] owns one connection. Callers that need parallelism open one
//! client per worker task and size the pool with `NNTP_CONNECTIONS`.

pub mod client;
pub mod compressed;
pub mod error;
pub mod overview;
pub mod response;
pub mod tls;

pub use client::{ActiveGroup, ClientSettings, GroupSummary, NntpClient};
pub use error::{NntpError, Result};
pub use overview::OverviewRecord;
