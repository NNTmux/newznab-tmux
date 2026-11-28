//! Text helpers that reproduce PHP / PCRE2 semantics byte for byte.

/// PHP `trim()` default character set: space, `\t`, `\n`, `\r`, NUL and `\x0B`.
#[must_use]
pub fn php_trim(value: &str) -> &str {
    value.trim_matches(|c| matches!(c, ' ' | '\t' | '\n' | '\r' | '\0' | '\x0B'))
}

/// PHP `trim()` on a raw byte string (headers are not guaranteed to be UTF-8).
#[must_use]
pub fn php_trim_bytes(value: &[u8]) -> &[u8] {
    const TRIMMED: [u8; 6] = [b' ', b'\t', b'\n', b'\r', 0, 0x0B];
    let start = value.iter().position(|byte| !TRIMMED.contains(byte));
    let Some(start) = start else {
        return &[];
    };
    let end = value
        .iter()
        .rposition(|byte| !TRIMMED.contains(byte))
        .map_or(start, |index| index + 1);
    &value[start..end]
}

/// `\s` as PCRE2 matches it with `/u` (PHP sets both `PCRE2_UTF` and `PCRE2_UCP`):
/// anything in `\p{Z}`, `\h` or `\v`.
///
/// This differs slightly from [`char::is_whitespace`] (U+180E is included here).
#[must_use]
pub fn is_pcre_ucp_space(c: char) -> bool {
    matches!(
        c,
        '\t'..='\r'
            | ' '
            | '\u{85}'
            | '\u{A0}'
            | '\u{1680}'
            | '\u{180E}'
            | '\u{2000}'..='\u{200A}'
            | '\u{2028}'
            | '\u{2029}'
            | '\u{202F}'
            | '\u{205F}'
            | '\u{3000}'
    )
}

/// `preg_replace('/\s+/u', ' ', $value)` for a valid UTF-8 string.
#[must_use]
pub fn collapse_whitespace(value: &str) -> String {
    let mut out = String::with_capacity(value.len());
    let mut in_run = false;
    for c in value.chars() {
        if is_pcre_ucp_space(c) {
            if !in_run {
                out.push(' ');
                in_run = true;
            }
        } else {
            out.push(c);
            in_run = false;
        }
    }
    out
}

/// PHP `mb_strtolower($value, 'UTF-8')`.
#[must_use]
pub fn mb_strtolower(value: &str) -> String {
    value.to_lowercase()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn php_trim_uses_the_php_character_set() {
        assert_eq!(php_trim(" \t\r\n\0\x0B abc \0"), "abc");
        // Unicode spaces are not trimmed by PHP's trim().
        assert_eq!(php_trim("\u{a0}abc\u{a0}"), "\u{a0}abc\u{a0}");
    }

    #[test]
    fn php_trim_bytes_matches_php_trim() {
        assert_eq!(php_trim_bytes(b" \t<id@x>\r\n\0"), b"<id@x>");
        assert_eq!(php_trim_bytes(b"   "), b"");
        assert_eq!(php_trim_bytes(b""), b"");
        assert_eq!(php_trim_bytes(b"a b"), b"a b");
    }

    #[test]
    fn whitespace_runs_collapse_to_one_space() {
        assert_eq!(collapse_whitespace("a  \t b\u{a0}\u{3000}c"), "a b c");
        assert_eq!(collapse_whitespace("  lead"), " lead");
        assert_eq!(collapse_whitespace("nospace"), "nospace");
    }

    #[test]
    fn pcre_space_includes_nel_and_mongolian_vowel_separator() {
        assert!(is_pcre_ucp_space('\u{85}'));
        assert!(is_pcre_ucp_space('\u{180E}'));
        assert!(!is_pcre_ucp_space('\u{200B}'));
        assert!(!is_pcre_ucp_space('a'));
    }
}
