//! One overview line turned into the row `HeaderStorageService` would store.
//!
//! Order matches `HeaderParser` then `HeaderStorageService`: subject shape, part
//! checks, blacklist, cross-post ownership, collection regexes, then the generic
//! cleaner. Hashes use the same functions as the parity fixtures.

use std::collections::HashMap;

use chrono::DateTime;
use nntmux_core::hashing::{binary_identity_hash, collection_hash};
use nntmux_core::naming_regex::NamingRegexes;
use nntmux_core::utf8;

use crate::blacklist::GroupLists;
use crate::cleaning::{self, CleanName};
use crate::file_counter;
use crate::header::{self, PartError};
use crate::ownership;
use crate::xref;

/// Why a header does not become a row.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Skip {
    /// Not a `(part/total)` subject, including usenet index posts.
    NotMultipart,
    InvalidPart,
    InvalidMessageId,
    /// The deciding `binaryblacklist` id, or 0 when a whitelist rejected it.
    Blacklisted(i64),
    /// Another active group owns this cross-post.
    CrossPosted,
}

/// The values written for one accepted header.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct PreparedHeader {
    pub article: i64,
    /// `collections.subject`, at most 255 bytes.
    pub subject: String,
    /// `binaries.name`, the cleaned base subject, at most 1000 bytes.
    pub binary_name: String,
    pub clean_name: String,
    pub regex_id: i64,
    pub from_name: String,
    pub posted_unix: i64,
    pub xref: String,
    pub xref_groups: Vec<String>,
    pub total_files: u32,
    pub file_number: u32,
    pub total_parts: u32,
    pub collection_hash: [u8; 20],
    pub binary_hash: [u8; 16],
    pub message_id: String,
    pub part_number: u32,
    pub size: u32,
}

/// Fields the pipeline reads off an overview record.
#[derive(Debug, Clone)]
pub struct OverviewHeader<'a> {
    pub number: i64,
    pub subject: &'a str,
    pub from: &'a str,
    pub date: &'a str,
    pub message_id: &'a str,
    pub bytes: u64,
    pub xref: &'a str,
}

/// `now_unix` caps the collection date the way `min($headerDate, now())` does.
pub fn prepare(
    header: &OverviewHeader<'_>,
    group: &str,
    regexes: &NamingRegexes,
    lists: &GroupLists,
    first_records: &HashMap<String, i64>,
    now_unix: i64,
    check_ownership: bool,
) -> Result<PreparedHeader, Skip> {
    let parsed = header::parse_subject(header.subject.as_bytes()).ok_or(Skip::NotMultipart)?;
    let part_number = u32::try_from(parsed.part_number).unwrap_or(u32::MAX);
    let total_parts = u32::try_from(parsed.total_parts).unwrap_or(u32::MAX);
    match header::validate_part(parsed.part_number, header.message_id.as_bytes()) {
        Ok(()) => {}
        Err(PartError::InvalidPartNumber) => return Err(Skip::InvalidPart),
        Err(PartError::InvalidMessageId) => return Err(Skip::InvalidMessageId),
    }
    if let Some(rule_id) = lists.rejects(header.subject, header.from, header.message_id) {
        return Err(Skip::Blacklisted(rule_id));
    }
    if check_ownership && !ownership::is_owned_by(header.xref, group, first_records) {
        return Err(Skip::CrossPosted);
    }

    let base = String::from_utf8_lossy(&parsed.name).into_owned();
    let counter = file_counter::parse(base.as_bytes());
    let file_number = counter.map(|counter| counter.file_number).unwrap_or(0);
    let total_files = counter.map(|counter| counter.total_files).unwrap_or(0);
    let cleaned = collection_name(&base, group, regexes);
    let clean_name = cleaned.name;
    let clean_subject = utf8::clean(base.as_bytes());
    let clean_from = utf8::clean(header.from.as_bytes());
    let binary_name = truncate_bytes(&clean_subject, 1000);
    let subject = truncate_bytes(&clean_subject, 255);
    let from_name = truncate_bytes(&clean_from, 255);
    let posted = parse_unix(header.date).unwrap_or(now_unix);
    let posted_unix = posted.min(now_unix);
    let xref_value = truncate_bytes(&utf8::clean(join_tokens(header.xref).as_bytes()), 2000);
    let mut xref_groups = xref::group_names(header.xref);
    if xref_groups.is_empty() {
        xref_groups.push(group.to_owned());
    }

    Ok(PreparedHeader {
        article: header.number,
        binary_name,
        collection_hash: collection_hash(&clean_name, total_files),
        binary_hash: binary_identity_hash(file_number, &clean_subject, &clean_from),
        subject,
        clean_name,
        regex_id: cleaned.regex_id,
        from_name,
        posted_unix,
        xref: xref_value,
        xref_groups,
        total_files,
        file_number,
        total_parts,
        message_id: nntmux_core::text::php_trim(header.message_id).to_owned(),
        part_number,
        size: u32::try_from(header.bytes).unwrap_or(u32::MAX),
    })
}

fn collection_name(subject: &str, group: &str, regexes: &NamingRegexes) -> CleanName {
    if let Some(found) = regexes.name(subject.as_bytes(), group) {
        let name = utf8::clean(&found.name);
        if !name.is_empty() && name != "0" {
            return CleanName {
                regex_id: found.regex_id,
                name: name.into_owned(),
            };
        }
    }
    cleaning::generic_name(subject, group)
}

fn join_tokens(xref_header: &str) -> String {
    xref::tokens(xref_header).join(" ")
}

fn parse_unix(date: &str) -> Option<i64> {
    if let Ok(number) = date.parse::<i64>() {
        return Some(number);
    }
    DateTime::parse_from_rfc2822(date)
        .ok()
        .map(|parsed| parsed.timestamp())
}

fn truncate_bytes(value: &str, max: usize) -> String {
    if value.len() <= max {
        return value.to_owned();
    }
    let mut end = max;
    while !value.is_char_boundary(end) {
        end -= 1;
    }
    value[..end].to_owned()
}

#[cfg(test)]
mod tests {
    use super::*;
    use nntmux_core::naming_regex::{NamingRegexRow, NamingRegexes};

    fn header<'a>(subject: &'a str, xref: &'a str) -> OverviewHeader<'a> {
        OverviewHeader {
            number: 15,
            subject,
            from: "Poster <p@example.com>",
            date: "Fri, 09 Oct 2026 15:13:49 +0000",
            message_id: "<15@example.com>",
            bytes: 1000,
            xref,
        }
    }

    #[test]
    fn a_matching_collection_regex_sets_the_name_and_hashes() {
        let regexes = NamingRegexes::new([NamingRegexRow {
            id: 4,
            group_regex: r"^alt\.binaries\.test$".to_owned(),
            regex: r"/^(?P<match0>Show\.Name) - \d+ yEnc$/".to_owned(),
            status: 1,
            ordinal: 0,
        }]);
        let prepared = prepare(
            &header(r#"Show.Name - 12 yEnc (1/2)"#, ""),
            "alt.binaries.test",
            &regexes,
            &GroupLists::for_group("alt.binaries.test", &[]),
            &HashMap::new(),
            1_800_000_000,
            true,
        )
        .unwrap();
        assert_eq!(prepared.regex_id, 4);
        assert_eq!(prepared.clean_name, "Show.Name");
        assert_eq!(prepared.part_number, 1);
        assert_eq!(prepared.total_parts, 2);
        assert_eq!(prepared.posted_unix, 1_791_558_829);
    }

    #[test]
    fn no_regex_falls_back_to_the_generic_cleaner() {
        let prepared = prepare(
            &header(r#"Some.Release "file.rar" yEnc (1/1)"#, ""),
            "alt.binaries.movies",
            &NamingRegexes::new([]),
            &GroupLists::for_group("alt.binaries.movies", &[]),
            &HashMap::new(),
            1_800_000_000,
            true,
        )
        .unwrap();
        assert_eq!(prepared.regex_id, cleaning::GENERIC_ID);
        assert!(prepared.clean_name.contains("Some.Release"));
    }

    #[test]
    fn index_posts_and_foreign_cross_posts_are_skipped() {
        let regexes = NamingRegexes::new([]);
        let lists = GroupLists::for_group("alt.binaries.a", &[]);
        let records = HashMap::from([
            ("alt.binaries.a".to_owned(), 1),
            ("alt.binaries.b".to_owned(), 1),
        ]);
        let skip = prepare(
            &header("Usenet Index Post (1/2)", ""),
            "alt.binaries.a",
            &regexes,
            &lists,
            &records,
            0,
            true,
        );
        assert_eq!(skip, Err(Skip::NotMultipart));

        let cross = prepare(
            &header(r#"Name yEnc (1/1)"#, "alt.binaries.b:9 alt.binaries.a:15"),
            "alt.binaries.a",
            &regexes,
            &lists,
            &records,
            1_800_000_000,
            true,
        );
        assert_eq!(cross, Err(Skip::CrossPosted));
    }
}
