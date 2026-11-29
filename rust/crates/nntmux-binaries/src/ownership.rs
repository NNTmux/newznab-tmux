//! `CrossPostOwnership`: one group stores a cross-posted article.
//!
//! The Xref list is the same in every group, so every worker picks the same owner:
//! the first active group whose `first_record` is positive and at or below the
//! article's number in that group. Fewer than two numbered groups means the
//! scanning group keeps the article.

use std::collections::HashMap;

use crate::xref;

/// Whether the worker scanning `group` should store this header.
#[must_use]
pub fn is_owned_by(xref_header: &str, group: &str, first_records: &HashMap<String, i64>) -> bool {
    let numbers = xref::group_article_numbers(xref_header);
    if numbers.len() < 2 {
        return true;
    }
    for (candidate, number) in numbers {
        let first_record = first_records.get(&candidate).copied().unwrap_or(0);
        if first_record > 0 && number >= first_record {
            return candidate == group;
        }
    }
    true
}

#[cfg(test)]
mod tests {
    use super::*;

    fn records(pairs: &[(&str, i64)]) -> HashMap<String, i64> {
        pairs
            .iter()
            .map(|(name, value)| ((*name).to_owned(), *value))
            .collect()
    }

    #[test]
    fn a_single_group_always_owns_the_article() {
        let xref = "alt.binaries.only:5";
        assert!(is_owned_by(
            xref,
            "alt.binaries.only",
            &records(&[("alt.binaries.only", 1)])
        ));
    }

    #[test]
    fn the_first_covering_group_owns_the_cross_post() {
        let xref = "alt.binaries.a:10 alt.binaries.b:40";
        let first = records(&[("alt.binaries.a", 100), ("alt.binaries.b", 20)]);
        assert!(!is_owned_by(xref, "alt.binaries.a", &first));
        assert!(is_owned_by(xref, "alt.binaries.b", &first));
    }

    #[test]
    fn no_covering_group_keeps_the_article() {
        let xref = "alt.binaries.a:10 alt.binaries.b:40";
        let first = records(&[("alt.binaries.a", 0), ("alt.binaries.b", 50)]);
        assert!(is_owned_by(xref, "alt.binaries.a", &first));
    }
}
