//! The regex stage of `ReleaseCleaningService::releaseCleaner()`: `RegexService`
//! over `release_naming_regexes`, tried after the predb and request-id lookups.

use nntmux_core::naming_regex::{NamedMatch, NamingRegexRow, NamingRegexes};

/// Enabled `release_naming_regexes` rows, compiled and in PHP's try order.
#[derive(Debug)]
pub struct ReleaseNaming {
    regexes: NamingRegexes,
}

impl ReleaseNaming {
    #[must_use]
    pub fn new(rows: impl IntoIterator<Item = NamingRegexRow>) -> Self {
        Self {
            regexes: NamingRegexes::new(rows),
        }
    }

    /// Rows that could not be compiled and therefore never match.
    #[must_use]
    pub fn uncompilable(&self) -> usize {
        self.regexes.uncompilable()
    }

    /// The release name a database regex gives for this subject and group, or `None`
    /// when PHP would fall through to its generic cleaners.
    #[must_use]
    pub fn regex_name(&self, subject: &[u8], group: &str) -> Option<NamedMatch> {
        self.regexes.name(subject, group)
    }
}
