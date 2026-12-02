//! A Rust port of `App\Mpesa\StatementReader`: reads a Paybill statement (the M-Pesa portal's CSV export
//! or a KCB account statement) into the payments it shows, without touching the database.
//!
//! The PHP class is the reference. Each rule here carries the same comment as there, so a change to one
//! can be found in the other; `tests/Unit/StatementReaderParityTest.php` runs both on the same files.

mod codes;
mod csv;
mod money;
mod time;

use chrono_tz::Tz;
use serde_json::{Map, Value, json};

/// Recognised column names, compared without case, spaces or punctuation.
pub const COLUMNS: &[(&str, &[&str])] = &[
    (
        "receipt",
        &[
            "receiptno",
            "receipt",
            "receiptnumber",
            "transactionid",
            "transid",
            "mpesareceiptnumber",
            "transactioncode",
            "mpesacode",
            "mpesaref",
            "mpesareference",
        ],
    ),
    (
        "time",
        &[
            "completiontime",
            "transactiontime",
            "transtime",
            "completiondate",
            "transactiondate",
            "postingdate",
            "valuedate",
            "datetime",
            "date",
            "initiationtime",
            "time",
        ],
    ),
    (
        "amount",
        &[
            "paidin",
            "moneyin",
            "amount",
            "credit",
            "credits",
            "creditamount",
            "deposit",
            "deposits",
            "transamount",
            "amountpaid",
            "amountkes",
        ],
    ),
    (
        "account",
        &[
            "acno",
            "accountno",
            "accountnumber",
            "account",
            "billrefnumber",
            "accountreference",
            "reference",
            "acnumber",
        ],
    ),
    (
        "payer",
        &[
            "otherpartyinfo",
            "otherparty",
            "payer",
            "customername",
            "name",
            "sender",
            "msisdn",
            "phonenumber",
        ],
    ),
    ("status", &["transactionstatus", "status"]),
    (
        "details",
        &[
            "details",
            "transactiondetails",
            "description",
            "narrative",
            "narration",
            "particulars",
            "remarks",
            "reasontype",
            "transactiontype",
        ],
    ),
    (
        "linked",
        &[
            "linkedtransactionid",
            "linkedtransaction",
            "originaltransactionid",
            "originalreceipt",
        ],
    ),
    (
        "withdrawn",
        &[
            "withdrawn",
            "withdrawal",
            "withdrawals",
            "amountwithdrawn",
            "withdrawnamount",
            "paidout",
            "moneyout",
            "debit",
            "debits",
            "debitamount",
        ],
    ),
];

const SKIP_REASONS: [&str; 4] = ["not money received", "not completed", "no valid receipt number", "no readable date"];

/// A problem with the file the person uploaded, worded for them (PHP throws a `ValidationException`).
#[derive(Debug, PartialEq)]
pub struct Rejected(pub String);

/// The statement's payments, in the shape `StatementReader::read()` returns, with `paid_at` as RFC 3339.
pub fn read(bytes: &[u8], max_rows: usize, zone: Tz) -> Result<Value, Rejected> {
    let text = String::from_utf8_lossy(bytes);
    let delimiter = csv::detect_delimiter(&text);

    let mut header: Option<Vec<(&'static str, usize)>> = None;
    let mut labels: Vec<String> = Vec::new();
    let mut rows = Vec::new();
    let mut reversals = Vec::new();
    let mut skipped = [0usize; 4];

    for (line, cells) in (1..).zip(csv::records(&text, delimiter)) {
        let cells: Vec<String> = cells
            .iter()
            .map(|cell| php_trim(cell.strip_prefix('\u{FEFF}').unwrap_or(cell)).to_owned())
            .collect();
        let Some(fields) = &header else {
            if let Some(found) = find_header(&cells) {
                header = Some(found);
                labels = cells;
            } else if line > 30 {
                break;
            }
            continue;
        };
        if cells.iter().all(String::is_empty) {
            continue;
        }
        if rows.len() >= max_rows {
            return Err(Rejected(format!(
                "The statement has more than {max_rows} rows. Export a shorter period."
            )));
        }
        let value = |field: &str| -> &str {
            fields
                .iter()
                .find(|(name, _)| *name == field)
                .and_then(|(_, index)| cells.get(*index))
                .map_or("", String::as_str)
        };

        let status = value("status").to_ascii_lowercase();
        if !status.is_empty() && status != "completed" {
            skipped[1] += 1;
            continue;
        }
        // "Ksh. 1,000" once became 0.10 (the period after Ksh was kept as a decimal point).
        let amount = money::from_money_input(value("amount")).filter(|amount| money::is_positive(amount));
        let Some(amount) = amount else {
            // Money out that reverses an earlier receipt ("Reversal for QK…", "MPESA REVERSAL QK…"): the
            // receipt it names must not be recorded (it used to be, as if the money had stayed).
            let linked = without_whitespace(value("linked")).to_ascii_uppercase();
            let details = value("details");
            // Only a line that says it is a reversal: a charge or settlement row also carries a linked ID, and
            // one set a real receipt aside for good.
            if mentions_reversal(details) {
                let reversed = if codes::is_receipt(&linked) {
                    linked
                } else {
                    let own_receipt = value("receipt").to_ascii_uppercase();
                    let details = details.to_ascii_uppercase();
                    codes::code_from_details(&if own_receipt.is_empty() {
                        details
                    } else {
                        details.replace(&own_receipt, "")
                    })
                };
                if !reversed.is_empty() {
                    let out = if value("withdrawn").is_empty() {
                        value("amount")
                    } else {
                        value("withdrawn")
                    };
                    let out = money::from_money_input(php_trim(out).trim_start_matches('-')).filter(|out| money::is_positive(out));
                    reversals.push(json!({"row": line, "receipt": reversed, "amount": out}));
                    continue;
                }
            }
            skipped[0] += 1;
            continue;
        };
        // Money in that says it is a reversal (a charge refunded): not a customer's payment.
        if mentions_reversal(value("details")) {
            skipped[0] += 1;
            continue;
        }
        let mut receipt = without_whitespace(value("receipt")).to_ascii_uppercase();
        if !codes::is_receipt(&receipt) {
            receipt = codes::code_from_details(value("details"));
        }
        if !codes::is_receipt(&receipt) {
            skipped[2] += 1;
            continue;
        }
        let Some(paid_at) = time::parse(value("time"), zone) else {
            skipped[3] += 1;
            continue;
        };
        let account = if value("account").is_empty() {
            codes::account_from_details(value("details"))
        } else {
            value("account").to_owned()
        };
        let mut raw = Map::new();
        for (index, cell) in cells.iter().enumerate() {
            let key = labels.get(index).cloned().unwrap_or_else(|| format!("column {}", index + 1));
            raw.insert(key, Value::String(first_chars(cell, 300)));
        }
        // Bank statements have no payer column: the description names the payer.
        let payer = if value("payer").is_empty() {
            value("details")
        } else {
            value("payer")
        };
        rows.push(json!({
            "row": line,
            "receipt": receipt,
            "paid_at": paid_at.to_rfc3339(),
            "amount": amount,
            "account": (!account.is_empty()).then(|| first_chars(&account, 100)),
            "payer": (!payer.is_empty()).then(|| first_chars(payer, 150)),
            "raw": raw,
        }));
    }

    let Some(fields) = header else {
        return Err(Rejected(
            "No table with a receipt number and an amount column was found. Export the Paybill statement as CSV from the M-Pesa portal."
                .into(),
        ));
    };
    let columns: Map<String, Value> = fields
        .iter()
        .map(|(field, index)| ((*field).to_owned(), Value::String(labels[*index].clone())))
        .collect();
    let skipped: Map<String, Value> = SKIP_REASONS
        .iter()
        .zip(skipped)
        .filter(|(_, count)| *count > 0)
        .map(|(reason, count)| ((*reason).to_owned(), json!(count)))
        .collect();

    Ok(json!({"columns": columns, "rows": rows, "skipped": skipped, "reversals": reversals}))
}

/// Each field and the index of the first column recognised as it, in column order; `None` unless the row
/// has a receipt (or description), an amount and a time.
fn find_header(cells: &[String]) -> Option<Vec<(&'static str, usize)>> {
    let mut found: Vec<(&'static str, usize)> = Vec::new();
    for (index, cell) in cells.iter().enumerate() {
        let key: String = cell
            .to_ascii_lowercase()
            .chars()
            .filter(|c| c.is_ascii_lowercase() || c.is_ascii_digit())
            .collect();
        for (field, names) in COLUMNS {
            if !found.iter().any(|(seen, _)| seen == field) && names.contains(&key.as_str()) {
                found.push((field, index));
                break;
            }
        }
    }
    let has = |field: &str| found.iter().any(|(seen, _)| *seen == field);
    ((has("receipt") || has("details")) && has("amount") && has("time")).then_some(found)
}

/// PHP's `trim()`: spaces, tabs, line breaks, NUL and vertical tab only.
fn php_trim(text: &str) -> &str {
    text.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0B'])
}

/// PHP's `\s` without the `u` flag: ASCII whitespace including vertical tab.
fn without_whitespace(text: &str) -> String {
    text.chars()
        .filter(|c| !matches!(c, ' ' | '\t' | '\n' | '\x0B' | '\x0C' | '\r'))
        .collect()
}

fn mentions_reversal(details: &str) -> bool {
    details.to_ascii_lowercase().contains("revers")
}

/// PHP's `mb_substr($text, 0, $length)`.
fn first_chars(text: &str, length: usize) -> String {
    text.chars().take(length).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn nairobi(csv: &str) -> Result<Value, Rejected> {
        read(csv.as_bytes(), 10_000, chrono_tz::Africa::Nairobi)
    }

    #[test]
    fn reads_a_portal_statement() {
        let statement = nairobi(concat!(
            "Organization Name,Belbur Aqua Limited\n",
            "\n",
            "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n",
            "QK00000001,01-11-2026 08:15:00,Pay Bill Online,Completed,600.00,,2547****678 - ALICE W,cus 0001\n",
            "QK00000004,04-11-2026 11:00:00,Business Pay Bill Charge,Completed,,30.00,,\n",
            "QK00000005,05-11-2026 12:00:00,Pay Bill Online,Failed,400.00,,2547****333 - FAILED,CUS-0001\n",
        ))
        .unwrap();

        assert_eq!(statement["columns"]["receipt"], "Receipt No.");
        assert_eq!(statement["rows"].as_array().unwrap().len(), 1);
        let row = &statement["rows"][0];
        assert_eq!(row["row"], 4);
        assert_eq!(row["amount"], "600.00");
        assert_eq!(row["paid_at"], "2026-11-01T08:15:00+03:00");
        assert_eq!(row["account"], "cus 0001");
        assert_eq!(row["raw"]["Other Party Info"], "2547****678 - ALICE W");
        assert_eq!(statement["skipped"], json!({"not money received": 1, "not completed": 1}));
    }

    #[test]
    fn a_reversal_sets_its_receipt_aside() {
        let statement = nairobi(concat!(
            "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Linked Transaction ID\n",
            "QK00000020,07-11-2026 10:00:00,Reversal for QK00000007,Completed,,-700.00,\n",
        ))
        .unwrap();
        assert_eq!(
            statement["reversals"],
            json!([{"row": 2, "receipt": "QK00000007", "amount": "700.00"}])
        );
        assert!(statement["rows"].as_array().unwrap().is_empty());
    }

    #[test]
    fn a_bank_statement_takes_the_code_and_payer_from_the_description() {
        let statement = nairobi(
            "Transaction Date,Transaction Details,Money In\n05/11/2026 10:00:00,MPS 2547****111 UHKQB38YON FAMILY 8104670,1200.00\n",
        )
        .unwrap();
        let row = &statement["rows"][0];
        assert_eq!(row["receipt"], "UHKQB38YON");
        assert_eq!(row["payer"], "MPS 2547****111 UHKQB38YON FAMILY 8104670");
        assert_eq!(row["account"], Value::Null);
    }

    #[test]
    fn rejects_files_without_a_payments_table_or_with_too_many_rows() {
        assert!(nairobi("Name,Value\nA,1\n").unwrap_err().0.starts_with("No table"));
        let csv = "Receipt No.,Completion Time,Paid In\nQK00000001,01-11-2026 08:15:00,1\nQK00000002,01-11-2026 08:15:00,1\n";
        assert_eq!(
            read(csv.as_bytes(), 1, chrono_tz::Africa::Nairobi).unwrap_err(),
            Rejected("The statement has more than 1 rows. Export a shorter period.".into())
        );
    }

    #[test]
    fn semicolons_and_a_byte_order_mark_are_handled() {
        let statement = nairobi("\u{FEFF}Receipt No.;Completion Time;Paid In\nQK00000001;01-11-2026 08:15:00;\"1 000,00\"\n").unwrap();
        assert_eq!(statement["columns"]["receipt"], "Receipt No.");
        assert_eq!(statement["skipped"], json!({"not money received": 1}));
    }
}
