//! Identity hashes stored in the shared schema. They must match the PHP
//! implementation exactly, otherwise PHP and Rust would create duplicate
//! collections and binaries for the same upload.

use md5::{Digest as _, Md5};
use sha1::Sha1;

use crate::text::{collapse_whitespace, mb_strtolower, php_trim};

/// `collections.collectionhash` (`BINARY(20)`): raw `sha1($cleanName . $totalFiles)`
/// (`CollectionHandler::getOrCreateCollection()`). The group is deliberately not
/// part of the key, so cross-posted uploads share one collection.
#[must_use]
pub fn collection_hash(clean_name: &str, total_files: u32) -> [u8; 20] {
    let mut hasher = Sha1::new();
    hasher.update(clean_name.as_bytes());
    hasher.update(total_files.to_string().as_bytes());
    hasher.finalize().into()
}

/// `binaries.binaryhash` (`BINARY(16)`), `BinaryHandler::identityHash()`.
///
/// `subject` and `poster` must already be passed through `Utf8::clean`
/// ([`crate::utf8::clean`]).
#[must_use]
pub fn binary_identity_hash(file_number: u32, subject: &str, poster: &str) -> [u8; 16] {
    let mut hasher = Md5::new();
    if file_number > 0 {
        hasher.update(format!("file:{file_number}").as_bytes());
    } else {
        hasher.update(b"subject:");
        hasher.update(normalize_identity_part(subject).as_bytes());
        hasher.update(b"\0poster:");
        hasher.update(normalize_identity_part(poster).as_bytes());
    }
    hasher.finalize().into()
}

fn normalize_identity_part(value: &str) -> String {
    mb_strtolower(php_trim(&collapse_whitespace(value)))
}

/// Lowercase hex, matching MariaDB's `LOWER(HEX(col))`.
#[must_use]
pub fn to_hex(bytes: &[u8]) -> String {
    use std::fmt::Write as _;

    bytes
        .iter()
        .fold(String::with_capacity(bytes.len() * 2), |mut out, byte| {
            let _ = write!(out, "{byte:02x}");
            out
        })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn collection_hash_concatenates_name_and_file_count() {
        assert_eq!(
            to_hex(&collection_hash("Some.Post", 12)),
            "693d7b82f1e7bc9a3ba943002171382c9ec4d4a9"
        );
        assert_eq!(
            to_hex(&collection_hash("", 0)),
            "b6589fc6ab0dc82cf12099d1c2d40ab994e8410c"
        );
    }

    #[test]
    fn numbered_binaries_hash_only_the_file_number() {
        assert_eq!(
            to_hex(&binary_identity_hash(1, "ignored", "ignored")),
            "59adaf3f0820898ecf0da97ceab30eab"
        );
        assert_eq!(
            to_hex(&binary_identity_hash(47, "x", "y")),
            "6424662185a10094275e2ebaef025301"
        );
    }

    #[test]
    fn unnumbered_binaries_hash_normalized_subject_and_poster() {
        let hash = binary_identity_hash(
            0,
            "  Some   Post \"file.rar\"  yEnc ",
            "Poster   <p@example.com>",
        );
        assert_eq!(to_hex(&hash), "5d90fbe9cde69674e6267e35e63ea369");
    }

    #[test]
    fn unnumbered_binaries_lowercase_unicode() {
        assert_eq!(
            to_hex(&binary_identity_hash(0, "É Post", "ÜNÏ")),
            "7a8e67b4ceab1d546cdb2f7e529be2a0"
        );
    }
}
