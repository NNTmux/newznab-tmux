//! Port of `App\Support\SubjectFileCounter`: finds the `[03/12]`, `(3 of 12)`,
//! `[-003/102]`, `[62/ 115]` counter in a Usenet subject.
//!
//! Its total becomes `collections.totalfiles`, and stripping it makes every file
//! of a post clean to the same collection name, so both operations must agree.

use std::sync::LazyLock;

use nntmux_core::php_regex::PhpRegex;

/// Opener: `[` or `(` (optionally followed by `-`), or whitespace.
/// Separator: `/` (spaces allowed around it), ` of ` / `_of_`, or `-`.
const COUNTER: &str = r"(?:[\[(]-?\s*|\s)(\d{1,5})(?:\s*/\s*|[\s_]of[\s_]|-)(\d{1,5})";

static PARSE: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(&format!(r"{COUNTER}(?=\s*[\])]|[\s:]|$)"), "i")
        .expect("file counter parse pattern is valid")
});

static STRIP: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(&format!(r"{COUNTER}(?:\s*[\])]|(?=[\s:]|$))"), "i")
        .expect("file counter strip pattern is valid")
});

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct FileCounter {
    pub file_number: u32,
    pub total_files: u32,
}

/// First counter in the subject, or `None` when there is none.
#[must_use]
pub fn parse(subject: &[u8]) -> Option<FileCounter> {
    let caps = PARSE.captures(subject)?;
    Some(FileCounter {
        file_number: digits(caps.get(1).copied().flatten()?),
        total_files: digits(caps.get(2).copied().flatten()?),
    })
}

/// Replace every counter in the subject with a single space.
#[must_use]
pub fn strip(subject: &[u8]) -> Vec<u8> {
    STRIP.replace_all_literal(subject, b" ")
}

/// At most five ASCII digits, so this always fits.
fn digits(raw: &[u8]) -> u32 {
    raw.iter()
        .fold(0u32, |acc, byte| acc * 10 + u32::from(byte - b'0'))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn counter(file_number: u32, total_files: u32) -> Option<FileCounter> {
        Some(FileCounter {
            file_number,
            total_files,
        })
    }

    #[test]
    fn parse_finds_the_file_counter() {
        // Same cases as tests/Unit/SubjectFileCounterTest.php.
        let cases: [(&str, Option<FileCounter>); 8] = [
            (
                r#"[047/112] "79AkCnv41irNMD4objHSnKpPcMfU.part046.rar" yEnc"#,
                counter(47, 112),
            ),
            (
                r#"(025/104) - P2H - "7HXN86Z35492PR.part024.rar" - 4,81 GB - Z9F6KN7SXRCY845 yEnc"#,
                counter(25, 104),
            ),
            (r#"Some.Post 3 of 12 "file.rar" yEnc"#, counter(3, 12)),
            (r#"Some.Post (3-12) "file.rar" yEnc"#, counter(3, 12)),
            (
                r#"DOA-OEEANBRN[-039/102] - "DOA-OEEANBRN.part038.rar" yEnc"#,
                counter(39, 102),
            ),
            (
                r#"Manfred Mann's Earth Band 1 - nightsteff [062/ 115] "1973 - Messin'.part04.rar" yEnc"#,
                counter(62, 115),
            ),
            (r#""4daf2a7aff25c4c5a40003d64d68eee3" yEnc"#, None),
            (r#"Show.S01-12abc "x.mkv" yEnc"#, None),
        ];
        for (subject, expected) in cases {
            assert_eq!(parse(subject.as_bytes()), expected, "{subject}");
        }
    }

    #[test]
    fn strip_removes_counter_and_its_brackets() {
        assert_eq!(
            strip(br#"DOA-OEEANBRN[-039/102] - "a.rar" yEnc"#),
            br#"DOA-OEEANBRN  - "a.rar" yEnc"#
        );
        assert_eq!(
            strip(br#"Earth Band [062/ 115] "b.rar" yEnc"#),
            br#"Earth Band   "b.rar" yEnc"#
        );
        assert_eq!(strip(b"(121/229) - Description"), b"  - Description");
    }
}
