//! Minimal SHACL validation sidecar.
//!
//! Reads one annotation JSON object from stdin, validates it against the
//! pinned `ontology/shapes.ttl` via the same [`freedback_protocol::Validator`]
//! the Rust servers use, and writes a verdict to stdout:
//! `{"conforms":bool,"violations":[...]}`.
//!
//! Exists so a non-Rust implementation (see `CLAUDE.md` §"Alternate
//! implementations") can delegate validation to the real engine instead of
//! re-implementing SHACL shape semantics by hand — invariant 3 requires
//! validation to live entirely in `shapes.ttl`, and this is how a PHP (or any
//! other) server honors that without a native SHACL engine of its own.
//!
//! Build once for production use (startup latency matters if this is shelled
//! out to per-request): `cargo build --release --example shacl_sidecar`, then
//! invoke the resulting binary directly rather than via `cargo run`.

use std::io::{self, Read, Write};

fn main() {
    let mut input = String::new();
    if let Err(e) = io::stdin().read_to_string(&mut input) {
        print_result(false, vec![format!("read stdin: {e}")]);
        std::process::exit(2);
    }

    let value: serde_json::Value = match serde_json::from_str(&input) {
        Ok(v) => v,
        Err(e) => {
            print_result(false, vec![format!("invalid JSON: {e}")]);
            return;
        }
    };

    let ann = match freedback_protocol::from_jsonld(&value) {
        Ok(a) => a,
        Err(e) => {
            print_result(false, vec![format!("invalid annotation: {e}")]);
            return;
        }
    };

    match freedback_protocol::validate_annotation(&ann) {
        Ok(outcome) => print_result(outcome.conforms, outcome.violations),
        Err(e) => print_result(false, vec![format!("validation error: {e}")]),
    }
}

fn print_result(conforms: bool, violations: Vec<String>) {
    let out = serde_json::json!({ "conforms": conforms, "violations": violations });
    let mut stdout = io::stdout();
    let _ = writeln!(stdout, "{out}");
}
