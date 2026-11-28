//! Port of `App\Support\Utf8::clean()`.
//!
//! PHP returns valid UTF-8 unchanged and otherwise calls
//! `mb_convert_encoding($value, 'UTF-8', mb_list_encodings())`, i.e. it
//! auto-detects the source charset among every mbstring encoding.
//!
//! The valid-UTF-8 path is exact. The invalid path currently decodes bytes as
//! ISO-8859-1, which is what mbstring's `8bit` pseudo-encoding does and is the
//! most likely outcome of the auto-detection for raw Usenet headers.
//!
//! TODO(parity): confirm against `rust:export-parity-fixtures` output once PHP
//! is available locally; this is the one known behavioural risk in this crate.

use std::borrow::Cow;

#[must_use]
pub fn clean(value: &[u8]) -> Cow<'_, str> {
    match std::str::from_utf8(value) {
        Ok(valid) => Cow::Borrowed(valid),
        Err(_) => Cow::Owned(value.iter().map(|&byte| char::from(byte)).collect()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn valid_utf8_passes_through_untouched() {
        assert!(matches!(
            clean("Ünïcode ✓".as_bytes()),
            Cow::Borrowed("Ünïcode ✓")
        ));
        assert_eq!(clean(b""), "");
    }

    #[test]
    fn invalid_utf8_is_decoded_as_single_byte_text() {
        assert_eq!(clean(b"caf\xe9"), "café");
        // A lone continuation byte is invalid UTF-8.
        assert_eq!(clean(b"a\x80b"), "a\u{80}b");
    }
}
