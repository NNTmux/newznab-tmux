//! `BlacklistService::isBlackListed()`.
//!
//! A group has a whitelist when any enabled whitelist rule's `groupname` matches
//! the group (MariaDB `REGEXP`, case-insensitive). Whitelist rules are tried
//! first: the article is rejected unless one of them matches. Otherwise the
//! first matching blacklist rule rejects it. `@preg_match` failures are misses.

use nntmux_core::php_regex::PhpRegex;

pub const FIELD_SUBJECT: u32 = 1;
pub const FIELD_FROM: u32 = 2;
pub const FIELD_MESSAGE_ID: u32 = 3;
pub const OPTYPE_BLACKLIST: u32 = 1;
pub const OPTYPE_WHITELIST: u32 = 2;

/// One enabled `binaryblacklist` row.
#[derive(Debug, Clone)]
pub struct Rule {
    pub id: i64,
    /// `binaryblacklist.groupname`, matched against the group being scanned.
    pub group_name: String,
    pub regex: String,
    pub msgcol: u32,
    pub optype: u32,
}

/// Compiled rules for one group. Built once per scan.
#[derive(Debug)]
pub struct GroupLists {
    whitelist: Vec<Compiled>,
    blacklist: Vec<Compiled>,
}

#[derive(Debug)]
struct Compiled {
    id: i64,
    field: u32,
    regex: PhpRegex,
}

impl GroupLists {
    /// Rules whose group pattern matches `group`. A rule with an empty group name
    /// or a pattern that does not compile never applies.
    #[must_use]
    pub fn for_group(group: &str, rules: &[Rule]) -> Self {
        let mut whitelist = Vec::new();
        let mut blacklist = Vec::new();
        for rule in rules {
            if rule.group_name.is_empty() {
                continue;
            }
            let Ok(group_regex) = PhpRegex::new_with_flags(&rule.group_name, "i") else {
                continue;
            };
            if !group_regex.is_match(group.as_bytes()) {
                continue;
            }
            let Ok(regex) = PhpRegex::new_with_flags(&rule.regex, "i") else {
                continue;
            };
            let compiled = Compiled {
                id: rule.id,
                field: rule.msgcol,
                regex,
            };
            if rule.optype == OPTYPE_WHITELIST {
                whitelist.push(compiled);
            } else if rule.optype == OPTYPE_BLACKLIST {
                blacklist.push(compiled);
            }
        }
        Self {
            whitelist,
            blacklist,
        }
    }

    #[must_use]
    pub fn is_empty(&self) -> bool {
        self.whitelist.is_empty() && self.blacklist.is_empty()
    }

    /// Whether the header is rejected, and the rule id that decided it.
    #[must_use]
    pub fn rejects(&self, subject: &str, from: &str, message_id: &str) -> Option<i64> {
        if self.is_empty() {
            return None;
        }
        let field = |column: u32| match column {
            FIELD_FROM => from.as_bytes(),
            FIELD_MESSAGE_ID => message_id.as_bytes(),
            _ => subject.as_bytes(),
        };
        if !self.whitelist.is_empty() {
            for rule in &self.whitelist {
                if rule.regex.is_match(field(rule.field)) {
                    return None;
                }
            }
            // No whitelist hit. PHP still records the whitelist ids only on a hit,
            // and then reports the article blacklisted without a blacklist id.
            return Some(0);
        }
        self.blacklist
            .iter()
            .find(|rule| rule.regex.is_match(field(rule.field)))
            .map(|rule| rule.id)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn rule(id: i64, optype: u32, msgcol: u32, regex: &str) -> Rule {
        Rule {
            id,
            group_name: r"^alt\.binaries\.tv".to_owned(),
            regex: regex.to_owned(),
            msgcol,
            optype,
        }
    }

    #[test]
    fn a_blacklist_hit_rejects_and_a_miss_does_not() {
        let lists = GroupLists::for_group(
            "alt.binaries.tv",
            &[rule(7, OPTYPE_BLACKLIST, FIELD_SUBJECT, "sample")],
        );
        assert_eq!(lists.rejects("My Sample Post", "", ""), Some(7));
        assert_eq!(lists.rejects("My Release", "", ""), None);
    }

    #[test]
    fn whitelist_rejects_everything_it_does_not_match() {
        let lists = GroupLists::for_group(
            "alt.binaries.tv",
            &[
                rule(1, OPTYPE_WHITELIST, FIELD_FROM, "trusted@example"),
                rule(2, OPTYPE_BLACKLIST, FIELD_SUBJECT, "spam"),
            ],
        );
        assert_eq!(lists.rejects("anything", "trusted@example.com", ""), None);
        assert_eq!(lists.rejects("clean", "other@example.com", ""), Some(0));
    }

    #[test]
    fn a_rule_for_another_group_is_ignored() {
        let lists = GroupLists::for_group(
            "alt.binaries.movies",
            &[rule(7, OPTYPE_BLACKLIST, FIELD_SUBJECT, "sample")],
        );
        assert!(lists.is_empty());
        assert_eq!(lists.rejects("sample", "", ""), None);
    }
}
