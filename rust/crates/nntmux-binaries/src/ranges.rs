//! Article windows inside one group: `BinariesService::calculateNewGroupRange()`,
//! `calculateExistingGroupRange()`, the chunk loop in `processArticleRange()`, and
//! `groupMissingPartsIntoRanges()`.

/// Where a scan of one group starts and stops.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ArticleWindow {
    pub first: i64,
    pub last: i64,
    /// The article the cursor moves to when the server returns nothing.
    pub group_last: i64,
    pub total: i64,
    pub is_new: bool,
}

/// `GROUP` reply plus the settings that size a brand-new group.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ServerSpan {
    pub first: i64,
    pub last: i64,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct NewGroupScan {
    pub server: ServerSpan,
    /// `max_messages`, also the leftover buffer at the head of the group.
    pub message_buffer: i64,
    pub messages_to_scan: i64,
    /// Set when `new_group_scan_method` is days. `daytopost` (M4) supplies the value.
    pub days_first: Option<i64>,
}

/// A new group's first window. `days_first` replaces the message-count start, which
/// is how `calculateNewGroupRange()` uses `daytopost`.
#[must_use]
pub fn new_group_window(scan: NewGroupScan) -> ArticleWindow {
    let buffer = scan.message_buffer.max(0);
    let first = if let Some(days_first) = scan.days_first {
        days_first
    } else if scan.server.first >= scan.server.last - (scan.messages_to_scan + buffer) {
        scan.server.first
    } else {
        scan.server.last - (scan.messages_to_scan + buffer)
    };
    bounded_window(first, scan.server.last, buffer, true)
}

/// An existing group's next window, capped by `max_headers` when that is positive.
#[must_use]
pub fn existing_group_window(
    our_last: i64,
    server_last: i64,
    message_buffer: i64,
    max_headers: i64,
) -> ArticleWindow {
    let buffer = message_buffer.max(1);
    let first = our_last;
    let total_count = server_last - first;
    let leave_over = if total_count > buffer * 2 {
        (total_count % buffer) + buffer
    } else {
        // `round(n / 2, PHP_ROUND_HALF_DOWN)` for a positive n is integer division.
        total_count / 2
    };
    let mut window = bounded_window(first, server_last, leave_over, false);
    if max_headers > 0 && max_headers < (window.group_last - first) {
        window.group_last = first + max_headers;
        window.last = window.group_last;
        window.total = window.group_last - first;
    }
    window
}

fn bounded_window(first: i64, server_last: i64, leave_over: i64, is_new: bool) -> ArticleWindow {
    let mut last = server_last - leave_over;
    if last < first {
        last = first;
    }
    ArticleWindow {
        first,
        last,
        group_last: last,
        total: last - first,
        is_new,
    }
}

/// The XOVER slices `processArticleRange()` issues. The first article of the window
/// is not requested: PHP increments `first` before every scan.
#[must_use]
pub fn scan_slices(window: ArticleWindow, message_buffer: i64) -> Vec<(i64, i64)> {
    if window.total <= 0 {
        return Vec::new();
    }
    let buffer = message_buffer.max(1);
    let mut slices = Vec::new();
    let mut first = window.first;
    let mut last = window.last;
    loop {
        if window.total > buffer {
            last = (first + buffer).min(window.group_last);
        }
        first += 1;
        if first <= last {
            slices.push((first, last));
        }
        if last == window.group_last {
            break;
        }
        first = last;
    }
    slices
}

/// One part-repair XOVER and the article numbers inside it that are actually missing.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RepairRange {
    pub from: i64,
    pub to: i64,
    pub numbers: Vec<i64>,
}

/// `groupMissingPartsIntoRanges()`. A gap larger than `message_buffer / 4` starts a
/// new range. The threshold is a float division, as in PHP.
#[must_use]
pub fn repair_ranges(mut numbers: Vec<i64>, message_buffer: i64) -> Vec<RepairRange> {
    if numbers.is_empty() {
        return Vec::new();
    }
    numbers.sort_unstable();
    numbers.dedup();
    let threshold = message_buffer as f64 / 4.0;
    let mut ranges = Vec::new();
    let mut from = numbers[0];
    let mut to = numbers[0];
    let mut list = Vec::new();
    for number in numbers {
        if (number - from) as f64 > threshold {
            ranges.push(RepairRange {
                from,
                to,
                numbers: list,
            });
            from = number;
            list = Vec::new();
        }
        list.push(number);
        to = number;
    }
    ranges.push(RepairRange {
        from,
        to,
        numbers: list,
    });
    ranges
}

/// Article numbers in `first..=last` that the server did not return.
#[must_use]
pub fn missing_numbers(first: i64, last: i64, received: &[i64]) -> Vec<i64> {
    if last < first {
        return Vec::new();
    }
    let mut seen = vec![false; usize::try_from(last - first + 1).unwrap_or(usize::MAX)];
    for number in received {
        if (first..=last).contains(number)
            && let Ok(index) = usize::try_from(number - first)
            && let Some(slot) = seen.get_mut(index)
        {
            *slot = true;
        }
    }
    seen.iter()
        .enumerate()
        .filter(|(_, present)| !**present)
        .map(|(index, _)| first + i64::try_from(index).unwrap_or(first))
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_new_group_keeps_a_buffer_and_scans_the_newest_messages() {
        let window = new_group_window(NewGroupScan {
            server: ServerSpan {
                first: 1,
                last: 100_000,
            },
            message_buffer: 20_000,
            messages_to_scan: 50_000,
            days_first: None,
        });
        assert_eq!(window.first, 30_000);
        assert_eq!(window.last, 80_000);
        assert_eq!(window.total, 50_000);
        assert!(window.is_new);
        assert_eq!(
            scan_slices(window, 20_000),
            vec![(30_001, 50_000), (50_001, 70_000), (70_001, 80_000)]
        );
    }

    #[test]
    fn a_short_new_group_starts_at_the_server_first() {
        let window = new_group_window(NewGroupScan {
            server: ServerSpan {
                first: 90,
                last: 100,
            },
            message_buffer: 20,
            messages_to_scan: 50,
            days_first: None,
        });
        assert_eq!(window.first, 90);
        // 100 - 20 is below the first article, so the window collapses onto it.
        assert_eq!(window.last, 90);
        assert_eq!(window.total, 0);
        assert!(scan_slices(window, 20).is_empty());
    }

    #[test]
    fn days_mode_uses_the_supplied_article() {
        let window = new_group_window(NewGroupScan {
            server: ServerSpan {
                first: 1,
                last: 100_000,
            },
            message_buffer: 20_000,
            messages_to_scan: 50_000,
            days_first: Some(70_000),
        });
        assert_eq!(window.first, 70_000);
        assert_eq!(window.last, 80_000);
    }

    #[test]
    fn an_existing_group_leaves_a_buffer_and_honours_the_header_cap() {
        let window = existing_group_window(1_000, 50_000, 20_000, 0);
        // total_count 49000 > 40000, leftover = 49000 % 20000 + 20000 = 29000
        assert_eq!(window.first, 1_000);
        assert_eq!(window.last, 21_000);
        assert!(!window.is_new);

        let capped = existing_group_window(1_000, 50_000, 20_000, 5_000);
        assert_eq!(capped.last, 6_000);
        assert_eq!(capped.total, 5_000);
    }

    #[test]
    fn a_small_existing_gap_is_split_in_half_rounding_down() {
        let window = existing_group_window(10, 15, 20_000, 0);
        // total_count 5 <= 40000, leftover = 5/2 = 2, last = 13
        assert_eq!((window.first, window.last, window.total), (10, 13, 3));
        assert_eq!(scan_slices(window, 20_000), vec![(11, 13)]);
    }

    #[test]
    fn repair_ranges_split_on_a_quarter_buffer_gap() {
        let ranges = repair_ranges(vec![1, 2, 3, 20, 21], 20);
        // threshold 5, so 20 - 1 > 5 starts a new range.
        assert_eq!(ranges[0].numbers, vec![1, 2, 3]);
        assert_eq!((ranges[0].from, ranges[0].to), (1, 3));
        assert_eq!(ranges[1].numbers, vec![20, 21]);
    }

    #[test]
    fn missing_numbers_are_the_holes_in_the_requested_span() {
        assert_eq!(missing_numbers(5, 8, &[5, 7, 100]), vec![6, 8]);
        assert!(missing_numbers(3, 1, &[1]).is_empty());
    }
}
