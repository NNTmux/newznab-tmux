use crate::error::{NntpError, Result};

/// Reply codes from RFC 3977 and the XFEATURE extension that the client reads.
pub mod code {
    pub const POSTING_ALLOWED: u16 = 200;
    pub const POSTING_PROHIBITED: u16 = 201;
    pub const LIST_FOLLOWS: u16 = 215;
    pub const OVERVIEW_FOLLOWS: u16 = 224;
    pub const GROUP_SELECTED: u16 = 211;
    pub const NO_SUCH_GROUP: u16 = 411;
    pub const AUTH_ACCEPTED: u16 = 281;
    pub const AUTH_PASSWORD_REQUIRED: u16 = 381;
    pub const COMPRESSION_ENABLED: u16 = 290;
}

/// A single status line: the three-digit code and the text after it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Status {
    pub code: u16,
    pub text: String,
}

impl Status {
    /// Parse `"211 3 1 3 alt.test"`. The code is the first three ASCII digits.
    pub fn parse(line: &str) -> Result<Self> {
        let digits = line
            .get(..3)
            .filter(|digits| digits.bytes().all(|b| b.is_ascii_digit()));
        let Some(digits) = digits else {
            return Err(NntpError::Protocol {
                code: 0,
                text: line.to_owned(),
            });
        };
        let code = digits.parse::<u16>().unwrap_or(0);
        let text = line.get(3..).unwrap_or_default().trim_start().to_owned();
        Ok(Self { code, text })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_code_and_text() {
        let status = Status::parse("224 Overview information follows COMPRESS=GZIP").unwrap();
        assert_eq!(status.code, 224);
        assert_eq!(status.text, "Overview information follows COMPRESS=GZIP");
    }

    #[test]
    fn code_without_text_is_fine() {
        assert_eq!(
            Status::parse("205").unwrap(),
            Status {
                code: 205,
                text: String::new()
            }
        );
    }

    #[test]
    fn rejects_lines_without_a_three_digit_code() {
        assert!(Status::parse("OK").is_err());
        assert!(Status::parse("2x4 nope").is_err());
        assert!(Status::parse("").is_err());
    }
}
