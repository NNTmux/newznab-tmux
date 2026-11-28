//! Replays the golden fixtures recorded from the PHP pipeline
//! (`php artisan rust:export-parity-fixtures`, `tests/Fixtures/rust-parity/`).
//!
//! A failure here means the Rust port disagrees with PHP, or the fixtures are stale.

use std::path::PathBuf;

use nntmux_binaries::file_counter;
use nntmux_core::hashing::{binary_identity_hash, collection_hash, to_hex};
use nntmux_core::naming_regex::{NamingRegexRow, NamingRegexes};
use serde::Deserialize;
use serde::de::DeserializeOwned;

fn fixture<T: DeserializeOwned>(file: &str) -> Vec<T> {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../tests/Fixtures/rust-parity")
        .join(file);
    let text =
        std::fs::read_to_string(&path).unwrap_or_else(|err| panic!("{}: {err}", path.display()));
    let rows: Vec<T> = text
        .lines()
        .enumerate()
        .map(|(index, line)| {
            serde_json::from_str(line).unwrap_or_else(|err| panic!("{file}:{}: {err}", index + 1))
        })
        .collect();
    assert!(!rows.is_empty(), "{file} is empty");
    rows
}

#[derive(Deserialize)]
struct CollectionCase {
    subject: String,
    group: String,
    regex_id: i64,
    clean_name: String,
    total_files: u32,
    collection_hash: String,
}

#[derive(Deserialize)]
struct RegexRow {
    id: i64,
    group_regex: String,
    regex: String,
    status: i32,
    ordinal: i32,
}

#[derive(Deserialize)]
struct IdentityCase {
    subject: String,
    from: String,
    file_number: u32,
    binary_hash: String,
}

#[derive(Deserialize)]
struct CounterCase {
    subject: String,
    file_number: u32,
    total_files: u32,
    stripped: String,
}

fn collection_naming() -> NamingRegexes {
    let namer = NamingRegexes::new(
        fixture::<RegexRow>("collection_regexes.jsonl")
            .into_iter()
            .map(|row| NamingRegexRow {
                id: row.id,
                group_regex: row.group_regex,
                regex: row.regex,
                status: row.status,
                ordinal: row.ordinal,
            }),
    );
    assert_eq!(
        namer.uncompilable(),
        0,
        "every seeded regex must compile with PCRE2"
    );
    namer
}

/// What Rust can already check for one recorded collection case:
/// - a positive regex id: the same regex must win and produce the same name;
/// - a generic id (-10, -20): no database regex may match, so PHP's generic
///   cleaner (not ported yet) is the one that named it;
/// - in both cases the stored hash must follow from the recorded name and file count.
fn check_collection_case(namer: &NamingRegexes, case: &CollectionCase, counted_total: u32) {
    let context = format!("{:?} in {}", case.subject, case.group);

    match namer.name(case.subject.as_bytes(), &case.group) {
        Some(found) => {
            assert_eq!(found.regex_id, case.regex_id, "regex id for {context}");
            assert_eq!(
                String::from_utf8_lossy(&found.name),
                case.clean_name,
                "name for {context}"
            );
        }
        None => assert!(
            case.regex_id < 0,
            "PHP matched regex {} but Rust found none for {context}",
            case.regex_id
        ),
    }

    assert_eq!(counted_total, case.total_files, "file count for {context}");
    assert_eq!(
        to_hex(&collection_hash(&case.clean_name, case.total_files)),
        case.collection_hash,
        "collection hash for {context}"
    );
}

fn total_files(subject: &str) -> u32 {
    file_counter::parse(subject.as_bytes()).map_or(0, |counter| counter.total_files)
}

#[test]
fn handwritten_collection_names_and_hashes() {
    let namer = collection_naming();
    for case in fixture::<CollectionCase>("collection_names.jsonl") {
        check_collection_case(&namer, &case, total_files(&case.subject));
    }
}

#[test]
fn seeded_collection_names_and_hashes() {
    let namer = collection_naming();
    let cases = fixture::<CollectionCase>("seeded_collection_names.jsonl");

    let mut regex_hits = 0;
    for case in &cases {
        check_collection_case(&namer, case, total_files(&case.subject));
        regex_hits += usize::from(case.regex_id > 0);
    }
    assert!(
        regex_hits > 200,
        "expected the seeded examples to exercise many regexes, saw {regex_hits}"
    );
}

#[test]
fn binary_identity_hashes() {
    for case in fixture::<IdentityCase>("binary_identity.jsonl") {
        assert_eq!(
            to_hex(&binary_identity_hash(
                case.file_number,
                &case.subject,
                &case.from
            )),
            case.binary_hash,
            "binary hash for {:?}",
            case.subject
        );
    }
}

#[test]
fn file_counter_parse_and_strip() {
    for case in fixture::<CounterCase>("file_counter.jsonl") {
        let counter = file_counter::parse(case.subject.as_bytes());
        assert_eq!(
            counter.map_or(0, |c| c.file_number),
            case.file_number,
            "file number for {:?}",
            case.subject
        );
        assert_eq!(
            counter.map_or(0, |c| c.total_files),
            case.total_files,
            "total files for {:?}",
            case.subject
        );
        assert_eq!(
            String::from_utf8_lossy(&file_counter::strip(case.subject.as_bytes())),
            case.stripped,
            "stripped subject for {:?}",
            case.subject
        );
    }
}
