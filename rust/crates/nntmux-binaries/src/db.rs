//! MariaDB writes for the binaries scan. Statements follow `HeaderStorageService`,
//! `MissedPartHandler`, `GroupsUpdate` and `GetArticleRange::updateGroupRecords`.
//!
//! A chunk is one transaction. A lock error (1205, 1213, 1020, 40001) rolls it
//! back and retries, up to ten times, which is `HeaderStorageService`'s limit.

use std::collections::HashMap;
use std::time::{SystemTime, UNIX_EPOCH};

use sqlx::{MySql, MySqlPool, QueryBuilder, Transaction};

use crate::pipeline::PreparedHeader;
use crate::schedule::GroupBacklog;

const LOCK_ATTEMPTS: u32 = 10;
const IN_PROGRESS_FILECHECKS: [i32; 5] = [0, 1, 2, 15, 16];
const SIZED: i32 = 3;

#[derive(Debug, Clone, sqlx::FromRow)]
pub struct ActiveGroupName {
    pub name: String,
}

#[derive(Debug, Clone)]
pub struct ShortGroupRow {
    pub name: String,
    pub first_record: u64,
    pub last_record: u64,
}

#[derive(Debug, Clone, sqlx::FromRow)]
pub struct StoredGroup {
    pub id: u32,
    pub name: String,
    pub first_record: i64,
    pub last_record: i64,
    pub first_postdate_missing: i64,
}

/// Replace `short_groups` with the server's numbers for groups this site collects.
pub async fn replace_short_groups(
    pool: &MySqlPool,
    rows: &[ShortGroupRow],
) -> Result<u64, sqlx::Error> {
    let mut tx = pool.begin().await?;
    sqlx::query("TRUNCATE TABLE short_groups")
        .execute(&mut *tx)
        .await?;
    for row in rows {
        sqlx::query(
            "INSERT INTO short_groups (name, first_record, last_record, updated) VALUES (?, ?, ?, NOW())",
        )
        .bind(&row.name)
        .bind(row.first_record)
        .bind(row.last_record)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;
    Ok(rows.len() as u64)
}

pub async fn active_or_backfill_names(pool: &MySqlPool) -> Result<Vec<String>, sqlx::Error> {
    let rows = sqlx::query_as::<_, ActiveGroupName>(
        "SELECT name FROM usenet_groups WHERE active = 1 OR backfill = 1",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows.into_iter().map(|row| row.name).collect())
}

pub async fn group_backlogs(pool: &MySqlPool) -> Result<Vec<GroupBacklog>, sqlx::Error> {
    let rows = sqlx::query_as::<_, (String, i64, i64)>(
        "SELECT g.name, CAST(g.last_record AS SIGNED), CAST(a.last_record AS SIGNED) \
         FROM usenet_groups g \
         INNER JOIN short_groups a ON g.active = 1 AND g.name = a.name \
         ORDER BY a.last_record DESC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|(name, our_last, their_last)| GroupBacklog {
            name,
            our_last,
            their_last,
        })
        .collect())
}

pub async fn group_by_name(
    pool: &MySqlPool,
    name: &str,
) -> Result<Option<StoredGroup>, sqlx::Error> {
    sqlx::query_as::<_, StoredGroup>(
        "SELECT id, name, CAST(first_record AS SIGNED) AS first_record, \
         CAST(last_record AS SIGNED) AS last_record, \
         CAST(first_record_postdate IS NULL AS SIGNED) AS first_postdate_missing \
         FROM usenet_groups WHERE name = ?",
    )
    .bind(name)
    .fetch_optional(pool)
    .await
}

pub async fn first_records(pool: &MySqlPool) -> Result<HashMap<String, i64>, sqlx::Error> {
    let rows = sqlx::query_as::<_, (String, i64)>(
        "SELECT name, CAST(first_record AS SIGNED) FROM usenet_groups WHERE active = 1",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows.into_iter().collect())
}

pub async fn disable_group(pool: &MySqlPool, id: u32) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE usenet_groups SET active = 0 WHERE id = ?")
        .bind(id)
        .execute(pool)
        .await?;
    Ok(())
}

/// Once a day per rule, matching `BlacklistService::updateBlacklistUsage()`.
pub async fn stamp_blacklist(pool: &MySqlPool, ids: &[i64]) -> Result<(), sqlx::Error> {
    let mut unique = ids.to_vec();
    unique.sort_unstable();
    unique.dedup();
    unique.retain(|id| *id > 0);
    if unique.is_empty() {
        return Ok(());
    }
    let mut query = QueryBuilder::<MySql>::new(
        "UPDATE binaryblacklist SET last_activity = CURDATE() WHERE (last_activity IS NULL OR last_activity <> CURDATE()) AND id IN (",
    );
    let mut separated = query.separated(", ");
    for id in &unique {
        separated.push_bind(id);
    }
    separated.push_unseparated(")");
    query.build().execute(pool).await?;
    Ok(())
}

pub async fn mark_binary_run(pool: &MySqlPool) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE processing_runtime_states SET last_binary_run_at = NOW(), updated_at = NOW() WHERE id = 1")
        .execute(pool)
        .await?;
    Ok(())
}

/// `updateGroupAfterScan` when the server returned articles.
pub async fn advance_cursor(
    pool: &MySqlPool,
    group: &StoredGroup,
    first_article: Option<(i64, i64)>,
    last_article: i64,
    last_unix: i64,
) -> Result<(), sqlx::Error> {
    if group.first_record == 0
        && group.first_postdate_missing != 0
        && let Some((number, unix)) = first_article
    {
        sqlx::query(
            "UPDATE usenet_groups SET first_record = ?, first_record_postdate = FROM_UNIXTIME(?) \
             WHERE id = ? AND first_record = 0 AND first_record_postdate IS NULL",
        )
        .bind(number)
        .bind(unix)
        .bind(group.id)
        .execute(pool)
        .await?;
    }
    sqlx::query(
        "UPDATE usenet_groups SET last_record = ?, last_record_postdate = FROM_UNIXTIME(?), last_updated = NOW() WHERE id = ?",
    )
    .bind(last_article)
    .bind(last_unix)
    .bind(group.id)
    .execute(pool)
    .await?;
    Ok(())
}

/// Empty scan: the cursor moves to the chunk end without a postdate.
pub async fn advance_cursor_without_articles(
    pool: &MySqlPool,
    group_id: u32,
    last: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE usenet_groups SET last_record = ?, last_updated = NOW() WHERE id = ?")
        .bind(last)
        .bind(group_id)
        .execute(pool)
        .await?;
    Ok(())
}

/// `GetArticleRange` binaries mode. The `last_record < ?` guard keeps a slower worker
/// from dragging the cursor backwards.
pub async fn advance_range_cursor(
    pool: &MySqlPool,
    group_id: u32,
    last_article: i64,
    last_unix: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE usenet_groups \
         SET last_record_postdate = FROM_UNIXTIME(?), last_record = ?, last_updated = NOW() \
         WHERE id = ? AND last_record < ?",
    )
    .bind(last_unix)
    .bind(last_article)
    .bind(group_id)
    .bind(last_article)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn add_missing(
    pool: &MySqlPool,
    group_id: u32,
    numbers: &[i64],
) -> Result<(), sqlx::Error> {
    if numbers.is_empty() {
        return Ok(());
    }
    let mut unique = numbers.to_vec();
    unique.sort_unstable();
    unique.dedup();
    for chunk in unique.chunks(500) {
        let mut query =
            QueryBuilder::<MySql>::new("INSERT INTO missed_parts (numberid, groups_id, attempts) ");
        query.push_values(chunk, |mut row, number| {
            row.push_bind(number).push_bind(group_id).push("1");
        });
        query.push(" ON DUPLICATE KEY UPDATE attempts = attempts + 1");
        query.build().execute(pool).await?;
    }
    Ok(())
}

pub async fn remove_repaired(
    pool: &MySqlPool,
    group_id: u32,
    numbers: &[i64],
) -> Result<(), sqlx::Error> {
    for chunk in numbers.chunks(500) {
        let mut query = QueryBuilder::<MySql>::new("DELETE FROM missed_parts WHERE groups_id = ");
        query.push_bind(group_id);
        query.push(" AND numberid IN (");
        let mut separated = query.separated(", ");
        for number in chunk {
            separated.push_bind(number);
        }
        separated.push_unseparated(")");
        query.build().execute(pool).await?;
    }
    Ok(())
}

pub async fn missing_part_numbers(
    pool: &MySqlPool,
    group_id: u32,
    limit: i64,
    max_tries: i64,
) -> Result<Vec<i64>, sqlx::Error> {
    let rows = sqlx::query_as::<_, (i64,)>(
        "SELECT CAST(numberid AS SIGNED) FROM missed_parts WHERE groups_id = ? AND attempts < ? ORDER BY numberid LIMIT ?",
    )
    .bind(group_id)
    .bind(max_tries)
    .bind(limit.max(1))
    .fetch_all(pool)
    .await?;
    Ok(rows.into_iter().map(|(number,)| number).collect())
}

pub async fn increment_attempts_to(
    pool: &MySqlPool,
    group_id: u32,
    max_number: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE missed_parts SET attempts = attempts + 1 WHERE groups_id = ? AND numberid <= ?",
    )
    .bind(group_id)
    .bind(max_number)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn increment_range_attempts(
    pool: &MySqlPool,
    group_id: u32,
    first: i64,
    last: i64,
) -> Result<(), sqlx::Error> {
    let (low, high) = if first <= last {
        (first, last)
    } else {
        (last, first)
    };
    sqlx::query(
        "UPDATE missed_parts SET attempts = attempts + 1, updated_at = NOW() \
         WHERE groups_id = ? AND numberid BETWEEN ? AND ?",
    )
    .bind(group_id)
    .bind(low)
    .bind(high)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn delete_exhausted(
    pool: &MySqlPool,
    group_id: u32,
    max_tries: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query("DELETE FROM missed_parts WHERE groups_id = ? AND attempts >= ?")
        .bind(group_id)
        .bind(max_tries)
        .execute(pool)
        .await?;
    Ok(())
}

/// Store one header chunk. Returns the article numbers that did not land in `parts`.
pub async fn store_chunk(
    pool: &MySqlPool,
    group_id: u32,
    headers: &[PreparedHeader],
) -> Result<Vec<i64>, sqlx::Error> {
    if headers.is_empty() {
        return Ok(Vec::new());
    }
    let mut attempt = 0u32;
    loop {
        match store_once(pool, group_id, headers).await {
            Ok(failed) => return Ok(failed),
            Err(err) if is_lock_error(&err) && attempt + 1 < LOCK_ATTEMPTS => {
                attempt += 1;
                let pause = std::time::Duration::from_millis(100 * u64::from(attempt));
                tokio::time::sleep(pause).await;
            }
            Err(err) => return Err(err),
        }
    }
}

async fn store_once(
    pool: &MySqlPool,
    group_id: u32,
    headers: &[PreparedHeader],
) -> Result<Vec<i64>, sqlx::Error> {
    let noise = batch_noise();
    let mut tx = pool.begin().await?;
    let mut failed = Vec::new();
    let collection_ids = insert_collections(&mut tx, group_id, &noise, headers).await?;
    lock_collections(&mut tx, &collection_ids).await?;
    insert_collection_groups(&mut tx, headers, &collection_ids).await?;
    let binary_ids = insert_binaries(&mut tx, headers, &collection_ids).await?;
    let (touched, missing) = insert_parts(&mut tx, headers, &collection_ids, &binary_ids).await?;
    failed.extend(missing);
    refresh_binary_aggregates(&mut tx, &touched).await?;
    let changed = changed_collections(headers, &collection_ids, &binary_ids, &touched);
    refresh_collection_aggregates(&mut tx, &changed).await?;
    let untouched: Vec<u64> = collection_ids
        .values()
        .copied()
        .filter(|id| !changed.contains(id))
        .collect();
    touch_last_seen(&mut tx, &untouched).await?;
    tx.commit().await?;
    Ok(failed)
}

fn batch_noise() -> String {
    let nanos = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_nanos())
        .unwrap_or(0);
    format!("{nanos:032x}")[..16].to_owned()
}

async fn insert_collections(
    tx: &mut Transaction<'_, MySql>,
    group_id: u32,
    noise: &str,
    headers: &[PreparedHeader],
) -> Result<HashMap<[u8; 20], u64>, sqlx::Error> {
    let mut ids = HashMap::new();
    for header in headers {
        if ids.contains_key(&header.collection_hash) {
            continue;
        }
        let result = sqlx::query(
            "INSERT INTO collections \
             (subject, fromname, date, xref, groups_id, totalfiles, collectionhash, collection_regexes_id, dateadded, noise) \
             VALUES (?, ?, FROM_UNIXTIME(?), ?, ?, ?, ?, ?, NOW(), ?) \
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
        )
        .bind(&header.subject)
        .bind(&header.from_name)
        .bind(header.posted_unix)
        .bind(&header.xref)
        .bind(group_id)
        .bind(header.total_files)
        .bind(header.collection_hash.as_slice())
        .bind(header.regex_id)
        .bind(noise)
        .execute(&mut **tx)
        .await?;
        let mut id = result.last_insert_id();
        if id == 0 {
            id = sqlx::query_scalar::<_, u64>(
                "SELECT id FROM collections WHERE collectionhash = ? LIMIT 1",
            )
            .bind(header.collection_hash.as_slice())
            .fetch_one(&mut **tx)
            .await?;
        }
        ids.insert(header.collection_hash, id);
    }
    Ok(ids)
}

async fn lock_collections(
    tx: &mut Transaction<'_, MySql>,
    ids: &HashMap<[u8; 20], u64>,
) -> Result<(), sqlx::Error> {
    let mut ordered: Vec<u64> = ids.values().copied().collect();
    ordered.sort_unstable();
    ordered.dedup();
    if ordered.is_empty() {
        return Ok(());
    }
    let mut query = QueryBuilder::<MySql>::new("SELECT id FROM collections WHERE id IN (");
    let mut separated = query.separated(", ");
    for id in &ordered {
        separated.push_bind(id);
    }
    separated.push_unseparated(") ORDER BY id FOR UPDATE");
    let _locked: Vec<(u64,)> = query.build_query_as().fetch_all(&mut **tx).await?;
    Ok(())
}

async fn insert_collection_groups(
    tx: &mut Transaction<'_, MySql>,
    headers: &[PreparedHeader],
    ids: &HashMap<[u8; 20], u64>,
) -> Result<(), sqlx::Error> {
    for header in headers {
        let Some(collection_id) = ids.get(&header.collection_hash) else {
            continue;
        };
        for group in &header.xref_groups {
            sqlx::query(
                "INSERT IGNORE INTO collection_groups (collections_id, group_name) VALUES (?, ?)",
            )
            .bind(collection_id)
            .bind(group)
            .execute(&mut **tx)
            .await?;
        }
    }
    Ok(())
}

async fn insert_binaries(
    tx: &mut Transaction<'_, MySql>,
    headers: &[PreparedHeader],
    collections: &HashMap<[u8; 20], u64>,
) -> Result<HashMap<([u8; 16], u64), u64>, sqlx::Error> {
    let mut ids = HashMap::new();
    for header in headers {
        let Some(collection_id) = collections.get(&header.collection_hash).copied() else {
            continue;
        };
        let key = (header.binary_hash, collection_id);
        if ids.contains_key(&key) {
            continue;
        }
        let result = sqlx::query(
            "INSERT INTO binaries (binaryhash, name, collections_id, totalparts, currentparts, filenumber, partsize) \
             VALUES (?, ?, ?, ?, 0, ?, 0) \
             ON DUPLICATE KEY UPDATE totalparts = GREATEST(totalparts, VALUES(totalparts)), id = LAST_INSERT_ID(id)",
        )
        .bind(header.binary_hash.as_slice())
        .bind(&header.binary_name)
        .bind(collection_id)
        .bind(header.total_parts)
        .bind(header.file_number)
        .execute(&mut **tx)
        .await?;
        let mut id = result.last_insert_id();
        if id == 0 {
            id = sqlx::query_scalar::<_, u64>(
                "SELECT id FROM binaries WHERE binaryhash = ? AND collections_id = ? LIMIT 1",
            )
            .bind(header.binary_hash.as_slice())
            .bind(collection_id)
            .fetch_one(&mut **tx)
            .await?;
        }
        ids.insert(key, id);
    }
    Ok(ids)
}

/// One part after the in-chunk prefer rule: non-empty message id, then larger size,
/// then the lower article number.
struct PartRow<'a> {
    binary_id: u64,
    article: i64,
    message_id: &'a str,
    part_number: u32,
    size: u32,
}

async fn insert_parts(
    tx: &mut Transaction<'_, MySql>,
    headers: &[PreparedHeader],
    collections: &HashMap<[u8; 20], u64>,
    binaries: &HashMap<([u8; 16], u64), u64>,
) -> Result<(Vec<u64>, Vec<i64>), sqlx::Error> {
    let mut chosen: HashMap<(u64, u32), PartRow<'_>> = HashMap::new();
    let mut failed = Vec::new();
    for header in headers {
        let Some(collection_id) = collections.get(&header.collection_hash).copied() else {
            failed.push(header.article);
            continue;
        };
        let Some(binary_id) = binaries.get(&(header.binary_hash, collection_id)).copied() else {
            failed.push(header.article);
            continue;
        };
        let key = (binary_id, header.part_number);
        let row = PartRow {
            binary_id,
            article: header.article,
            message_id: &header.message_id,
            part_number: header.part_number,
            size: header.size,
        };
        match chosen.get(&key) {
            Some(current) if !prefer(&row, current) => {}
            _ => {
                chosen.insert(key, row);
            }
        }
    }
    let mut touched: Vec<u64> = Vec::new();
    for row in chosen.values() {
        sqlx::query("INSERT IGNORE INTO parts (binaries_id, number, messageid, partnumber, size) VALUES (?, ?, ?, ?, ?)")
            .bind(row.binary_id)
            .bind(row.article)
            .bind(row.message_id)
            .bind(row.part_number)
            .bind(row.size)
            .execute(&mut **tx)
            .await?;
        touched.push(row.binary_id);
    }
    touched.sort_unstable();
    touched.dedup();
    Ok((touched, failed))
}

fn prefer(candidate: &PartRow<'_>, current: &PartRow<'_>) -> bool {
    let candidate_id = !candidate.message_id.trim().is_empty();
    let current_id = !current.message_id.trim().is_empty();
    if candidate_id != current_id {
        return candidate_id;
    }
    if candidate.size != current.size {
        return candidate.size > current.size;
    }
    candidate.article < current.article
}

fn changed_collections(
    headers: &[PreparedHeader],
    collections: &HashMap<[u8; 20], u64>,
    binaries: &HashMap<([u8; 16], u64), u64>,
    touched: &[u64],
) -> Vec<u64> {
    let touched: std::collections::HashSet<u64> = touched.iter().copied().collect();
    let mut ids = Vec::new();
    for header in headers {
        let Some(collection_id) = collections.get(&header.collection_hash).copied() else {
            continue;
        };
        let Some(binary_id) = binaries.get(&(header.binary_hash, collection_id)).copied() else {
            continue;
        };
        if touched.contains(&binary_id) {
            ids.push(collection_id);
        }
    }
    ids.sort_unstable();
    ids.dedup();
    ids
}

async fn refresh_binary_aggregates(
    tx: &mut Transaction<'_, MySql>,
    binary_ids: &[u64],
) -> Result<(), sqlx::Error> {
    for chunk in binary_ids.chunks(500) {
        if chunk.is_empty() {
            continue;
        }
        let mut query = QueryBuilder::<MySql>::new(
            "UPDATE binaries b INNER JOIN ( \
             SELECT p.binaries_id, COUNT(*) AS currentparts, COALESCE(SUM(p.size), 0) AS partsize \
             FROM parts p WHERE p.binaries_id IN (",
        );
        let mut separated = query.separated(", ");
        for id in chunk {
            separated.push_bind(id);
        }
        separated.push_unseparated(
            ") GROUP BY p.binaries_id) a ON a.binaries_id = b.id \
             SET b.currentparts = a.currentparts, b.partsize = a.partsize, \
             b.partcheck = CASE WHEN a.currentparts >= b.totalparts THEN 1 ELSE 0 END",
        );
        query.build().execute(&mut **tx).await?;
    }
    Ok(())
}

async fn refresh_collection_aggregates(
    tx: &mut Transaction<'_, MySql>,
    collection_ids: &[u64],
) -> Result<(), sqlx::Error> {
    for chunk in collection_ids.chunks(500) {
        if chunk.is_empty() {
            continue;
        }
        let mut query = QueryBuilder::<MySql>::new(
            "UPDATE collections c INNER JOIN ( \
             SELECT b.collections_id, COUNT(*) AS currentfiles, \
             SUM(CASE WHEN b.partcheck = 1 THEN 1 ELSE 0 END) AS completefiles, \
             COALESCE(SUM(b.partsize), 0) AS filesize FROM binaries b WHERE b.collections_id IN (",
        );
        let mut separated = query.separated(", ");
        for id in chunk {
            separated.push_bind(id);
        }
        separated.push_unseparated(") GROUP BY b.collections_id) a ON a.collections_id = c.id SET c.filesize = a.filesize, c.last_seen_at = NOW(), c.filecheck = CASE WHEN c.filecheck IN (");
        let mut statuses = query.separated(", ");
        for status in IN_PROGRESS_FILECHECKS {
            statuses.push_bind(status);
        }
        statuses.push_unseparated(
            ") AND c.totalfiles > 0 AND a.currentfiles IN (c.totalfiles, c.totalfiles + 1) \
             AND a.completefiles >= c.totalfiles THEN ",
        );
        query.push_bind(SIZED);
        query.push(" ELSE c.filecheck END");
        query.build().execute(&mut **tx).await?;
    }
    Ok(())
}

async fn touch_last_seen(
    tx: &mut Transaction<'_, MySql>,
    collection_ids: &[u64],
) -> Result<(), sqlx::Error> {
    if collection_ids.is_empty() {
        return Ok(());
    }
    let mut query =
        QueryBuilder::<MySql>::new("UPDATE collections SET last_seen_at = NOW() WHERE id IN (");
    let mut separated = query.separated(", ");
    for id in collection_ids {
        separated.push_bind(id);
    }
    separated.push_unseparated(")");
    query.build().execute(&mut **tx).await?;
    Ok(())
}

fn is_lock_error(err: &sqlx::Error) -> bool {
    let Some(db) = err.as_database_error() else {
        return false;
    };
    matches!(
        db.code().as_deref(),
        Some("1205" | "1213" | "1020" | "40001")
    )
}
