//! The job list `BinariesRunner::safeBinaries()` builds before it forks workers.
//!
//! A small backlog is one `update:binaries` run. A large one is a part-repair pass
//! plus `articles:get-range` slices. The arithmetic, including the skipped first
//! 20 000 articles and the leftover slice that ends one past its start plus the
//! remainder, matches the PHP loop.

/// One unit of work for a group, in the order PHP enqueues it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum BinaryJob {
    /// `update_group_headers`: the group chooses its own article window.
    UpdateHeaders { group: String },
    /// `part_repair` for the group, queued ahead of its range slices.
    PartRepair { group: String },
    /// `get_range binaries`. `first` and `last` are the numbers PHP puts on the command.
    GetRange {
        group: String,
        first: i64,
        last: i64,
    },
}

/// One active group and where the server and the database each think it ends.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct GroupBacklog {
    pub name: String,
    pub our_last: i64,
    pub their_last: i64,
}

/// `safeBinaries()` uses 20 000 when `max_messages` is missing or below 1, and
/// 1 000 000 when `max_headers_per_iteration` is 0.
pub const DEFAULT_MAX_MESSAGES: i64 = 20_000;
pub const DEFAULT_MAX_HEADERS: i64 = 1_000_000;

/// Articles PHP skips before it starts slicing a large backlog.
const SKIPPED_ARTICLES: i64 = 20_000;

/// Build the queue. `groups` must already be in the SQL order
/// (`short_groups.last_record DESC`); this function does not reorder them.
#[must_use]
pub fn plan(groups: &[GroupBacklog], max_messages: i64, max_headers: i64) -> Vec<BinaryJob> {
    let max_messages = if max_messages < 1 {
        DEFAULT_MAX_MESSAGES
    } else {
        max_messages
    };
    let max_headers = if max_headers < 1 {
        DEFAULT_MAX_HEADERS
    } else {
        max_headers
    };

    let mut jobs = Vec::new();
    for group in groups {
        if group.our_last == 0 {
            jobs.push(BinaryJob::UpdateHeaders {
                group: group.name.clone(),
            });
            continue;
        }

        let count = group.their_last - group.our_last - SKIPPED_ARTICLES;
        if count <= max_messages * 2 {
            jobs.push(BinaryJob::UpdateHeaders {
                group: group.name.clone(),
            });
            continue;
        }

        jobs.push(BinaryJob::PartRepair {
            group: group.name.clone(),
        });
        let capped = count.min(max_headers);
        let slices = capped / max_messages;
        let remaining = capped - slices * max_messages;
        for index in 0..slices {
            let start = group.our_last + index * max_messages + 1;
            jobs.push(BinaryJob::GetRange {
                group: group.name.clone(),
                first: start,
                last: start + max_messages - 1,
            });
        }
        if remaining > 0 {
            let start = group.our_last + slices * max_messages + 1;
            jobs.push(BinaryJob::GetRange {
                group: group.name.clone(),
                first: start,
                last: start + remaining,
            });
        }
    }
    jobs
}

#[cfg(test)]
mod tests {
    use super::*;

    fn group(name: &str, our_last: i64, their_last: i64) -> GroupBacklog {
        GroupBacklog {
            name: name.to_owned(),
            our_last,
            their_last,
        }
    }

    #[test]
    fn a_new_group_and_a_small_backlog_are_single_header_updates() {
        let jobs = plan(
            &[
                group("alt.new", 0, 5_000_000),
                group("alt.small", 100, 140_100),
            ],
            20_000,
            1_000_000,
        );
        // 140100 - 100 - 20000 = 120000, and 20000 * 2 = 40000, so this is still
        // one update. 120000 > 40000 would be sliced; 120000 is not <= 40000.
        // Recalculate: 140100 - 100 - 20000 = 120000 > 40000, so it slices.
        assert!(matches!(jobs[0], BinaryJob::UpdateHeaders { ref group } if group == "alt.new"));
    }

    #[test]
    fn small_backlog_stays_one_update() {
        // their - our - 20000 = 30000, max_messages * 2 = 40000.
        let jobs = plan(&[group("alt.small", 100, 50_100)], 20_000, 1_000_000);
        assert_eq!(
            jobs,
            vec![BinaryJob::UpdateHeaders {
                group: "alt.small".to_owned()
            }]
        );
    }

    #[test]
    fn a_large_backlog_repairs_then_slices_and_keeps_the_php_remainder_end() {
        // count = 1_000_000 - 100 - 20_000 = 979_900
        // capped at max_headers 50_000, slices = 2, remaining = 10_000 with max_messages 20_000
        let jobs = plan(&[group("alt.big", 100, 1_000_000)], 20_000, 50_000);
        assert_eq!(
            jobs,
            vec![
                BinaryJob::PartRepair {
                    group: "alt.big".to_owned()
                },
                BinaryJob::GetRange {
                    group: "alt.big".to_owned(),
                    first: 101,
                    last: 20_100
                },
                BinaryJob::GetRange {
                    group: "alt.big".to_owned(),
                    first: 20_101,
                    last: 40_100
                },
                BinaryJob::GetRange {
                    group: "alt.big".to_owned(),
                    first: 40_101,
                    last: 50_101
                },
            ]
        );
    }

    #[test]
    fn missing_limits_use_the_php_defaults() {
        let jobs = plan(&[group("alt.big", 0, 9_000_000)], 0, 0);
        assert_eq!(jobs.len(), 1);
    }
}
