//! `nntmux-indexer`: one subcommand per Kubernetes CronJob.
//!
//! The PHP jobs (`multiprocessing:safe binaries`, `multiprocessing:backfill`,
//! `multiprocessing:releases`) stay the default. These commands are opt-in
//! replacements that share the same database and run toggles.

mod binaries;
mod role;

use anyhow::{Context, Result, bail};
use clap::{Parser, Subcommand};
use nntmux_core::config::{CbpConfig, DbConfig, NntpConfig, RuntimeConfig, TlsConfig};
use nntmux_core::db::{self, IngestionConfig, RunToggles};
use tracing::{info, warn};
use tracing_subscriber::EnvFilter;

use crate::role::Role;

#[derive(Debug, Parser)]
#[command(name = "nntmux-indexer", version, about)]
struct Cli {
    #[command(subcommand)]
    command: Command,
}

#[derive(Debug, Subcommand)]
enum Command {
    /// Validate configuration and database access, then print the effective settings.
    Check,
    /// Refresh `short_groups` from the news server (`groups:update`).
    GroupsUpdate,
    /// Scan new headers for active groups (`multiprocessing:safe binaries`).
    Binaries,
    /// Scan old headers for backfill groups (`multiprocessing:safe backfill`).
    Backfill,
    /// Build releases and NZBs from complete collections (`multiprocessing:releases`).
    Releases,
    /// Retry articles recorded in `missed_parts` for one group (`binaries:part-repair`).
    PartRepair {
        /// Usenet group name, for example `alt.binaries.example`.
        group: String,
    },
}

#[tokio::main]
async fn main() -> Result<()> {
    tracing_subscriber::fmt()
        .json()
        .with_env_filter(
            EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info")),
        )
        .with_target(false)
        .init();

    let cli = Cli::parse();
    match cli.command {
        Command::Check => check().await,
        Command::GroupsUpdate => run_role(Role::GroupsUpdate, None).await,
        Command::Binaries => run_role(Role::Binaries, None).await,
        Command::Backfill => run_role(Role::Backfill, None).await,
        Command::Releases => run_role(Role::Releases, None).await,
        Command::PartRepair { group } => {
            info!(%group, "part-repair requested");
            run_role(Role::PartRepair, Some(group)).await
        }
    }
}

async fn check() -> Result<()> {
    let db_config = DbConfig::from_env()?;
    let nntp = NntpConfig::from_env()?;
    let cbp = CbpConfig::from_env()?;
    let runtime = RuntimeConfig::from_env()?;

    let pool = db::connect(&db_config, 1)
        .await
        .context("could not connect to the database")?;
    let ingestion = IngestionConfig::load(&pool).await?;
    let toggles = RunToggles::load(&pool).await?;

    info!(
        db_host = %db_config.host,
        db_database = %db_config.database,
        nntp_server = %nntp.primary.server,
        nntp_port = nntp.primary.port(),
        nntp_ssl = nntp.primary.ssl,
        nntp_connections = nntp.primary.connections,
        alternate_configured = nntp.alternate.is_configured(),
        use_alternate = nntp.use_alternate_server,
        compressed_headers = nntp.compressed_headers,
        header_chunk_size = cbp.header_chunk_size,
        sql_chunk_size = cbp.sql_chunk_size,
        worker_timeout_secs = runtime.worker_timeout_secs,
        binary_threads = ingestion.binary_threads,
        backfill_threads = ingestion.backfill_threads,
        release_threads = ingestion.release_threads,
        binaries_enabled = toggles.binaries_enabled,
        backfill_mode = toggles.backfill_mode,
        releases_enabled = toggles.releases_enabled,
        "configuration ok"
    );

    if nntp.primary.is_configured()
        && ingestion.binary_threads as u32 + ingestion.backfill_threads as u32
            > nntp.primary.connections
    {
        warn!(
            binary_threads = ingestion.binary_threads,
            backfill_threads = ingestion.backfill_threads,
            nntp_connections = nntp.primary.connections,
            "binary_threads + backfill_threads exceeds NNTP_CONNECTIONS"
        );
    }
    if cbp.obfuscated_enabled {
        warn!(
            "CBP_OBFUSCATED_ENABLED=true: the Rust releases job refuses to run until the assembler is ported"
        );
    }
    Ok(())
}

/// Honour the admin on/off switches, then run the role.
async fn run_role(role: Role, group: Option<String>) -> Result<()> {
    let db_config = DbConfig::from_env()?;
    let pool = db::connect(&db_config, 1)
        .await
        .context("could not connect to the database")?;
    let toggles = RunToggles::load(&pool).await?;

    if !role.enabled(&toggles) {
        info!(
            role = role.name(),
            "disabled in tmux_configurations; nothing to do"
        );
        return Ok(());
    }

    match role {
        Role::GroupsUpdate => {
            let nntp = NntpConfig::from_env()?;
            let tls = TlsConfig::from_env()?;
            let ingestion = IngestionConfig::load(&pool).await?;
            binaries::groups_update(&pool, &nntp, &tls, ingestion.nntp_retries).await?;
            Ok(())
        }
        Role::Binaries => binaries::run(&pool).await,
        Role::PartRepair => binaries::repair_one(&pool, group.as_deref().unwrap_or("")).await,
        Role::Backfill | Role::Releases => bail!(
            "`{}` is not implemented in the Rust indexer yet; keep the PHP CronJob for this role",
            role.name()
        ),
    }
}
