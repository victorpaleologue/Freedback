//! Generates the language-neutral conformance-vector corpus under
//! `spec/conformance-vectors/` from the Rust reference implementation.
//!
//! CLAUDE.md's "Alternate implementations" section requires golden fixture
//! vectors that Rust, the widget JS, and any certified alternate (PHP)
//! implementation all reproduce byte-for-byte. Rather than hand-derive JCS
//! canonical bytes or dedup ids by paraphrasing RFC 8785, this tool runs the
//! actual reference canonicalizer/signer/validator and freezes the output.
//!
//! Run with `cargo run -p freedback-protocol --example gen_conformance_vectors`
//! from the repo root; it overwrites every file under `spec/conformance-vectors/`.
//! The signing identity is a fixed, checked-in PKCS#8 keypair (not
//! `Identity::generate()`) so repeated runs are byte-identical.

use std::fs;
use std::path::Path;

use freedback_protocol::model::{Annotation, Body, Creator, Facts, Motivation, Target};
use freedback_protocol::{
    canonical_bytes, dedup_id, validate_annotation, verify_annotation, DeleteRequest, Identity,
};

/// Fixed PKCS#8 P-256 private key, generated once via `Identity::generate()`
/// and frozen here. Do not regenerate — every pinned vector depends on it.
const FIXED_KEY_PEM: &str = "-----BEGIN PRIVATE KEY-----\n\
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgteFKBoEaBB6StTxD\n\
iw9/wc2ZKSc9Iub7f3Nxprxp9mGhRANCAASrHLYpLoNGBNJrc1r3HnmXb+SpyUwv\n\
I/f1o4/Wn+Rpfnq/KlHXy8+iR/KDEgnTnTTRhRLA7zb3u3ohtKpd3320\n\
-----END PRIVATE KEY-----\n";

/// Fixed timestamp used across every vector (matches the existing pinned
/// reply/issue fixtures in `canonical.rs`, so all golden vectors agree).
const FIXED_CREATED: &str = "2026-06-21T10:00:00Z";

fn main() {
    let identity = Identity::from_pkcs8_pem(FIXED_KEY_PEM).expect("fixed key must parse");
    let creator = Creator::new(identity.issuer_id().expect("issuer id"));

    let out_dir = repo_root().join("spec/conformance-vectors");
    fs::create_dir_all(&out_dir).expect("mkdir spec/conformance-vectors");

    let mut cases: Vec<(&str, Annotation)> = vec![
        (
            // JSON encoders like to escape these two; RFC 8785 keeps them as is.
            "comment_line_separators",
            Annotation::new(
                Motivation::Commenting,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::Comment {
                    value: "line\u{2028}paragraph\u{2029}end".to_string(),
                }],
            ),
        ),
        (
            "comment",
            Annotation::new(
                Motivation::Commenting,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::Comment {
                    value: "great widget".to_string(),
                }],
            ),
        ),
        (
            "tag",
            Annotation::new(
                Motivation::Tagging,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::Tag {
                    value: "accessible".to_string(),
                }],
            ),
        ),
        (
            "issue",
            Annotation::new(
                Motivation::Editing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::issue("broken link in the footer")],
            ),
        ),
        (
            "reply",
            Annotation::new(
                Motivation::Replying,
                Target::annotation("abc123"),
                vec![Body::reply("good point")],
            ),
        ),
        (
            "star_rating",
            Annotation::new(
                Motivation::Assessing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::star(4.0)],
            ),
        ),
        (
            "scalar_rating_custom_scale",
            Annotation::new(
                Motivation::Assessing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::ScalarRating {
                    value: 7.0,
                    worst: 0.0,
                    best: 10.0,
                }],
            ),
        ),
        (
            "thumb_rating_up",
            Annotation::new(
                Motivation::Assessing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::thumb(true)],
            ),
        ),
        (
            "issue_with_facts",
            Annotation::new(
                Motivation::Editing,
                Target::Iri("https://example.com/apps/com.example.app".to_string()),
                vec![
                    Body::issue("The map stays empty.\nSame after a restart."),
                    Body::Facts(
                        environment("urn:uuid:3f0c8a52-6d1e-4b7a-9c35-2e8f41d7b601")
                            .covering("2026-06-21T09:59:30Z")
                            .with("com.example.report.trigger", "manual"),
                    ),
                ],
            ),
        ),
        (
            "crash_facts",
            Annotation::new(
                Motivation::Editing,
                Target::Iri("https://example.com/apps/com.example.app".to_string()),
                vec![Body::Facts(
                    environment("urn:uuid:9b2d6e10-4c7f-4d08-8a21-70f5c3e9ab12")
                        .covering("2026-06-20T18:12:07Z")
                        .with("com.example.report.trigger", "crash")
                        .with("event.name", "app.crash")
                        .with("exception.type", "java.lang.IllegalStateException")
                        .with(
                            "exception.stacktrace",
                            "java.lang.IllegalStateException\n\tat com.example.app.Map.draw(Map.kt:42)\n\
                             Caused by: java.io.IOException\n\tat com.example.app.Tiles.read(Tiles.kt:7)\n",
                        )
                        .with("thread.name", "main"),
                )],
            ),
        ),
    ];

    for (name, ann) in cases.iter_mut() {
        ann.creator = Some(creator.clone());
        ann.created = Some(FIXED_CREATED.to_string());
        emit_annotation_vector(&out_dir, name, ann, &identity);
    }

    emit_delete_vector(&out_dir, &identity);

    // Invalid cases: SHACL must reject these. Constructed with raw field
    // values (bypassing the `Body::star`/`scalar`/etc. builders, which can
    // only ever produce valid shapes) so the corpus also pins *rejection*
    // behavior, not just acceptance.
    let mut invalid_cases: Vec<(&str, Annotation)> = vec![
        (
            "invalid_textual_body_empty",
            Annotation::new(
                Motivation::Commenting,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::Comment {
                    value: String::new(),
                }],
            ),
        ),
        (
            "invalid_scalar_rating_out_of_bounds",
            Annotation::new(
                Motivation::Assessing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::ScalarRating {
                    value: 11.0,
                    worst: 0.0,
                    best: 10.0,
                }],
            ),
        ),
        (
            "invalid_star_rating_out_of_default_range",
            Annotation::new(
                Motivation::Assessing,
                Target::Iri("https://example.com/item/1".to_string()),
                vec![Body::StarRating {
                    value: 6.0,
                    worst: 1.0,
                    best: 5.0,
                }],
            ),
        ),
    ];

    for (name, ann) in invalid_cases.iter_mut() {
        ann.creator = Some(creator.clone());
        ann.created = Some(FIXED_CREATED.to_string());
        emit_annotation_vector(&out_dir, name, ann, &identity);
    }

    // Cryptographically sound, but signed by a key that is not the creator's:
    // the signature must be refused (ADR 0025).
    let mut forged = Annotation::new(
        Motivation::Assessing,
        Target::Iri("https://example.com/item/1".to_string()),
        vec![Body::star(1.0)],
    )
    .with_created(FIXED_CREATED)
    .with_creator(Creator::new(format!(
        "urn:freedback:key:{}",
        "0".repeat(64)
    )));
    emit_annotation_vector(&out_dir, "invalid_creator_mismatch", &mut forged, &identity);

    println!(
        "wrote {} conformance vectors to {}",
        cases.len() + invalid_cases.len() + 2,
        out_dir.display()
    );
}

/// Where a report comes from, under OpenTelemetry attribute names (ADR 0028).
fn environment(id: &str) -> Facts {
    Facts::new(id)
        .with("service.version", "1.2.0")
        .with("app.build_id", "120")
        .with("os.name", "Android")
        .with("os.version", "15")
        .with("android.os.api_level", "35")
        .with("device.manufacturer", "Example")
        .with("device.model.identifier", "EX-1")
        .with("host.arch", "arm64")
}

fn emit_annotation_vector(out_dir: &Path, name: &str, ann: &mut Annotation, identity: &Identity) {
    // dedup_id and canonical bytes are computed before signing (signature is
    // excluded from both regardless, but this keeps intent obvious).
    let bytes = canonical_bytes(ann).expect("canonicalize");
    let id = dedup_id(ann).expect("dedup_id");
    let outcome = validate_annotation(ann).expect("validator must run");

    identity.sign_annotation(ann).expect("sign");

    let signed_json = serde_json::to_value(&*ann).expect("serialize signed annotation");

    let vector = serde_json::json!({
        "case": name,
        "annotation": signed_json,
        "canonical_bytes_utf8": String::from_utf8(bytes).expect("canonical bytes are UTF-8"),
        "dedup_id": id,
        "signature_verifies": verify_annotation(ann).is_ok(),
        "shacl_conforms": outcome.conforms,
        "shacl_violations": outcome.violations,
    });

    write_vector(out_dir, name, &vector);
}

fn emit_delete_vector(out_dir: &Path, identity: &Identity) {
    // A delete targeting a fixed, arbitrary dedup_id (not one of the above —
    // the delete protocol doesn't require the target to exist or be known).
    let target_dedup_id = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";
    let mut doc = DeleteRequest::new(target_dedup_id, "2026-07-05T12:00:00Z");
    let bytes = doc.canonical_bytes().expect("canonicalize delete doc");
    identity.sign_delete(&mut doc).expect("sign delete");

    let signed_json = serde_json::to_value(&doc).expect("serialize signed delete doc");
    let vector = serde_json::json!({
        "case": "delete",
        "document": signed_json,
        "canonical_bytes_utf8": String::from_utf8(bytes).expect("canonical bytes are UTF-8"),
    });

    write_vector(out_dir, "delete", &vector);
}

fn write_vector(out_dir: &Path, name: &str, vector: &serde_json::Value) {
    let path = out_dir.join(format!("{name}.json"));
    let pretty = serde_json::to_string_pretty(vector).expect("pretty-print");
    fs::write(&path, pretty + "\n").unwrap_or_else(|e| panic!("write {}: {e}", path.display()));
}

fn repo_root() -> std::path::PathBuf {
    // CARGO_MANIFEST_DIR is crates/protocol-lib; the repo root is two levels up.
    Path::new(env!("CARGO_MANIFEST_DIR"))
        .join("../..")
        .canonicalize()
        .expect("resolve repo root")
}
