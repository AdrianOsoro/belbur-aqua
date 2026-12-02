//! Money as statements write it, read the way `App\Support\Decimal::fromMoneyInput()` reads it.

use regex::Regex;
use std::sync::LazyLock;

static CURRENCY: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?i)\A(?:KES|KSHS?|SH)\.?").unwrap());
static GROUPED: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\A[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?\z").unwrap());
static PLAIN: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\A[0-9]+(?:\.[0-9]{1,2})?\z").unwrap());

/// "Ksh. 1,000" → "1000.00"; `None` when it is not an unsigned amount with at most two decimals.
pub fn from_money_input(input: &str) -> Option<String> {
    let text: String = input.chars().filter(|c| !c.is_whitespace() && *c != '\u{00A0}').collect();
    let text = CURRENCY.replace(&text, "").into_owned();
    let text = if GROUPED.is_match(&text) { text.replace(',', "") } else { text };
    if !PLAIN.is_match(&text) {
        return None;
    }
    let (integer, fraction) = text.split_once('.').unwrap_or((&text, ""));
    let integer = integer.trim_start_matches('0');
    Some(format!("{}.{:0<2}", if integer.is_empty() { "0" } else { integer }, fraction))
}

/// True for an amount from [`from_money_input`] that is more than zero.
pub fn is_positive(amount: &str) -> bool {
    amount.bytes().any(|b| (b'1'..=b'9').contains(&b))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_the_forms_statements_use() {
        assert_eq!(from_money_input("600.00").as_deref(), Some("600.00"));
        assert_eq!(from_money_input("1,000.00").as_deref(), Some("1000.00"));
        // Once read as 0.10: the period after Ksh was kept as a decimal point.
        assert_eq!(from_money_input("Ksh. 1,000").as_deref(), Some("1000.00"));
        assert_eq!(from_money_input("KES. 500").as_deref(), Some("500.00"));
        assert_eq!(from_money_input("KSHS 75.5").as_deref(), Some("75.50"));
        assert_eq!(from_money_input("1\u{00A0}200").as_deref(), Some("1200.00"));
        assert_eq!(from_money_input("007").as_deref(), Some("7.00"));
        assert_eq!(from_money_input("0").as_deref(), Some("0.00"));
    }

    #[test]
    fn refuses_what_is_not_an_amount() {
        for input in ["", "-500", "12.345", "1,00", "abc", "1.000,50", "12,34,567"] {
            assert_eq!(from_money_input(input), None, "{input:?}");
        }
    }

    #[test]
    fn positive_means_more_than_zero() {
        assert!(is_positive("0.01"));
        assert!(!is_positive("0.00"));
    }
}
