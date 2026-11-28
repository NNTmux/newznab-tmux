//! Environment readers that follow Laravel's `env()` conventions, so the same
//! `.env` / ConfigMap / Secret values drive both the PHP app and this indexer.

use crate::{Error, Result};

/// Raw lookup. Laravel's `env()` maps the literals `null` / `(null)` to "unset"
/// and `empty` / `(empty)` to an empty string; we do the same.
#[must_use]
pub fn get(name: &str) -> Option<String> {
    lookup(name, |key| std::env::var(key).ok())
}

fn lookup(name: &str, source: impl Fn(&str) -> Option<String>) -> Option<String> {
    let raw = source(name)?;
    match raw.to_ascii_lowercase().as_str() {
        "null" | "(null)" => None,
        "empty" | "(empty)" => Some(String::new()),
        _ => Some(raw),
    }
}

#[must_use]
pub fn string_or(name: &str, default: &str) -> String {
    get(name).unwrap_or_else(|| default.to_owned())
}

/// Parses booleans the way Laravel does: `true`/`(true)`/`1`/`yes`/`on` and the
/// false counterparts. Anything else is rejected rather than silently `false`.
pub fn bool_or(name: &str, default: bool) -> Result<bool> {
    parse_bool(name, get(name), default)
}

fn parse_bool(name: &str, value: Option<String>, default: bool) -> Result<bool> {
    let Some(value) = value else {
        return Ok(default);
    };
    match value.trim().to_ascii_lowercase().as_str() {
        "true" | "(true)" | "1" | "yes" | "on" => Ok(true),
        "false" | "(false)" | "0" | "no" | "off" | "" => Ok(false),
        other => Err(Error::InvalidEnv {
            name: name.to_owned(),
            message: format!("expected a boolean, got {other:?}"),
        }),
    }
}

pub fn parse_or<T>(name: &str, default: T) -> Result<T>
where
    T: std::str::FromStr,
    T::Err: std::fmt::Display,
{
    match get(name) {
        Some(value) if !value.trim().is_empty() => {
            value
                .trim()
                .parse()
                .map_err(|err: T::Err| Error::InvalidEnv {
                    name: name.to_owned(),
                    message: err.to_string(),
                })
        }
        _ => Ok(default),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn laravel_literals_are_translated() {
        let source = |key: &str| match key {
            "A" => Some("(null)".to_owned()),
            "B" => Some("(EMPTY)".to_owned()),
            "C" => Some("value".to_owned()),
            _ => None,
        };
        assert_eq!(lookup("A", source), None);
        assert_eq!(lookup("B", source), Some(String::new()));
        assert_eq!(lookup("C", source), Some("value".to_owned()));
        assert_eq!(lookup("D", source), None);
    }

    #[test]
    fn booleans_follow_laravel_and_reject_garbage() {
        assert!(parse_bool("X", Some("(true)".into()), false).unwrap());
        assert!(parse_bool("X", Some("1".into()), false).unwrap());
        assert!(!parse_bool("X", Some("false".into()), true).unwrap());
        assert!(parse_bool("X", None, true).unwrap());
        assert!(parse_bool("X", Some("maybe".into()), true).is_err());
    }
}
