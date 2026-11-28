//! Subject parsing and validation of raw NNTP overview headers
//! (`HeaderParser::parse()` and `PartHandler::validationError()`).

use std::sync::LazyLock;

use nntmux_core::php_regex::PhpRegex;
use nntmux_core::text::php_trim_bytes;
use thiserror::Error;

/// `^\s*(?!Usenet Index Post)(.+?)\s+\((\d+)\/(\d+)\)`: the base subject plus the
/// `(part/total)` counter.
static SUBJECT: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(r"^\s*(?!Usenet Index Post)(.+?)\s+\((\d+)/(\d+)\)", "")
        .expect("subject pattern is valid")
});

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SubjectParts {
    /// `$matches[1]`, with ` yEnc` appended when the subject did not contain it.
    pub name: Vec<u8>,
    pub part_number: u64,
    pub total_parts: u64,
}

/// Returns `None` for subjects that are not a multi-part post (PHP counts those
/// as `notYEnc`).
#[must_use]
pub fn parse_subject(subject: &[u8]) -> Option<SubjectParts> {
    let caps = SUBJECT.captures(subject)?;
    let mut name = (*caps.get(1)?.as_ref()?).to_vec();
    if !contains_ignore_ascii_case(subject, b"yenc") {
        name.extend_from_slice(b" yEnc");
    }
    Some(SubjectParts {
        name,
        part_number: saturating_int(caps.get(2).copied().flatten()?),
        total_parts: saturating_int(caps.get(3).copied().flatten()?),
    })
}

/// The two reasons `PartHandler::validationError()` rejects a header.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Error)]
pub enum PartError {
    #[error("Invalid part number")]
    InvalidPartNumber,
    #[error("Invalid message ID")]
    InvalidMessageId,
}

/// Mirrors `PartHandler::validationError()`: part number above zero and a
/// non-empty, at most 255 byte, printable-ASCII message id (after PHP `trim()`).
pub fn validate_part(part_number: u64, message_id: &[u8]) -> Result<(), PartError> {
    if part_number == 0 {
        return Err(PartError::InvalidPartNumber);
    }
    let message_id = php_trim_bytes(message_id);
    if message_id.is_empty()
        || message_id.len() > 255
        || !message_id.iter().all(|byte| (0x20..=0x7E).contains(byte))
    {
        return Err(PartError::InvalidMessageId);
    }
    Ok(())
}

/// `HeaderParser::getArticleRange()`: lowest and highest article number inside
/// the requested range. Numbers outside it are ignored because a bogus number
/// saved as `last_record` would make the group re-scan from article 0.
#[must_use]
pub fn article_range(
    numbers: impl IntoIterator<Item = u64>,
    first: Option<u64>,
    last: Option<u64>,
) -> Option<(u64, u64)> {
    numbers
        .into_iter()
        .filter(|number| first.is_none_or(|first| *number >= first))
        .filter(|number| last.is_none_or(|last| *number <= last))
        .fold(None, |range, number| match range {
            None => Some((number, number)),
            Some((low, high)) => Some((low.min(number), high.max(number))),
        })
}

/// PHP `(int)` cast of a digit string: values beyond `PHP_INT_MAX` saturate.
fn saturating_int(digits: &[u8]) -> u64 {
    digits.iter().fold(0u64, |acc, byte| {
        acc.saturating_mul(10)
            .saturating_add(u64::from(byte - b'0'))
    })
}

fn contains_ignore_ascii_case(haystack: &[u8], needle: &[u8]) -> bool {
    haystack
        .windows(needle.len())
        .any(|window| window.eq_ignore_ascii_case(needle))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_base_subject_and_part_counter() {
        let parsed = parse_subject(br#"[01/10] - "file.rar" yEnc (3/15)"#).unwrap();
        assert_eq!(parsed.name, br#"[01/10] - "file.rar" yEnc"#);
        assert_eq!(parsed.part_number, 3);
        assert_eq!(parsed.total_parts, 15);
    }

    #[test]
    fn appends_yenc_when_the_subject_lacks_it() {
        let parsed = parse_subject(br#"Some.Post "file.rar" (1/2)"#).unwrap();
        assert_eq!(parsed.name, br#"Some.Post "file.rar" yEnc"#);

        let upper = parse_subject(br#"Some.Post "file.rar" YENC (1/2)"#).unwrap();
        assert_eq!(upper.name, br#"Some.Post "file.rar" YENC"#);
    }

    #[test]
    fn rejects_non_multipart_and_index_posts() {
        assert!(parse_subject(b"just some text").is_none());
        assert!(parse_subject(b"Usenet Index Post (1/10)").is_none());
        assert!(parse_subject(b"").is_none());
    }

    #[test]
    fn index_post_exclusion_is_defeated_by_two_leading_spaces() {
        // PHP quirk kept on purpose: `\s*` backtracks to leave one space, so the
        // negative lookahead no longer sees "Usenet Index Post" and the line parses.
        let parsed = parse_subject(b"  Usenet Index Post (1/10)").unwrap();
        assert_eq!(parsed.name, b" Usenet Index Post yEnc");
    }

    #[test]
    fn huge_counters_saturate_instead_of_wrapping() {
        let parsed = parse_subject(b"x (99999999999999999999999/5)").unwrap();
        assert_eq!(parsed.part_number, u64::MAX);
        assert_eq!(parsed.total_parts, 5);
    }

    #[test]
    fn part_validation_matches_php() {
        assert_eq!(validate_part(1, b"<abc@news>"), Ok(()));
        assert_eq!(
            validate_part(0, b"<abc@news>"),
            Err(PartError::InvalidPartNumber)
        );
        assert_eq!(validate_part(1, b"  "), Err(PartError::InvalidMessageId));
        assert_eq!(validate_part(1, b""), Err(PartError::InvalidMessageId));
        assert_eq!(
            validate_part(1, "<é@news>".as_bytes()),
            Err(PartError::InvalidMessageId)
        );
        assert_eq!(
            validate_part(1, b"<a\x01b>"),
            Err(PartError::InvalidMessageId)
        );
        assert_eq!(validate_part(1, &[b'a'; 255]), Ok(()));
        assert_eq!(
            validate_part(1, &[b'a'; 256]),
            Err(PartError::InvalidMessageId)
        );
        // Whitespace around the id is trimmed before validation.
        assert_eq!(validate_part(1, b" <abc@news>\r\n"), Ok(()));
    }

    #[test]
    fn article_range_ignores_numbers_outside_the_request() {
        assert_eq!(article_range([5, 3, 9, 4], None, None), Some((3, 9)));
        assert_eq!(
            article_range([5, 3, 9, 4_000_000_000], Some(3), Some(10)),
            Some((3, 9))
        );
        assert_eq!(article_range([1, 2], Some(5), Some(10)), None);
        assert_eq!(article_range(std::iter::empty(), None, None), None);
    }
}
