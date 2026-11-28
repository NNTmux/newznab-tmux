//! Database access: connection pool plus the typed singleton configuration rows
//! that replaced the legacy `settings` table
//! (`database/migrations/2026_09_30_000000_replace_settings_with_typed_domain_configuration.php`).

use std::time::Duration;

use sqlx::mysql::{MySqlConnectOptions, MySqlPoolOptions};
use sqlx::{FromRow, MySqlPool};

use crate::config::DbConfig;
use crate::{Error, Result};

/// Singleton rows live at `id = 1` (`TmuxConfiguration::SINGLETON_ID`).
const SINGLETON_ID: u8 = 1;

pub async fn connect(config: &DbConfig, max_connections: u32) -> Result<MySqlPool> {
    let mut options = MySqlConnectOptions::new()
        .username(&config.username)
        .password(&config.password)
        .database(&config.database)
        .charset("utf8mb4");
    options = match &config.socket {
        Some(socket) => options.socket(socket),
        None => options.host(&config.host).port(config.port),
    };

    let pool = MySqlPoolOptions::new()
        .max_connections(max_connections.max(1))
        .acquire_timeout(Duration::from_secs(30))
        .connect_with(options)
        .await?;
    Ok(pool)
}

/// `ingestion_configurations` (id = 1), the runtime tunables of binaries,
/// backfill and releases. Mirrors `IngestionConfigurationData`.
#[derive(Debug, Clone, FromRow)]
pub struct IngestionConfig {
    pub binary_threads: u16,
    pub backfill_threads: u16,
    pub release_threads: u16,
    pub collection_delay_hours: u32,
    pub collection_timeout_hours: u32,
    pub cross_post_hours: u32,
    pub completion_percent: u32,
    pub max_headers_per_iteration: u64,
    pub max_messages: u64,
    pub max_releases_created: u64,
    pub nntp_retries: u32,
    pub nzb_split_level: u32,
    pub part_retention_hours: u32,
    pub release_retention_days: u32,
    pub misc_other_retention_hours: u32,
    pub misc_hashed_retention_hours: u32,
    pub min_files_to_form_release: u32,
    pub min_size_to_form_release: u64,
    pub max_size_to_form_release: u64,
    pub new_group_scan_method: u32,
    pub new_group_days_to_scan: u32,
    pub new_group_messages_to_scan: u64,
    pub safe_backfill_date: chrono::NaiveDate,
    pub disable_backfill_group: bool,
    pub part_repair: bool,
    pub safe_part_repair: bool,
    pub max_part_repair: u64,
    pub part_repair_max_tries: u32,
    pub categorize_foreign: bool,
    pub categorize_web_dl: bool,
    pub delete_passworded_releases: bool,
    pub backfill_days_mode: u32,
    pub backfill_order: u32,
    pub backfill_quantity: u64,
}

impl IngestionConfig {
    pub async fn load(pool: &MySqlPool) -> Result<Self> {
        sqlx::query_as::<_, Self>(
            "SELECT binary_threads, backfill_threads, release_threads, collection_delay_hours, \
             collection_timeout_hours, cross_post_hours, completion_percent, \
             max_headers_per_iteration, max_messages, max_releases_created, nntp_retries, \
             nzb_split_level, part_retention_hours, release_retention_days, \
             misc_other_retention_hours, misc_hashed_retention_hours, min_files_to_form_release, \
             min_size_to_form_release, max_size_to_form_release, new_group_scan_method, \
             new_group_days_to_scan, new_group_messages_to_scan, safe_backfill_date, \
             disable_backfill_group, part_repair, safe_part_repair, max_part_repair, \
             part_repair_max_tries, categorize_foreign, categorize_web_dl, \
             delete_passworded_releases, backfill_days_mode, backfill_order, backfill_quantity \
             FROM ingestion_configurations WHERE id = ?",
        )
        .bind(SINGLETON_ID)
        .fetch_optional(pool)
        .await?
        .ok_or(Error::MissingConfiguration {
            table: "ingestion_configurations",
        })
    }

    /// `maxHeadersPerIteration ?: 1000000`, as in `UpdateBinaries`.
    #[must_use]
    pub fn effective_max_headers(&self) -> u64 {
        if self.max_headers_per_iteration == 0 {
            1_000_000
        } else {
            self.max_headers_per_iteration
        }
    }

    /// `maxMessages < 1 ? 20000 : maxMessages`, as in `BinariesRunner::safeBinaries()`.
    #[must_use]
    pub fn effective_max_messages(&self) -> u64 {
        if self.max_messages < 1 {
            20_000
        } else {
            self.max_messages
        }
    }
}

/// The admin on/off switches in `tmux_configurations`. Kubernetes CronJobs
/// honour them so pausing a role in the admin UI also pauses its Rust job.
#[derive(Debug, Clone, Copy, FromRow)]
pub struct RunToggles {
    pub binaries_enabled: bool,
    /// 0 = disabled, 1 = all groups, 4 = safe.
    pub backfill_mode: u8,
    pub releases_enabled: bool,
}

impl RunToggles {
    pub async fn load(pool: &MySqlPool) -> Result<Self> {
        sqlx::query_as::<_, Self>(
            "SELECT binaries_enabled, backfill_mode, releases_enabled \
             FROM tmux_configurations WHERE id = ?",
        )
        .bind(SINGLETON_ID)
        .fetch_optional(pool)
        .await?
        .ok_or(Error::MissingConfiguration {
            table: "tmux_configurations",
        })
    }

    #[must_use]
    pub fn backfill_enabled(&self) -> bool {
        self.backfill_mode != 0
    }
}
