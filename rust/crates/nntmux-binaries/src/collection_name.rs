//! Regex-backed collection naming: the database half of
//! `App\Services\CollectionsCleaningService::collectionsCleaner()`, i.e.
//! `App\Services\RegexService::tryRegex()` over `collection_regexes`.
//!
//! When no row matches, PHP falls back to its generic cleaner (regex ids -10 and
//! -20). That fallback is not ported yet, so [`RegexNamer::name`] returns `None`
//! for those subjects and the caller must not invent a name.

use nntmux_core::php_regex::PhpRegex;

/// One `collection_regexes` row.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CollectionRegexRow {
    pub id: i64,
    pub group_regex: String,
    pub regex: String,
    pub status: i32,
    pub ordinal: i32,
}

/// The id of the regex that matched and the name it produced.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RegexName {
    pub regex_id: i64,
    pub name: Vec<u8>,
}

#[derive(Debug)]
struct Entry {
    id: i64,
    /// `None` when the stored pattern does not compile; PHP's `preg_match()`
    /// returns false for those, so they simply never match.
    group: Option<PhpRegex>,
    regex: Option<PhpRegex>,
}

/// Compiled, ordered `collection_regexes`.
#[derive(Debug)]
pub struct RegexNamer {
    entries: Vec<Entry>,
}

impl RegexNamer {
    /// Keeps enabled rows (`status = 1`) ordered like the PHP query
    /// (`ORDER BY ordinal ASC, group_regex ASC`). The sort is stable, so rows that
    /// tie keep the order they were given in; pass them in id order.
    #[must_use]
    pub fn new(rows: impl IntoIterator<Item = CollectionRegexRow>) -> Self {
        let mut rows: Vec<CollectionRegexRow> =
            rows.into_iter().filter(|row| row.status == 1).collect();
        rows.sort_by(|a, b| {
            a.ordinal
                .cmp(&b.ordinal)
                .then_with(|| a.group_regex.as_bytes().cmp(b.group_regex.as_bytes()))
        });

        let entries = rows
            .into_iter()
            .map(|row| Entry {
                id: row.id,
                // MariaDB's REGEXP is case-insensitive for the default collation.
                group: PhpRegex::new_with_flags(&row.group_regex, "i").ok(),
                regex: PhpRegex::new(&row.regex).ok(),
            })
            .collect();
        Self { entries }
    }

    /// Rows whose group or subject pattern failed to compile.
    #[must_use]
    pub fn uncompilable(&self) -> usize {
        self.entries
            .iter()
            .filter(|entry| entry.group.is_none() || entry.regex.is_none())
            .count()
    }

    /// First enabled regex for `group` whose named groups concatenate to a
    /// non-empty string. PHP treats `""` and `"0"` as "nothing found" and moves on.
    #[must_use]
    pub fn name(&self, subject: &[u8], group: &str) -> Option<RegexName> {
        for entry in &self.entries {
            let (Some(group_regex), Some(regex)) = (&entry.group, &entry.regex) else {
                continue;
            };
            if !group_regex.is_match(group.as_bytes()) {
                continue;
            }

            let name = regex.named_groups_concat(subject);
            if !name.is_empty() && name != b"0" {
                return Some(RegexName {
                    regex_id: entry.id,
                    name,
                });
            }
        }
        None
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(id: i64, group_regex: &str, regex: &str, ordinal: i32) -> CollectionRegexRow {
        CollectionRegexRow {
            id,
            group_regex: group_regex.to_owned(),
            regex: regex.to_owned(),
            status: 1,
            ordinal,
        }
    }

    fn name(namer: &RegexNamer, subject: &str, group: &str) -> Option<(i64, String)> {
        namer
            .name(subject.as_bytes(), group)
            .map(|found| (found.regex_id, String::from_utf8(found.name).unwrap()))
    }

    #[test]
    fn concatenates_named_groups_of_the_first_matching_regex() {
        let namer = RegexNamer::new([row(
            7,
            r"^alt\.binaries\.teevee$",
            r#"/^(?P<match1>\[#a\.b\.teevee\] .+? - \[)\d+\/\d+\] - ".+?" yEnc$/"#,
            0,
        )]);

        let subject = r#"[#a.b.teevee] Show.S01E01 - [01/24] - "Show.S01E01.nfo" yEnc"#;
        assert_eq!(
            name(&namer, subject, "alt.binaries.teevee"),
            Some((7, "[#a.b.teevee] Show.S01E01 - [".to_owned()))
        );
        assert_eq!(name(&namer, subject, "alt.binaries.other"), None);
    }

    #[test]
    fn group_patterns_are_unanchored_and_case_insensitive() {
        let namer = RegexNamer::new([row(1, "(audiobooks|abooks)", "/(?P<match0>.+)/", 0)]);
        assert!(name(&namer, "x", "alt.binaries.AudioBooks.repost").is_some());
        assert!(name(&namer, "x", "alt.binaries.movies").is_none());
    }

    #[test]
    fn rows_are_tried_by_ordinal_then_group_regex_then_given_order() {
        let namer = RegexNamer::new([
            row(1, "^g$", "/(?P<match0>b)/", 1),
            row(2, "^g$", "/(?P<match0>a)/", 0),
            row(3, "^g$", "/(?P<match0>.)/", 0),
        ]);
        // ordinal 0 beats 1; ids 2 and 3 tie, so the earlier one wins.
        assert_eq!(name(&namer, "ab", "g"), Some((2, "a".to_owned())));
    }

    #[test]
    fn falls_through_when_a_regex_yields_nothing_or_php_falsy_zero() {
        let namer = RegexNamer::new([
            row(1, "^g$", "/^(?P<match0>)x/", 0),
            row(2, "^g$", "/(?P<match0>0)/", 1),
            row(3, "^g$", "/(?P<match0>fallback)/", 2),
        ]);
        assert_eq!(
            name(&namer, "x0 fallback", "g"),
            Some((3, "fallback".to_owned()))
        );
    }

    #[test]
    fn disabled_and_uncompilable_rows_never_match() {
        let mut disabled = row(1, "^g$", "/(?P<match0>.+)/", 0);
        disabled.status = 0;
        let broken = row(2, "^g$", "/(?P<match0>[/", 0);
        let namer = RegexNamer::new([disabled, broken, row(3, "^g$", "/(?P<match0>ok)/", 0)]);

        assert_eq!(namer.uncompilable(), 1);
        assert_eq!(name(&namer, "ok", "g"), Some((3, "ok".to_owned())));
    }

    #[test]
    fn no_rows_means_no_name() {
        assert_eq!(name(&RegexNamer::new([]), "subject", "g"), None);
    }
}
