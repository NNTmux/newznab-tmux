//! Overview (XOVER) parsing: `App\Services\NNTP\NNTPService::getXOVER()`.

use std::collections::BTreeMap;

/// One article's overview, keyed by field name. `Number` is always present.
pub type OverviewRecord = BTreeMap<String, String>;

/// Turn a `LIST OVERVIEW.FMT` line into the key PHP uses for it: metadata items lose
/// their leading colon (`:bytes` becomes `Bytes`) and `:full` suffixes are dropped
/// (`Xref:full` becomes `Xref`).
#[must_use]
pub fn field_name(format_line: &str) -> String {
    let base = format_line.trim().trim_start_matches(':');
    let base = base
        .split(':')
        .next()
        .unwrap_or_default()
        .trim_end_matches(':');
    let mut chars = base.chars();
    match chars.next() {
        Some(first) => first.to_ascii_uppercase().to_string() + chars.as_str(),
        None => String::new(),
    }
}

/// Build records from the overview lines. Fields are tab-separated and follow the
/// format list after `Number`. The `Xref` value loses its `"Xref: "` prefix, as PHP
/// does, and lines that are empty are skipped.
#[must_use]
pub fn build_records(format: &[String], lines: &[String]) -> Vec<OverviewRecord> {
    let mut keys = vec!["Number".to_owned()];
    keys.extend(
        format
            .iter()
            .filter(|name| name.as_str() != "Number")
            .cloned(),
    );
    let xref_index = keys.iter().position(|key| key == "Xref");

    lines
        .iter()
        .filter(|line| !line.is_empty())
        .map(|line| {
            let mut record = OverviewRecord::new();
            for (index, (key, value)) in keys.iter().zip(line.split('\t')).enumerate() {
                let value = if Some(index) == xref_index && value.len() > 5 {
                    String::from_utf8_lossy(&value.as_bytes()[6..]).into_owned()
                } else {
                    value.to_owned()
                };
                record.insert(key.clone(), value);
            }
            record
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn names(values: &[&str]) -> Vec<String> {
        values.iter().map(|value| (*value).to_owned()).collect()
    }

    #[test]
    fn field_names_match_php_keys() {
        assert_eq!(field_name("Subject:"), "Subject");
        assert_eq!(field_name("Message-ID:"), "Message-ID");
        assert_eq!(field_name(":bytes"), "Bytes");
        assert_eq!(field_name(":lines"), "Lines");
        assert_eq!(field_name("Xref:full"), "Xref");
        assert_eq!(field_name("references:"), "References");
    }

    #[test]
    fn zips_fields_with_number_and_strips_xref_prefix() {
        let records = build_records(
            &names(&["Subject", "Xref"]),
            &names(&["7\tsubject here\tXref: x alt.test:7"]),
        );
        assert_eq!(records.len(), 1);
        assert_eq!(records[0]["Number"], "7");
        assert_eq!(records[0]["Subject"], "subject here");
        assert_eq!(records[0]["Xref"], "x alt.test:7");
    }

    #[test]
    fn missing_trailing_fields_are_absent_not_empty() {
        let records = build_records(&names(&["Subject", "Bytes"]), &names(&["7\tonly subject"]));
        assert!(!records[0].contains_key("Bytes"));
    }

    #[test]
    fn empty_lines_are_skipped() {
        assert!(build_records(&names(&["Subject"]), &names(&[""])).is_empty());
    }
}
