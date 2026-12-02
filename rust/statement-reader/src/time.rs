//! Payment times, read the way `StatementReader::time()` reads them.
//!
//! First a fixed list of day-first formats, each accepted only when the value is written exactly that
//! way (PHP checks `format()` gives the value back, so "31/02/2026" or "5/11/2026" against `d/m/Y` fail).
//! Then, only for values without a slash, a free-form fallback. PHP's fallback is Carbon's parser, which
//! accepts far more than this one does: a value it reads and this does not shows up in compare mode.

use chrono::{DateTime, FixedOffset, NaiveDate, NaiveDateTime, NaiveTime, TimeZone};
use chrono_tz::Tz;

const FORMATS: &[&str] = &[
    "d/m/Y H:i:s",
    "d-m-Y H:i:s",
    "Y-m-d H:i:s",
    "d/m/Y H:i",
    "d-m-Y H:i",
    "Y-m-d H:i",
    "YmdHis",
    "d.m.Y H:i:s",
    "d/m/Y",
    "Y-m-d",
    "j/n/Y G:i:s",
    "j/n/Y G:i",
    "j-n-Y G:i:s",
    "j-n-Y G:i",
    "j/n/Y",
    "j-n-Y",
];

pub fn parse(value: &str, zone: Tz) -> Option<DateTime<FixedOffset>> {
    if value.is_empty() {
        return None;
    }
    for format in FORMATS {
        if let Some(naive) = exact(value, format) {
            return localize(naive, zone);
        }
    }
    // Never guess a numeric date with slashes: it would be read month-first.
    if value.contains('/') {
        return None;
    }
    free_form(value, zone)
}

/// The value read against a PHP date format, only if writing it back with that format gives the same text.
fn exact(value: &str, format: &str) -> Option<NaiveDateTime> {
    let (mut year, mut month, mut day, mut hour, mut minute, mut second) = (1970, 1, 1, 0, 0, 0);
    let mut rest = value.as_bytes();
    for token in format.bytes() {
        let (number, width) = match token {
            b'Y' => (fixed_digits(rest, 4)?, 4),
            b'd' | b'm' | b'H' | b'i' | b's' => (fixed_digits(rest, 2)?, 2),
            b'j' | b'n' | b'G' => unpadded_digits(rest)?,
            literal => {
                if rest.first() != Some(&literal) {
                    return None;
                }
                rest = &rest[1..];
                continue;
            }
        };
        rest = &rest[width..];
        match token {
            b'Y' => year = number as i32,
            b'd' | b'j' => day = number,
            b'm' | b'n' => month = number,
            b'H' | b'G' => hour = number,
            b'i' => minute = number,
            _ => second = number,
        }
    }
    if !rest.is_empty() {
        return None;
    }
    // Out-of-range parts roll over in PHP (31 February → 3 March) and then fail the write-back check.
    Some(NaiveDate::from_ymd_opt(year, month, day)?.and_time(NaiveTime::from_hms_opt(hour, minute, second)?))
}

fn fixed_digits(text: &[u8], width: usize) -> Option<u32> {
    let digits = text.get(..width)?;
    digits
        .iter()
        .all(u8::is_ascii_digit)
        .then(|| digits.iter().fold(0, |n, d| n * 10 + u32::from(d - b'0')))
}

/// One or two digits written without a leading zero ("5", "11", "0"), as `j`, `n` and `G` write them.
fn unpadded_digits(text: &[u8]) -> Option<(u32, usize)> {
    let width = text.iter().take(2).take_while(|b| b.is_ascii_digit()).count();
    if width == 0 || (width == 2 && text[0] == b'0') {
        return None;
    }
    Some((fixed_digits(text, width)?, width))
}

fn free_form(value: &str, zone: Tz) -> Option<DateTime<FixedOffset>> {
    if let Ok(parsed) = DateTime::parse_from_rfc3339(value) {
        return Some(parsed);
    }
    for format in ["%Y-%m-%dT%H:%M:%S%.f%:z", "%Y-%m-%d %H:%M:%S%.f%:z", "%Y-%m-%dT%H:%M:%S%.f%z"] {
        if let Ok(parsed) = DateTime::parse_from_str(value, format) {
            return Some(parsed);
        }
    }
    for format in [
        "%Y-%m-%dT%H:%M:%S%.f",
        "%Y-%m-%dT%H:%M",
        "%Y-%m-%d %H:%M:%S%.f",
        "%d %b %Y %H:%M:%S",
        "%d %b %Y %H:%M",
        "%d-%b-%Y %H:%M:%S",
        "%d-%b-%Y %H:%M",
        "%b %d, %Y %H:%M:%S",
        "%b %d %Y %H:%M:%S",
    ] {
        if let Ok(naive) = NaiveDateTime::parse_from_str(value, format) {
            return localize(naive, zone);
        }
    }
    for format in ["%d %b %Y", "%d-%b-%Y", "%b %d, %Y", "%b %d %Y", "%d %B %Y"] {
        if let Ok(date) = NaiveDate::parse_from_str(value, format) {
            return localize(date.and_time(NaiveTime::MIN), zone);
        }
    }
    None
}

fn localize(naive: NaiveDateTime, zone: Tz) -> Option<DateTime<FixedOffset>> {
    zone.from_local_datetime(&naive).earliest().map(|at| at.fixed_offset())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn read(value: &str) -> Option<String> {
        parse(value, chrono_tz::Africa::Nairobi).map(|at| at.to_rfc3339())
    }

    #[test]
    fn reads_day_first_and_excel_resaved_dates() {
        assert_eq!(read("01-11-2026 08:15:00").as_deref(), Some("2026-11-01T08:15:00+03:00"));
        // Excel drops leading zeros: this is 5 November, not 11 May.
        assert_eq!(read("5/11/2026 8:05").as_deref(), Some("2026-11-05T08:05:00+03:00"));
        assert_eq!(read("13/11/2026 8:05:00").as_deref(), Some("2026-11-13T08:05:00+03:00"));
        assert_eq!(read("20261105080500").as_deref(), Some("2026-11-05T08:05:00+03:00"));
        assert_eq!(read("05/11/2026").as_deref(), Some("2026-11-05T00:00:00+03:00"));
    }

    #[test]
    fn refuses_impossible_or_ambiguous_dates() {
        assert_eq!(read("31/02/2026"), None);
        assert_eq!(read("11/13/2026 08:00"), None); // month-first: never guessed
        assert_eq!(read(""), None);
        assert_eq!(read("not a date"), None);
    }

    #[test]
    fn falls_back_to_common_written_forms() {
        assert_eq!(read("05 Nov 2026 08:05:00").as_deref(), Some("2026-11-05T08:05:00+03:00"));
        assert_eq!(read("2026-11-05T08:05:00+03:00").as_deref(), Some("2026-11-05T08:05:00+03:00"));
    }
}
