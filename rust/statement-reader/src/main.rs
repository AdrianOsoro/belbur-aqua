//! `statement-reader --max-rows N --timezone Africa/Nairobi <path>`
//!
//! Prints the statement as JSON on stdout and exits 0. A file the person must fix prints
//! `{"error": "<message for them>"}` and exits 2. Anything else (bad arguments, an unreadable path)
//! goes to stderr with exit 1: that is a problem with the server, not with the upload.

use std::process::ExitCode;

fn main() -> ExitCode {
    let mut args = std::env::args().skip(1);
    let (mut max_rows, mut zone, mut path) = (None, None, None);
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--max-rows" => max_rows = args.next().and_then(|n| n.parse::<usize>().ok()),
            "--timezone" => zone = args.next().and_then(|name| name.parse::<chrono_tz::Tz>().ok()),
            _ if path.is_none() && !arg.starts_with("--") => path = Some(arg),
            _ => return usage(&format!("unexpected argument {arg:?}")),
        }
    }
    let (Some(max_rows), Some(zone), Some(path)) = (max_rows, zone, path) else {
        return usage("--max-rows (a number), --timezone (an IANA name) and a path are required");
    };

    let Ok(bytes) = std::fs::read(&path) else {
        return rejected("The file could not be opened. Upload it again.");
    };
    match statement_reader::read(&bytes, max_rows, zone) {
        Ok(statement) => {
            println!("{statement}");
            ExitCode::SUCCESS
        }
        Err(statement_reader::Rejected(message)) => rejected(&message),
    }
}

fn rejected(message: &str) -> ExitCode {
    println!("{}", serde_json::json!({ "error": message }));
    ExitCode::from(2)
}

fn usage(problem: &str) -> ExitCode {
    eprintln!("statement-reader: {problem}\nusage: statement-reader --max-rows N --timezone Africa/Nairobi <path>");
    ExitCode::FAILURE
}
