//! `App\Services\XrefService`: which groups an overview line was posted to.

use std::sync::LazyLock;

use nntmux_core::php_regex::PhpRegex;

static WITH_NUMBER: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(
        r"(^[a-zA-Z]{2,3}\.(bin(aries|arios|aer))\.[a-zA-Z0-9]?.+)(:\d+)",
        "",
    )
    .expect("xref pattern is valid")
});

static WITHOUT_NUMBER: LazyLock<PhpRegex> = LazyLock::new(|| {
    PhpRegex::new_with_flags(
        r"(^[a-zA-Z]{2,3}\.(bin(aries|arios|aer))\.[a-zA-Z0-9]?.+)",
        "",
    )
    .expect("xref pattern is valid")
});

/// Tokens PHP keeps, in order. A token is `alt.binaries.foo` or `alt.binaries.foo:12`.
#[must_use]
pub fn tokens(xref: &str) -> Vec<String> {
    if xref.is_empty() {
        return Vec::new();
    }
    xref.split(' ')
        .filter_map(|token| {
            let bytes = token.as_bytes();
            let caps = WITH_NUMBER
                .captures(bytes)
                .or_else(|| WITHOUT_NUMBER.captures(bytes))?;
            Some(String::from_utf8_lossy(caps.first().copied().flatten()?).into_owned())
        })
        .collect()
}

/// Group name to article number, in Xref order. A repeated group keeps its first number.
#[must_use]
pub fn group_article_numbers(xref: &str) -> Vec<(String, i64)> {
    if xref.is_empty() {
        return Vec::new();
    }
    let mut numbers = Vec::new();
    for token in xref.split(' ') {
        let Some(caps) = WITH_NUMBER.captures(token.as_bytes()) else {
            continue;
        };
        let Some(group) = caps.get(1).copied().flatten() else {
            continue;
        };
        let group = String::from_utf8_lossy(group).into_owned();
        if numbers.iter().any(|(name, _)| name == &group) {
            continue;
        }
        let digits = caps.get(4).copied().flatten().unwrap_or_default();
        let number = digits.iter().skip(1).fold(0i64, |acc, byte| {
            acc.saturating_mul(10)
                .saturating_add(i64::from(byte - b'0'))
        });
        numbers.push((group, number));
    }
    numbers
}

/// Group names from [`tokens`], without the `:number`, first occurrence wins.
#[must_use]
pub fn group_names(xref: &str) -> Vec<String> {
    let mut names = Vec::new();
    for token in tokens(xref) {
        let name = token.split(':').next().unwrap_or("").to_owned();
        if !name.is_empty() && !names.contains(&name) {
            names.push(name);
        }
    }
    names
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn tokens_keep_binary_groups_and_drop_the_server_name() {
        let xref = "news.example alt.binaries.foo:10 alt.binaries.bar:3 leftover";
        assert_eq!(
            tokens(xref),
            vec![
                "alt.binaries.foo:10".to_owned(),
                "alt.binaries.bar:3".to_owned()
            ]
        );
        assert_eq!(
            group_names(xref),
            vec!["alt.binaries.foo".to_owned(), "alt.binaries.bar".to_owned()]
        );
        assert_eq!(
            group_article_numbers(xref),
            vec![
                ("alt.binaries.foo".to_owned(), 10),
                ("alt.binaries.bar".to_owned(), 3)
            ]
        );
    }

    #[test]
    fn a_repeated_group_keeps_its_first_number() {
        let xref = "alt.binaries.foo:1 alt.binaries.foo:9";
        assert_eq!(
            group_article_numbers(xref),
            vec![("alt.binaries.foo".to_owned(), 1)]
        );
    }
}
