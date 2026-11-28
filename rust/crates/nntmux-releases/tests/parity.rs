//! Replays the release naming fixtures recorded from PHP
//! (`php artisan rust:export-parity-fixtures`, `tests/Fixtures/rust-parity/`).
//!
//! Each case is a subject the seeded regexes document. PHP's regex stage either
//! names it with a database regex or falls through to the generic cleaners, which
//! are not ported yet and must therefore find nothing here.

use std::path::PathBuf;

use nntmux_core::naming_regex::NamingRegexRow;
use nntmux_releases::naming::ReleaseNaming;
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
struct RegexRow {
    id: i64,
    group_regex: String,
    regex: String,
    status: i32,
    ordinal: i32,
}

#[derive(Deserialize)]
struct ReleaseCase {
    subject: String,
    group: String,
    regex_id: i64,
    clean_name: String,
    source_regex_id: i64,
}

fn release_naming() -> ReleaseNaming {
    let rows = fixture::<RegexRow>("release_naming_regexes.jsonl")
        .into_iter()
        .map(|row| NamingRegexRow {
            id: row.id,
            group_regex: row.group_regex,
            regex: row.regex,
            status: row.status,
            ordinal: row.ordinal,
        });
    ReleaseNaming::new(rows)
}

#[test]
fn seeded_release_names_match_php_regex_stage() {
    let naming = release_naming();
    // Row 1131 (`^korea\.binaries\.music\.videos)$`) has an unbalanced `)`. The PHP export
    // ran on SQLite, which treats a bad pattern as no match. MariaDB may instead reject
    // the whole REGEXP query, so this is recorded as an open question, not parity.
    assert_eq!(
        naming.uncompilable(),
        1,
        "only the known broken seeded row may fail to compile"
    );

    let cases = fixture::<ReleaseCase>("seeded_release_names.jsonl");
    let mut matched = 0;
    let mut matched_by_another_regex = 0;

    for case in &cases {
        let found = naming.regex_name(case.subject.as_bytes(), &case.group);
        if case.regex_id > 0 {
            matched += 1;
            matched_by_another_regex += usize::from(case.regex_id != case.source_regex_id);
            let found = found.unwrap_or_else(|| {
                panic!(
                    "PHP matched regex {} but Rust found none for {:?} in {}",
                    case.regex_id, case.subject, case.group
                )
            });
            assert_eq!(
                found.regex_id, case.regex_id,
                "regex id for {:?} in {}",
                case.subject, case.group
            );
            assert_eq!(
                String::from_utf8_lossy(&found.name),
                case.clean_name,
                "name for {:?} in {}",
                case.subject,
                case.group
            );
        } else {
            assert!(
                found.is_none(),
                "Rust matched regex {} for {:?} in {}, but PHP fell through to the generic cleaner",
                found.map_or(0, |m| m.regex_id),
                case.subject,
                case.group
            );
        }
    }

    assert!(
        matched > 500,
        "expected many seeded examples to match a database regex, saw {matched}"
    );
    // Ordering matters: many examples are won by an earlier regex than the one that documents them.
    assert!(
        matched_by_another_regex > 200,
        "expected ordering to decide many matches, saw {matched_by_another_regex}"
    );
}
