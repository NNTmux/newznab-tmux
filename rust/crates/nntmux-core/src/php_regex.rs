//! PHP-style regular expressions on top of PCRE2.
//!
//! The database stores patterns exactly as PHP's `preg_match()` takes them:
//! delimiters plus modifiers (`/…/ui`, `#…#i`). The seeded `collection_regexes`,
//! `release_naming_regexes` and `binaryblacklist` rules rely on named groups,
//! backreferences and word boundaries, and the categorizers use lookarounds, so
//! the Rust `regex` crate is not an option. PHP itself uses PCRE2, which keeps
//! behaviour identical.

use pcre2::bytes::{Regex, RegexBuilder};

use crate::{Error, Result};

#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
struct Modifiers {
    caseless: bool,
    multi_line: bool,
    dotall: bool,
    extended: bool,
    utf: bool,
}

#[derive(Debug, Clone)]
pub struct PhpRegex {
    regex: Regex,
    source: String,
}

impl PhpRegex {
    /// Compile a delimited PHP pattern such as `/^foo(?P<match0>\d+)$/i`.
    pub fn new(pattern: &str) -> Result<Self> {
        let (body, modifiers) = split_delimited(pattern)?;
        Self::from_parts(body, modifiers, pattern)
    }

    /// Compile an undelimited pattern with PHP modifier letters, for patterns
    /// that live in code rather than the database (e.g. `new_with_flags("…", "i")`).
    pub fn new_with_flags(body: &str, flags: &str) -> Result<Self> {
        let modifiers = parse_modifiers(flags, body)?;
        Self::from_parts(body, modifiers, body)
    }

    fn from_parts(body: &str, modifiers: Modifiers, source: &str) -> Result<Self> {
        let regex = RegexBuilder::new()
            .caseless(modifiers.caseless)
            .multi_line(modifiers.multi_line)
            .dotall(modifiers.dotall)
            .extended(modifiers.extended)
            .utf(modifiers.utf)
            // PHP enables Unicode properties for \w, \d, \s whenever /u is set.
            .ucp(modifiers.utf)
            .jit_if_available(true)
            .build(body)
            .map_err(|err| Error::InvalidRegex(format!("{source}: {err}")))?;
        Ok(Self {
            regex,
            source: source.to_owned(),
        })
    }

    #[must_use]
    pub fn source(&self) -> &str {
        &self.source
    }

    /// `preg_match($pattern, $subject) === 1`. A match error (for example
    /// invalid UTF-8 under `/u`, or exceeding the match limit) counts as no
    /// match, like PHP's `false`.
    #[must_use]
    pub fn is_match(&self, subject: &[u8]) -> bool {
        self.regex.is_match(subject).unwrap_or(false)
    }

    /// `preg_match($pattern, $subject, $m)`: the numbered captures, `None` for a
    /// group that did not participate. Index 0 is the whole match.
    #[must_use]
    pub fn captures<'s>(&self, subject: &'s [u8]) -> Option<Vec<Option<&'s [u8]>>> {
        let caps = self.regex.captures(subject).ok().flatten()?;
        Some(
            (0..caps.len())
                .map(|index| caps.get(index).map(|m| m.as_bytes()))
                .collect(),
        )
    }

    /// `preg_replace($pattern, $replacement, $subject)` with a literal
    /// replacement (no `$1` / `\1` references). Like PHP, a match error returns
    /// the subject unchanged.
    #[must_use]
    pub fn replace_all_literal(&self, subject: &[u8], replacement: &[u8]) -> Vec<u8> {
        let mut out = Vec::with_capacity(subject.len());
        let mut last_end = 0;
        for found in self.regex.find_iter(subject) {
            let Ok(found) = found else {
                return subject.to_vec();
            };
            out.extend_from_slice(&subject[last_end..found.start()]);
            out.extend_from_slice(replacement);
            last_end = found.end();
        }
        out.extend_from_slice(&subject[last_end..]);
        out
    }

    /// `RegexService::_matchRegex()` for `collection_regexes` and
    /// `release_naming_regexes`: concatenate every *named* capture group in
    /// byte-wise key order, skipping groups whose name contains `reqid` or
    /// `parts` (case-insensitive). Returns an empty string when nothing matched.
    #[must_use]
    pub fn named_groups_concat(&self, subject: &[u8]) -> Vec<u8> {
        let Some(caps) = self.regex.captures(subject).ok().flatten() else {
            return Vec::new();
        };

        let mut named: Vec<(&str, usize)> = self
            .regex
            .capture_names()
            .iter()
            .enumerate()
            .filter_map(|(index, name)| name.as_deref().map(|name| (name, index)))
            .filter(|(name, _)| !is_ignored_group_name(name))
            .collect();
        named.sort_by(|a, b| a.0.as_bytes().cmp(b.0.as_bytes()));

        let mut out = Vec::new();
        for (_, index) in named {
            if let Some(group) = caps.get(index) {
                out.extend_from_slice(group.as_bytes());
            }
        }
        out
    }
}

fn is_ignored_group_name(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    lower.contains("reqid") || lower.contains("parts")
}

/// Split `/body/flags` the way PHP's `pcre_get_compiled_regex_cache()` does:
/// skip leading whitespace, take the first character as delimiter, scan to the
/// first unescaped closing delimiter (bracket styles nest), then read modifiers.
fn split_delimited(pattern: &str) -> Result<(&str, Modifiers)> {
    let trimmed = pattern.trim_start_matches(|c: char| c.is_ascii_whitespace());
    let mut chars = trimmed.char_indices();
    let Some((_, start)) = chars.next() else {
        return Err(Error::InvalidRegex("empty regular expression".into()));
    };
    if start.is_alphanumeric() || start == '\\' || start == '\0' {
        return Err(Error::InvalidRegex(format!(
            "delimiter must not be alphanumeric, backslash or NUL: {pattern}"
        )));
    }
    let end = match start {
        '(' => ')',
        '[' => ']',
        '{' => '}',
        '<' => '>',
        other => other,
    };
    let body_start = start.len_utf8();

    let mut depth = 1usize;
    let mut escaped = false;
    let mut body_end = None;
    for (offset, c) in chars {
        if escaped {
            escaped = false;
            continue;
        }
        if c == '\\' {
            escaped = true;
        } else if c == end {
            depth -= 1;
            if depth == 0 {
                body_end = Some(offset);
                break;
            }
        } else if c == start && start != end {
            depth += 1;
        }
    }
    let Some(body_end) = body_end else {
        return Err(Error::InvalidRegex(format!(
            "no ending delimiter '{end}' found: {pattern}"
        )));
    };

    let body = &trimmed[body_start..body_end];
    let flags = &trimmed[body_end + end.len_utf8()..];
    Ok((body, parse_modifiers(flags, pattern)?))
}

fn parse_modifiers(flags: &str, pattern: &str) -> Result<Modifiers> {
    let mut modifiers = Modifiers::default();
    for flag in flags.chars() {
        match flag {
            'i' => modifiers.caseless = true,
            'm' => modifiers.multi_line = true,
            's' => modifiers.dotall = true,
            'x' => modifiers.extended = true,
            'u' => modifiers.utf = true,
            // PHP ignores whitespace in the modifier list (the seeded rules contain `/ `).
            ' ' | '\n' | '\r' => {}
            other => {
                return Err(Error::InvalidRegex(format!(
                    "unsupported modifier '{other}': {pattern}"
                )));
            }
        }
    }
    Ok(modifiers)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_slash_and_hash_delimiters_with_modifiers() {
        let slash = PhpRegex::new(r"/^abc\/def$/i").unwrap();
        assert!(slash.is_match(b"ABC/DEF"));

        let hash = PhpRegex::new(r"#^a/b#").unwrap();
        assert!(hash.is_match(b"a/b"));
        assert!(!hash.is_match(b"A/B"));
    }

    #[test]
    fn ignores_whitespace_after_modifiers_like_php() {
        let regex = PhpRegex::new("/abc/i ").unwrap();
        assert!(regex.is_match(b"ABC"));
    }

    #[test]
    fn bracket_delimiters_nest() {
        let regex = PhpRegex::new("{a{2}}").unwrap();
        assert!(regex.is_match(b"aa"));
        assert!(!regex.is_match(b"a"));
    }

    #[test]
    fn rejects_bad_patterns() {
        assert!(PhpRegex::new("").is_err());
        assert!(PhpRegex::new("abc").is_err());
        assert!(PhpRegex::new("/abc").is_err());
        assert!(PhpRegex::new("/abc/Z").is_err());
        assert!(PhpRegex::new("/(unclosed/").is_err());
    }

    #[test]
    fn supports_lookarounds_and_backreferences() {
        let lookahead =
            PhpRegex::new(r"/^\s*(?!Usenet Index Post)(.+?)\s+\((\d+)\/(\d+)\)/").unwrap();
        assert!(lookahead.is_match(b"Some.Post (1/10)"));
        assert!(!lookahead.is_match(b"Usenet Index Post (1/10)"));

        let backref = PhpRegex::new(r"/(\w)\1/").unwrap();
        assert!(backref.is_match(b"aa"));
        assert!(!backref.is_match(b"ab"));
    }

    #[test]
    fn captures_expose_numbered_groups() {
        let regex = PhpRegex::new(r"/^\s*(?!Usenet Index Post)(.+?)\s+\((\d+)\/(\d+)\)/").unwrap();
        let caps = regex
            .captures(b"Some.Post [01/10] \"a.rar\" yEnc (2/15)")
            .unwrap();
        assert_eq!(caps[1], Some(&b"Some.Post [01/10] \"a.rar\" yEnc"[..]));
        assert_eq!(caps[2], Some(&b"2"[..]));
        assert_eq!(caps[3], Some(&b"15"[..]));
    }

    #[test]
    fn named_groups_concatenate_in_key_order_and_skip_reqid_and_parts() {
        let regex = PhpRegex::new(
            r"/^(?P<match1>\w+)-(?P<match0>\w+)-(?P<reqid>\d+)-(?P<parts>\d+)-(?P<match10>\w+)-(\w+)$/",
        )
        .unwrap();
        // match0 < match1 < match10 (byte order); numbered, reqid and parts groups are ignored.
        assert_eq!(
            regex.named_groups_concat(b"one-zero-123-4-ten-ignored"),
            b"zerooneten".to_vec()
        );
    }

    #[test]
    fn named_groups_concat_is_empty_without_a_match() {
        let regex = PhpRegex::new(r"/(?P<match0>\d+)/").unwrap();
        assert!(regex.named_groups_concat(b"letters only").is_empty());
    }

    #[test]
    fn invalid_utf8_under_the_u_flag_is_no_match() {
        let regex = PhpRegex::new("/caf./u").unwrap();
        assert!(regex.is_match("café".as_bytes()));
        assert!(!regex.is_match(b"caf\xe9"));
    }

    #[test]
    fn unicode_modifier_enables_unicode_classes() {
        let with_u = PhpRegex::new(r"/^\w+$/u").unwrap();
        let without_u = PhpRegex::new(r"/^\w+$/").unwrap();
        assert!(with_u.is_match("café".as_bytes()));
        assert!(!without_u.is_match("café".as_bytes()));
    }
}
