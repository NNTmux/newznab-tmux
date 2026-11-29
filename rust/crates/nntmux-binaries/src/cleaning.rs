//! `CollectionsCleaningService` after the database regexes miss.
//!
//! Non-music groups get id `-10`. Music groups (`flac`, `lossless`, `mp3`,
//! `music`, `sounds` in the group name) get id `-20`. The replacement patterns
//! are the PHP ones, applied in the same order to the file-counter-stripped subject.

use std::sync::LazyLock;

use nntmux_core::php_regex::PhpRegex;
use nntmux_core::text::php_trim;
use nntmux_core::utf8;

use crate::file_counter;

/// `REGEX_GENERIC_MATCH`.
pub const GENERIC_ID: i64 = -10;
/// `REGEX_MUSIC_MATCH`.
pub const MUSIC_ID: i64 = -20;

const FILE_EXTENSIONS: &str = r#"([\-_](proof|sample|thumbs?))*(\.part\d*(\.rar)?|\.rar|\.7z|\.par2)?(\d{1,3}\.rev"|\.vol\d+\+\d+.+?"|\.[A-Za-z0-9]{2,4}"|")"#;

const GENERIC: [&str; 5] = [
    r#"\d{1,3}([,.\/])\d{1,3}\s([kmg])b|(])?\s\d+KB\s(yENC)?|"?\s\d+\sbytes?|[- ]?\d+([.,])?\d+\s([gkm])?B\s-?(\s?yenc)?|\s\(d{1,3},\d{1,3}\s{K,M,G}B\)\s|yEnc \d+k$|{\d+ yEnc bytes}|yEnc \d+ |\(\d+ ?([kmg])?b(ytes)?\) yEnc$"#,
    r#"AutoRarPar\d{1,5}|\(\d+\)\s?yEnc|\d+(Amateur|Classic)| \d{4,}[a-z]{4,} |.vol\d+\+\d+|.part\d+"#,
    r#"((( \(\d\d\) -|(\d\d)? - \d\d\.|\d{4} \d\d -) | - \d\d-| \d\d\. [a-z]).+| \d\d of \d\d| \dof\d)\.mp3"?|([)(\[\s])\d{1,5}(\/|([\s_])of([\s_])|-)\d{1,5}([)\]\s$:])|\(\d{1,3}\|\d{1,3}\)|[^\d]{4}-\d{1,3}-\d{1,3}\.|\s\d{1,3}\sof\s\d{1,3}\.|\s\d{1,3}\/\d{1,3}|\d{1,3}of\d{1,3}\.|^\d{1,3}\/\d{1,3}\s|\d{1,3} - of \d{1,3}"#,
    r#"(-? [a-z0-9]+-?|\(?\d{4}\)?([_-])[a-z0-9]+)\.jpg"?| [a-z0-9]+\.mu3"?|((\d{1,3})?\.part(\d{1,5})?|\d{1,5} ?|sample|- Partie \d+)?\.(7z|\d{3}(?=([\s"]))|avi|diz|docx?|epub|idx|iso|jpg|m3u|m4a|mds|mkv|mobi|mp4|nfo|nzb|par(\s?2|")|pdf|rar|rev|rtf|r\d\d|sfv|srs|srr|sub|txt|vol.+(par2)|xls|zip|z{2,3})"?|(\s|(\d{2,3})?-)\d{2,3}\.mp3|\d{2,3}\.pdf|\.part\d{1,4}\."#,
    FILE_EXTENSIONS,
];

const MUSIC: [&str; 5] = [
    r#"((( \(\d\d\) -|(\d\d)? - \d\d\.|\d{4} \d\d -) | - \d\d-| \d\d\. [a-z]).+| \d\d of \d\d| \dof\d)\.mp3"?|([(\[\s])\d{1,4}(\/|([\s_])of([\s_])|-)\d{1,4}([)\]\s$:])|\(\d{1,3}\|\d{1,3}\)|-\d{1,3}-\d{1,3}\.|\s\d{1,3}\sof\s\d{1,3}\.|\s\d{1,3}\/\d{1,3}|\d{1,3}of\d{1,3}\.|^\d{1,3}\/\d{1,3}\s|\d{1,3} - of \d{1,3}"#,
    r#"".+"#,
    GENERIC[3],
    GENERIC[0],
    GENERIC[1],
];

static MUSIC_GROUP: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(r"\.(flac|lossless|mp3|music|sounds)", "")
        .expect("music group pattern")
});

static MUSIC_SUBJECT: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(r#"^(\w{10,}-[a-zA-Z0-9]+ ")\d\d-.+?" yEnc$"#, "")
        .expect("music subject pattern")
});

static SHORT_SUBJECT: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(r#"^[\-a-z0-9$ ]{1,7}yEnc$"#, "i").expect("short subject pattern")
});

static GENERIC_PATTERNS: LazyLock<Vec<PhpRegex>> = LazyLock::new(|| compile(&GENERIC));
static MUSIC_PATTERNS: LazyLock<Vec<PhpRegex>> = LazyLock::new(|| compile(&MUSIC));

fn compile(patterns: &[&str]) -> Vec<PhpRegex> {
    patterns
        .iter()
        .map(|pattern| PhpRegex::new_with_flags(pattern, "i").expect("cleaning pattern compiles"))
        .collect()
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CleanName {
    pub regex_id: i64,
    pub name: String,
}

/// Fallback name for a subject no collection regex matched. `subject` is
/// `HeaderParser`'s `$matches[1]`.
#[must_use]
pub fn generic_name(subject: &str, group: &str) -> CleanName {
    if is_music_group(group) {
        if let Some(caps) = MUSIC_SUBJECT.captures(subject.as_bytes())
            && let Some(hit) = caps.get(1).copied().flatten()
        {
            return CleanName {
                regex_id: MUSIC_ID,
                name: utf8::clean(hit).into_owned(),
            };
        }
        return CleanName {
            regex_id: MUSIC_ID,
            name: music_clean(subject),
        };
    }
    CleanName {
        regex_id: GENERIC_ID,
        name: apply(&GENERIC_PATTERNS, subject),
    }
}

fn is_music_group(group: &str) -> bool {
    MUSIC_GROUP.is_match(group.as_bytes())
}

fn apply(patterns: &[PhpRegex], subject: &str) -> String {
    let mut current = file_counter::strip(subject.as_bytes());
    for pattern in patterns {
        current = pattern.replace_all_literal(&current, b" ");
    }
    normalize(&current)
}

fn music_clean(subject: &str) -> String {
    let mut name = apply(&MUSIC_PATTERNS, subject);
    if name.len() <= 10 || SHORT_SUBJECT.is_match(name.as_bytes()) {
        name.push_str(&enhance(subject));
    }
    name
}

fn enhance(subject: &str) -> String {
    let quoted = PhpRegex::new_with_flags(r#".*("[A-Z0-9]+).*?""#, "i")
        .ok()
        .and_then(|regex| regex.captures(subject.as_bytes()))
        .and_then(|caps| {
            caps.get(1)
                .copied()
                .flatten()
                .map(|bytes| String::from_utf8_lossy(bytes).into_owned())
        })
        .unwrap_or_default();
    let separators = PhpRegex::new_with_flags(r"[^A-Z0-9]", "i")
        .ok()
        .map(|regex| {
            let mut out = String::new();
            let mut count = 0;
            let mut rest = subject.as_bytes();
            while count < 3
                && let Some(caps) = regex.captures(rest)
            {
                let Some(hit) = caps.first().copied().flatten() else {
                    break;
                };
                out.push_str(&String::from_utf8_lossy(hit));
                count += 1;
                let start = rest
                    .windows(hit.len())
                    .position(|window| window == hit)
                    .unwrap_or(0);
                rest = &rest[start + hit.len()..];
            }
            out
        })
        .unwrap_or_default();
    let stripped = PhpRegex::new_with_flags(&format!(r#"".+"|[a-z0-9]|{FILE_EXTENSIONS}"#), "i")
        .map(|regex| regex.replace_all_literal(subject.as_bytes(), b""))
        .unwrap_or_else(|_| subject.as_bytes().to_vec());
    format!(
        "{stripped_text}{separators}{quoted}",
        stripped_text = String::from_utf8_lossy(&stripped)
    )
}

fn normalize(bytes: &[u8]) -> String {
    let collapsed = PhpRegex::new_with_flags(r"\s\s+", "")
        .expect("space collapse compiles")
        .replace_all_literal(bytes, b" ");
    utf8::clean(php_trim(&String::from_utf8_lossy(&collapsed)).as_bytes()).into_owned()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_plain_subject_keeps_the_generic_id() {
        let clean = generic_name(
            r#"Some.Release.2024 "file.rar" yEnc"#,
            "alt.binaries.movies",
        );
        assert_eq!(clean.regex_id, GENERIC_ID);
        assert_eq!(clean.name, "Some.Release.2024 file yEnc");
    }

    #[test]
    fn a_music_group_uses_the_music_id() {
        let clean = generic_name("Artist-Album-2024-GROUP", "alt.binaries.mp3");
        assert_eq!(clean.regex_id, MUSIC_ID);
        assert_eq!(clean.name, "Artist-Album-2024-GROUP");
    }
}
