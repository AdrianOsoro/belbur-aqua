//! Splits a statement into records the way PHP's `fgetcsv($handle, 0, $delimiter, '"', '')` does.
//!
//! Only what matters to the reader is reproduced: every cell is trimmed afterwards, so PHP's handling of
//! whitespace around quotes makes no difference. Things that do matter and are kept:
//! - a blank line is still a record (one empty cell), so row numbers count it;
//! - a quoted cell may span lines, and is then one record;
//! - `""` inside quotes is one quote, and there is no escape character;
//! - text after a closing quote is kept (`"a"b` → `ab`);
//! - a lone `\n` or `\r\n` ends a line (a lone `\r` does not, as in PHP 8.1+).

/// The delimiter that appears most often on the first line; ties go to `,`, then `;`, then tab.
pub fn detect_delimiter(text: &str) -> char {
    let first = text.split_inclusive('\n').next().unwrap_or("");
    let mut best = ',';
    let mut best_count = 0;
    for candidate in [',', ';', '\t'] {
        let count = first.matches(candidate).count();
        if count > best_count {
            best = candidate;
            best_count = count;
        }
    }
    best
}

pub struct Records<'a> {
    rest: &'a str,
    delimiter: char,
}

pub fn records(text: &str, delimiter: char) -> Records<'_> {
    Records { rest: text, delimiter }
}

impl Iterator for Records<'_> {
    type Item = Vec<String>;

    fn next(&mut self) -> Option<Vec<String>> {
        if self.rest.is_empty() {
            return None;
        }
        let mut cells = Vec::new();
        let mut cell = String::new();
        let mut in_quotes = false;
        let mut at_cell_start = true;
        let mut chars = self.rest.char_indices().peekable();
        let mut consumed = self.rest.len();

        while let Some((index, c)) = chars.next() {
            if in_quotes {
                if c == '"' {
                    if matches!(chars.peek(), Some((_, '"'))) {
                        chars.next();
                        cell.push('"');
                    } else {
                        in_quotes = false;
                    }
                } else {
                    cell.push(c);
                }
                continue;
            }
            if c == '\n' {
                consumed = index + 1;
                break;
            }
            if c == '\r' && matches!(chars.peek(), Some((_, '\n'))) {
                chars.next();
                consumed = index + 2;
                break;
            }
            if c == self.delimiter {
                cells.push(std::mem::take(&mut cell));
                at_cell_start = true;
                continue;
            }
            if c == '"' && at_cell_start && cell.trim().is_empty() {
                cell.clear();
                in_quotes = true;
                at_cell_start = false;
                continue;
            }
            at_cell_start = false;
            cell.push(c);
        }
        cells.push(cell);
        self.rest = &self.rest[consumed..];
        Some(cells)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn all(text: &str) -> Vec<Vec<String>> {
        records(text, ',').collect()
    }

    #[test]
    fn splits_quoted_and_plain_cells() {
        assert_eq!(all("a,\"1,000.00\",c\n"), vec![vec!["a", "1,000.00", "c"]]);
        assert_eq!(all("\"say \"\"hi\"\"\",x"), vec![vec!["say \"hi\"", "x"]]);
        assert_eq!(all("\"a\"b,c"), vec![vec!["ab", "c"]]);
    }

    #[test]
    fn blank_lines_are_records_and_crlf_ends_a_line() {
        assert_eq!(all("a\r\n\r\nb\n"), vec![vec!["a"], vec![""], vec!["b"]]);
    }

    #[test]
    fn a_quoted_cell_may_span_lines() {
        assert_eq!(all("\"two\nlines\",x\ny\n"), vec![vec!["two\nlines", "x"], vec!["y"]]);
    }

    #[test]
    fn delimiter_is_the_most_common_on_the_first_line() {
        assert_eq!(detect_delimiter("a;b;c\nx,y,z,w"), ';');
        assert_eq!(detect_delimiter("a\tb\n"), '\t');
        assert_eq!(detect_delimiter("a;b,c\n"), ',');
        assert_eq!(detect_delimiter("abc\n"), ',');
    }
}
