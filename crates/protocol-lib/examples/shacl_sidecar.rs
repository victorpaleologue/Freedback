//! Ingest oracle: JSON-LD normalization + SHACL validation over stdin/stdout.
//!
//! Records the reference verdicts that other implementations must reproduce
//! (`spec/conformance-vectors/ingest/`, see its README). It covers the two ingest
//! steps where they could drift apart:
//!
//! 1. **Normalization** — equivalent JSON-LD serializations must collapse to one
//!    model *before* the dedup id and signature are computed (ADR 0007).
//! 2. **Validation** — it lives entirely in `ontology/shapes.ttl` (INVARIANT 3).
//!
//! Reads one annotation, or an array of them (all in one run), and
//! writes one verdict, or an array of verdicts in the same order:
//!
//! * `{"annotation": {…normalized…}, "conforms": bool, "violations": […]}`
//! * `{"annotation": {…}, "error": "…"}` when it reads as an annotation but
//!   cannot be processed (no body, a target that is not an IRI…);
//! * `{"error": "…"}` when it cannot be read as an annotation at all.
//!
//! Signatures are NOT checked here; that stays with the caller. Exit code 0
//! means a verdict was written; anything else is an operational failure.
//!
//! Build with `--features jsonld` to also accept third-party `@context`s, as the
//! feedback server does (ADR 0011).

use std::io::{self, Read, Write};

use freedback_protocol::{Annotation, Validator};
use serde_json::{json, Value};

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let mut input = String::new();
    io::stdin().read_to_string(&mut input)?;
    let input: Value = serde_json::from_str(&input)?;

    let validator = Validator::default();
    let output = match &input {
        Value::Array(items) => items.iter().map(|v| check(&validator, v)).collect(),
        single => check(&validator, single),
    };
    writeln!(io::stdout(), "{output}")?;
    Ok(())
}

fn check(validator: &Validator, doc: &Value) -> Value {
    let ann = match parse(doc) {
        Ok(ann) => ann,
        Err(e) => return json!({ "error": format!("invalid annotation: {e}") }),
    };
    if let Err(e) = ann.structural_check() {
        return json!({ "annotation": ann, "error": format!("protocol: {e}") });
    }
    match validator.validate(&ann) {
        Ok(outcome) => json!({
            "annotation": ann,
            "conforms": outcome.conforms,
            "violations": outcome.violations,
        }),
        Err(e) => json!({ "annotation": ann, "error": format!("protocol: {e}") }),
    }
}

/// The feedback server's `parse_one`: alias normalizer first, full JSON-LD
/// compaction as the fallback.
#[cfg(feature = "jsonld")]
fn parse(doc: &Value) -> Result<Annotation, String> {
    freedback_protocol::from_jsonld(doc).or_else(|fast_err| {
        freedback_protocol::jsonld_full::normalize_full(doc)
            .map_err(|full_err| format!("{fast_err} (full compaction also failed: {full_err})"))
    })
}

#[cfg(not(feature = "jsonld"))]
fn parse(doc: &Value) -> Result<Annotation, String> {
    freedback_protocol::from_jsonld(doc).map_err(|e| e.to_string())
}
