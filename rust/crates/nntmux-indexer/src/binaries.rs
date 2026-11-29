//! `multiprocessing:safe binaries`: refresh `short_groups`, then scan each active
//! group's new articles. Part repair and `articles:get-range` are the same scan
//! with a different window.

use std::collections::HashMap;
use std::sync::Arc;
use std::time::{SystemTime, UNIX_EPOCH};

use anyhow::{Context, Result, bail};
use nntmux_binaries::blacklist::{GroupLists, Rule};
use nntmux_binaries::db::{self, ShortGroupRow, StoredGroup};
use nntmux_binaries::header::article_range;
use nntmux_binaries::pipeline::{self, OverviewHeader, PreparedHeader, Skip};
use nntmux_binaries::ranges::{self, ArticleWindow, NewGroupScan, ServerSpan};
use nntmux_binaries::schedule::{self, BinaryJob};
use nntmux_core::config::{CbpConfig, NntpConfig, TlsConfig};
use nntmux_core::db::IngestionConfig;
use nntmux_core::naming_regex::{NamingRegexRow, NamingRegexes};
use nntmux_nntp::{ActiveGroup, ClientSettings, NntpClient, NntpError, OverviewRecord};
use sqlx::{MySqlPool, Row};
use tokio::sync::Semaphore;
use tracing::{info, warn};

enum Mode {
    /// Move the group cursor the way `updateGroup` does.
    Follow,
    /// `articles:get-range` binaries mode.
    Range,
    /// Fetch recorded holes. The cursor stays put.
    Repair { wanted: Vec<i64> },
}

pub async fn groups_update(
    pool: &MySqlPool,
    nntp: &NntpConfig,
    tls: &TlsConfig,
    attempts: u32,
) -> Result<usize> {
    let settings = client_settings(nntp, tls, attempts)?;
    let mut client = NntpClient::connect(settings)
        .await
        .context("groups-update could not connect")?;
    let listed = client.list_active().await.context("LIST ACTIVE failed")?;
    client.quit().await;

    let wanted: std::collections::HashSet<String> = db::active_or_backfill_names(pool)
        .await?
        .into_iter()
        .collect();
    let rows: Vec<ShortGroupRow> = listed
        .into_iter()
        .filter(|group| wanted.contains(&group.name))
        .map(|group: ActiveGroup| ShortGroupRow {
            name: group.name,
            first_record: group.low,
            last_record: group.high,
        })
        .collect();
    let count = rows.len();
    db::replace_short_groups(pool, &rows).await?;
    info!(count, "short_groups refreshed");
    Ok(count)
}

pub async fn run(pool: &MySqlPool) -> Result<()> {
    let ingestion = IngestionConfig::load(pool).await?;
    let nntp = NntpConfig::from_env()?;
    let tls = TlsConfig::from_env()?;
    let cbp = CbpConfig::from_env()?;
    if ingestion.new_group_scan_method == 1 {
        warn!(
            "new_group_scan_method is days; this Rust scan uses the message-count window until daytopost lands in M4"
        );
    }
    db::mark_binary_run(pool).await?;
    groups_update(pool, &nntp, &tls, ingestion.nntp_retries).await?;

    let jobs = schedule::plan(
        &db::group_backlogs(pool).await?,
        i64::try_from(ingestion.max_messages).unwrap_or(i64::MAX),
        i64::try_from(ingestion.max_headers_per_iteration).unwrap_or(i64::MAX),
    );
    info!(jobs = jobs.len(), "binaries queue built");
    run_jobs(pool, &nntp, &tls, &ingestion, &cbp, jobs).await
}

pub async fn repair_one(pool: &MySqlPool, group: &str) -> Result<()> {
    let ingestion = IngestionConfig::load(pool).await?;
    let nntp = NntpConfig::from_env()?;
    let tls = TlsConfig::from_env()?;
    let cbp = CbpConfig::from_env()?;
    let stored = db::group_by_name(pool, group)
        .await?
        .with_context(|| format!("no usenet group named {group}"))?;
    let shared = Arc::new(Shared::load(pool, &ingestion).await?);
    let settings = client_settings(&nntp, &tls, ingestion.nntp_retries)?;
    repair_group(pool, &settings, &cbp, &shared, &stored).await
}

struct Shared {
    regexes: NamingRegexes,
    rules: Vec<Rule>,
    first_records: HashMap<String, i64>,
    part_repair: bool,
    repair_limit: i64,
    repair_tries: i64,
    message_buffer: i64,
    new_messages: i64,
}

impl Shared {
    async fn load(pool: &MySqlPool, ingestion: &IngestionConfig) -> Result<Self> {
        let regex_rows =
            sqlx::query("SELECT id, group_regex, regex, status, ordinal FROM collection_regexes")
                .fetch_all(pool)
                .await?;
        let regexes = NamingRegexes::new(regex_rows.iter().map(|row| NamingRegexRow {
            id: row.get("id"),
            group_regex: row.get("group_regex"),
            regex: row.get("regex"),
            status: i32::from(row.get::<i8, _>("status")),
            ordinal: row.get("ordinal"),
        }));
        let rule_rows = sqlx::query(
            "SELECT id, groupname, regex, msgcol, optype FROM binaryblacklist WHERE status = 1",
        )
        .fetch_all(pool)
        .await?;
        let rules = rule_rows
            .iter()
            .map(|row| Rule {
                id: row.get("id"),
                group_name: row.try_get("groupname").unwrap_or_default(),
                regex: row.get("regex"),
                msgcol: row.get::<u32, _>("msgcol"),
                optype: row.get::<u32, _>("optype"),
            })
            .collect();
        Ok(Self {
            regexes,
            rules,
            first_records: db::first_records(pool).await?,
            part_repair: ingestion.part_repair,
            repair_limit: i64::try_from(ingestion.max_part_repair).unwrap_or(15_000),
            repair_tries: i64::from(ingestion.part_repair_max_tries),
            message_buffer: i64::try_from(ingestion.max_messages)
                .unwrap_or(schedule::DEFAULT_MAX_MESSAGES)
                .max(1),
            new_messages: i64::try_from(ingestion.new_group_messages_to_scan).unwrap_or(50_000),
        })
    }
}

async fn run_jobs(
    pool: &MySqlPool,
    nntp: &NntpConfig,
    tls: &TlsConfig,
    ingestion: &IngestionConfig,
    cbp: &CbpConfig,
    jobs: Vec<BinaryJob>,
) -> Result<()> {
    let shared = Arc::new(Shared::load(pool, ingestion).await?);
    let settings = client_settings(nntp, tls, ingestion.nntp_retries)?;
    let limit = usize::from(ingestion.binary_threads).max(1);
    let permits = Arc::new(Semaphore::new(limit));
    let mut running = Vec::new();
    for job in jobs {
        let permit = permits.clone().acquire_owned().await?;
        let pool = pool.clone();
        let settings = settings.clone();
        let cbp = *cbp;
        let shared = Arc::clone(&shared);
        running.push(tokio::spawn(async move {
            let _permit = permit;
            if let Err(err) = run_job(&pool, &settings, &cbp, &shared, job).await {
                warn!(error = %err, "binaries job failed");
            }
        }));
    }
    for task in running {
        task.await?;
    }
    Ok(())
}

async fn run_job(
    pool: &MySqlPool,
    settings: &ClientSettings,
    cbp: &CbpConfig,
    shared: &Shared,
    job: BinaryJob,
) -> Result<()> {
    let group_name = match &job {
        BinaryJob::UpdateHeaders { group }
        | BinaryJob::GetRange { group, .. }
        | BinaryJob::PartRepair { group } => group.clone(),
    };
    let Some(stored) = db::group_by_name(pool, &group_name).await? else {
        bail!("group {group_name} disappeared before its job ran");
    };
    match job {
        BinaryJob::PartRepair { .. } => repair_group(pool, settings, cbp, shared, &stored).await,
        BinaryJob::GetRange { first, last, .. } => {
            scan_window(
                pool,
                settings,
                cbp,
                shared,
                &stored,
                first,
                last,
                Mode::Range,
            )
            .await?;
            Ok(())
        }
        BinaryJob::UpdateHeaders { .. } => follow_group(pool, settings, cbp, shared, &stored).await,
    }
}

async fn follow_group(
    pool: &MySqlPool,
    settings: &ClientSettings,
    cbp: &CbpConfig,
    shared: &Shared,
    group: &StoredGroup,
) -> Result<()> {
    if group.last_record != 0 && shared.part_repair {
        repair_group(pool, settings, cbp, shared, group).await?;
    }
    let mut client = NntpClient::connect(settings.clone()).await?;
    let summary = match client.select_group(&group.name).await {
        Ok(summary) => summary,
        Err(NntpError::NoSuchGroup(_)) => {
            db::disable_group(pool, group.id).await?;
            info!(group = %group.name, "group is not on the server; disabled");
            return Ok(());
        }
        Err(err) => return Err(err.into()),
    };
    let window = if group.last_record == 0 {
        ranges::new_group_window(NewGroupScan {
            server: ServerSpan {
                first: i64::try_from(summary.first).unwrap_or(i64::MAX),
                last: i64::try_from(summary.last).unwrap_or(i64::MAX),
            },
            message_buffer: shared.message_buffer,
            messages_to_scan: shared.new_messages,
            days_first: None,
        })
    } else {
        ranges::existing_group_window(
            group.last_record,
            i64::try_from(summary.last).unwrap_or(i64::MAX),
            shared.message_buffer,
            0,
        )
    };
    client.quit().await;
    if window.total <= 0 {
        info!(group = %group.name, "no new articles");
        return Ok(());
    }
    for (first, last) in ranges::scan_slices(window, shared.message_buffer) {
        scan_window(
            pool,
            settings,
            cbp,
            shared,
            group,
            first,
            last,
            Mode::Follow,
        )
        .await?;
    }
    Ok(())
}

async fn repair_group(
    pool: &MySqlPool,
    settings: &ClientSettings,
    cbp: &CbpConfig,
    shared: &Shared,
    group: &StoredGroup,
) -> Result<()> {
    let missing =
        db::missing_part_numbers(pool, group.id, shared.repair_limit, shared.repair_tries).await?;
    if missing.is_empty() {
        db::delete_exhausted(pool, group.id, shared.repair_tries).await?;
        return Ok(());
    }
    let highest = *missing.last().unwrap_or(&0);
    for range in ranges::repair_ranges(missing, shared.message_buffer) {
        let wanted = range.numbers.clone();
        if scan_window(
            pool,
            settings,
            cbp,
            shared,
            group,
            range.from,
            range.to,
            Mode::Repair { wanted },
        )
        .await
        .is_err()
        {
            db::increment_range_attempts(pool, group.id, range.from, range.to).await?;
        }
    }
    db::increment_attempts_to(pool, group.id, highest).await?;
    db::delete_exhausted(pool, group.id, shared.repair_tries).await?;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
async fn scan_window(
    pool: &MySqlPool,
    settings: &ClientSettings,
    cbp: &CbpConfig,
    shared: &Shared,
    group: &StoredGroup,
    first: i64,
    last: i64,
    mode: Mode,
) -> Result<ArticleWindow> {
    let mut client = NntpClient::connect(settings.clone()).await?;
    if let Err(NntpError::NoSuchGroup(_)) = client.select_group(&group.name).await {
        db::disable_group(pool, group.id).await?;
        bail!("group {} is not on the server", group.name);
    }
    let records = client.xover(&format!("{first}-{last}")).await?;
    client.quit().await;

    let now = now_unix();
    let lists = GroupLists::for_group(&group.name, &shared.rules);
    let check_ownership = !matches!(mode, Mode::Repair { .. });
    let mut prepared = Vec::new();
    let mut received = Vec::new();
    let mut repaired = Vec::new();
    let mut blacklist_ids = Vec::new();
    let wanted = match &mode {
        Mode::Repair { wanted } => wanted.clone(),
        _ => Vec::new(),
    };
    for record in &records {
        let Some(number) = record
            .get("Number")
            .and_then(|value| value.parse::<i64>().ok())
        else {
            continue;
        };
        if (first..=last).contains(&number) {
            received.push(number);
        }
        if matches!(mode, Mode::Repair { .. }) && !wanted.contains(&number) {
            continue;
        }
        if matches!(mode, Mode::Repair { .. }) {
            repaired.push(number);
        }
        match prepare_record(
            record,
            &group.name,
            &shared.regexes,
            &lists,
            &shared.first_records,
            now,
            check_ownership,
        ) {
            Ok(header) => prepared.push(header),
            Err(Skip::Blacklisted(id)) if id > 0 => blacklist_ids.push(id),
            Err(_) => {}
        }
    }
    if !blacklist_ids.is_empty() {
        db::stamp_blacklist(pool, &blacklist_ids).await?;
    }

    let mut failed = Vec::new();
    for chunk in prepared.chunks(cbp.header_chunk_size) {
        match db::store_chunk(pool, group.id, chunk).await {
            Ok(missing) => failed.extend(missing),
            Err(err) => {
                warn!(group = %group.name, error = %err, "header chunk rolled back");
                failed.extend(chunk.iter().map(|header| header.article));
            }
        }
    }

    match &mode {
        Mode::Repair { .. } => {
            let stored: Vec<i64> = repaired
                .into_iter()
                .filter(|number| !failed.contains(number))
                .collect();
            db::remove_repaired(pool, group.id, &stored).await?;
        }
        Mode::Follow if shared.part_repair => {
            let mut missing = ranges::missing_numbers(first, last, &received);
            missing.extend(failed);
            db::add_missing(pool, group.id, &missing).await?;
        }
        Mode::Range if shared.part_repair => db::add_missing(pool, group.id, &failed).await?,
        _ => {}
    }

    let span = article_range(
        received
            .iter()
            .map(|number| u64::try_from(*number).unwrap_or(0)),
        u64::try_from(first).ok(),
        u64::try_from(last).ok(),
    );
    match mode {
        Mode::Follow => {
            if let Some((low, high)) = span {
                let last_unix =
                    unix_of(&records, i64::try_from(high).unwrap_or(last)).unwrap_or(now);
                let first_unix =
                    unix_of(&records, i64::try_from(low).unwrap_or(first)).unwrap_or(now);
                db::advance_cursor(
                    pool,
                    group,
                    Some((i64::try_from(low).unwrap_or(first), first_unix)),
                    i64::try_from(high).unwrap_or(last),
                    last_unix,
                )
                .await?;
            } else {
                db::advance_cursor_without_articles(pool, group.id, last).await?;
            }
        }
        Mode::Range => {
            if let Some((_, high)) = span {
                let high = i64::try_from(high).unwrap_or(last);
                if high > group.last_record {
                    let last_unix = unix_of(&records, high).unwrap_or(now);
                    db::advance_range_cursor(pool, group.id, high, last_unix).await?;
                }
            }
        }
        Mode::Repair { .. } => {}
    }
    info!(group = %group.name, first, last, kept = prepared.len(), "scanned");
    Ok(ArticleWindow {
        first,
        last,
        group_last: last,
        total: last - first,
        is_new: false,
    })
}

fn prepare_record(
    record: &OverviewRecord,
    group: &str,
    regexes: &NamingRegexes,
    lists: &GroupLists,
    first_records: &HashMap<String, i64>,
    now: i64,
    check_ownership: bool,
) -> Result<PreparedHeader, Skip> {
    let number = record
        .get("Number")
        .and_then(|value| value.parse().ok())
        .unwrap_or(0);
    let subject = record.get("Subject").map(String::as_str).unwrap_or("");
    let from = record.get("From").map(String::as_str).unwrap_or("");
    let date = record.get("Date").map(String::as_str).unwrap_or("");
    let message_id = record.get("Message-ID").map(String::as_str).unwrap_or("");
    let bytes = record
        .get("Bytes")
        .and_then(|value| value.parse().ok())
        .unwrap_or(0);
    let xref = record.get("Xref").map(String::as_str).unwrap_or("");
    pipeline::prepare(
        &OverviewHeader {
            number,
            subject,
            from,
            date,
            message_id,
            bytes,
            xref,
        },
        group,
        regexes,
        lists,
        first_records,
        now,
        check_ownership,
    )
}

fn unix_of(records: &[OverviewRecord], number: i64) -> Option<i64> {
    let text = records.iter().find_map(|record| {
        let found = record.get("Number")?.parse::<i64>().ok()?;
        (found == number).then(|| record.get("Date").cloned())?
    })?;
    text.parse().ok().or_else(|| {
        chrono::DateTime::parse_from_rfc2822(&text)
            .ok()
            .map(|parsed| parsed.timestamp())
    })
}

fn client_settings(nntp: &NntpConfig, tls: &TlsConfig, attempts: u32) -> Result<ClientSettings> {
    let server = if nntp.use_alternate_server && nntp.alternate.is_configured() {
        &nntp.alternate
    } else {
        &nntp.primary
    };
    if !server.is_configured() {
        bail!("NNTP_SERVER is empty");
    }
    Ok(ClientSettings::from_config(
        server,
        tls,
        attempts,
        nntp.compressed_headers,
    ))
}

fn now_unix() -> i64 {
    i64::try_from(
        SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_secs())
            .unwrap_or(0),
    )
    .unwrap_or(0)
}
