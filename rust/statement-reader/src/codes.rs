//! M-Pesa receipt codes and account numbers found inside a transaction description.

use regex::bytes::Regex;
use std::sync::LazyLock;

// ASCII-only (`-u`), case-insensitive: the same as PHP's pattern without the `u` flag.
static ACCOUNT: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?i-u)\bAcc(?:ount)?\.?\s*(?:No\.?)?\s*[:#]?\s*([A-Za-z0-9-]+)").unwrap());

/// A receipt code as M-Pesa writes it: ten capital letters and digits.
pub fn is_receipt(code: &str) -> bool {
    code.len() == 10 && code.bytes().all(|b| b.is_ascii_uppercase() || b.is_ascii_digit())
}

/// The M-Pesa code inside "MPS 254712345678 UGB82AX6B1 JANE DOE"; "" if none.
///
/// PHP's pattern is `\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z][A-Z0-9]*[A-Z])[A-Z][A-Z0-9]{9}\b` on the upper-cased
/// text. Rust's regex has no lookahead, so the same rule is written out: ten letters and digits standing
/// alone as a word, starting with a letter, with at least one digit and at least two letters.
pub fn code_from_details(details: &str) -> String {
    let text = details.to_ascii_uppercase();
    let bytes = text.as_bytes();
    let is_word = |b: u8| b.is_ascii_alphanumeric() || b == b'_';
    for start in 0..bytes.len().saturating_sub(9) {
        if !bytes[start].is_ascii_uppercase() || (start > 0 && is_word(bytes[start - 1])) {
            continue;
        }
        let candidate = &bytes[start..start + 10];
        if bytes.get(start + 10).is_some_and(|&b| is_word(b)) {
            continue;
        }
        if !candidate.iter().all(|b| b.is_ascii_uppercase() || b.is_ascii_digit()) {
            continue;
        }
        let digits = candidate.iter().filter(|b| b.is_ascii_digit()).count();
        if digits >= 1 && 10 - digits >= 2 {
            return String::from_utf8_lossy(candidate).into_owned();
        }
    }
    String::new()
}

/// "Pay Bill Online from 2547…  - JANE DOE Acc. CUS-0042" → "CUS-0042"; "" if none.
pub fn account_from_details(details: &str) -> String {
    ACCOUNT
        .captures(details.as_bytes())
        .and_then(|found| found.get(1))
        .map(|account| String::from_utf8_lossy(account.as_bytes()).into_owned())
        .unwrap_or_default()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn finds_the_code_in_a_bank_description() {
        assert_eq!(code_from_details("MPS 254712345678 UGB82AX6B1 JANE DOE"), "UGB82AX6B1");
        assert_eq!(code_from_details("mps 2547****111 uhkqb38yon family 8104670"), "UHKQB38YON");
        assert_eq!(code_from_details("Reversal for QK12345678X"), ""); // eleven characters: not a code
        assert_eq!(code_from_details("Reversal for QK1234567X"), "QK1234567X");
    }

    #[test]
    fn a_code_needs_a_digit_two_letters_and_word_edges() {
        assert_eq!(code_from_details("ABCDEFGHIJ"), ""); // no digit
        assert_eq!(code_from_details("A123456789"), ""); // one letter
        assert_eq!(code_from_details("_QK1234567X"), ""); // underscore is part of the word
        assert_eq!(code_from_details("2547 1234567890 QK1234567X"), "QK1234567X");
    }

    #[test]
    fn finds_the_account_after_acc() {
        assert_eq!(
            account_from_details("Pay Bill Online from 2547 - JANE DOE Acc. CUS-0042"),
            "CUS-0042"
        );
        assert_eq!(account_from_details("ACCOUNT NO: 1234"), "1234");
        assert_eq!(account_from_details("acc#CON-7"), "CON-7");
        assert_eq!(account_from_details("no account here"), "here");
        assert_eq!(account_from_details("nothing"), "");
    }
}
