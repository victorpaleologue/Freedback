# Conformance vectors

Language-neutral golden fixtures for certifying a non-Rust Freedback
implementation (see `CLAUDE.md` §"Alternate implementations"). Rust is the
reference implementation; every vector here is generated **from** it, never
hand-derived — don't trust a paraphrase of RFC 8785/JCS or the SHACL shapes
over the actual canonicalizer/validator output.

## Regenerating

```
cargo run -p freedback-protocol --example gen_conformance_vectors
```

Overwrites every file in this directory. The signing identity is a fixed,
checked-in PKCS#8 keypair (not `Identity::generate()`), so repeated runs are
byte-identical. See `crates/protocol-lib/examples/gen_conformance_vectors.rs`.

## Format

Each `<case>.json` (except `delete.json`) has:

| Field | Meaning |
|---|---|
| `case` | the vector's name |
| `annotation` | the full, signed annotation JSON-LD document |
| `canonical_bytes_utf8` | the exact RFC 8785 JCS bytes (with `id`/`signature` stripped), as a UTF-8 string |
| `dedup_id` | `lowercase_hex(SHA-256(canonical_bytes))` |
| `signature_verifies` | whether the signature must be accepted; `false` only for `invalid_creator_mismatch` |
| `shacl_conforms` / `shacl_violations` | the validator's verdict against `ontology/shapes.ttl` |

`delete.json` has the same shape but for a `DeleteRequest` document instead
of an `Annotation` (no `dedup_id` — the delete targets one by reference, it
doesn't have its own).

## What a certified implementation must reproduce

For every `<case>.json`:
1. Re-canonicalizing the `annotation` (or `document`) object, with `id` and
   `signature` removed, MUST yield `canonical_bytes_utf8` **byte-for-byte**.
2. Hashing those bytes MUST yield `dedup_id`.
3. Verifying `annotation.signature` against the canonical bytes (recomputed
   with `signature` set to absent first) MUST succeed, using the public key
   embedded in `signature.kid`. This is true of every case; `signature_verifies`
   is the verdict once step 4 is taken into account.
4. Deriving the issuer id from `signature.kid` (SHA-256 of the key's SPKI DER
   bytes, prefixed `urn:freedback:key:`) MUST equal `annotation.creator.id`.
   Where it does not (`invalid_creator_mismatch`), the annotation MUST be
   refused, with `403` over HTTP (ADR 0025).
5. Validating the annotation against `ontology/shapes.ttl` MUST produce the
   same `shacl_conforms` verdict (the `invalid_*` cases exist specifically to
   pin *rejection* behavior, not just acceptance).

## Ingest verdicts

`ingest/cases.json` pins what comes before all of the above: how a submitted
document is normalized (ADR 0007, ADR 0011) and validated. Each entry has a
`case` name, the `input` exactly as submitted, and the `verdict` of Rust:

- `{"annotation", "conforms", "violations"}`: read, then judged by the shapes;
- `{"annotation", "error"}`: an annotation, but one that cannot be processed;
- `{"error"}`: not an annotation.

An implementation MUST give the same verdict, with the same `annotation` and the
same `violations` in the same order. The wording of an `error` is free.

To record the verdicts again, after adding an input or changing the shapes:

```
jq '[.[].input]' spec/conformance-vectors/ingest/cases.json |
  cargo run -p freedback-protocol --features jsonld --example shacl_sidecar > verdicts.json
jq -c --slurpfile v verdicts.json 'to_entries[] | .value + {verdict: $v[0][.key]}' \
  spec/conformance-vectors/ingest/cases.json | jq -s . > cases.json
```

## Cases

- `comment`, `tag`, `issue`, `reply` — the four `oa:TextualBody` purposes.
- `comment_line_separators` — U+2028 and U+2029, which many JSON encoders escape
  and RFC 8785 does not.
- `star_rating`, `scalar_rating_custom_scale`, `thumb_rating_up` — the three
  rating body types (the scalar case uses a non-default `0..=10` scale to
  exercise the `worst ≤ value ≤ best` cross-check, ADR 0009).
- `issue_with_facts`, `crash_facts` — a problem report with facts about its
  circumstances, with a text and without one (ADR 0028).
- `delete` — a signed `DeleteRequest` erasure document (ADR 0021).
- `invalid_textual_body_empty`, `invalid_scalar_rating_out_of_bounds`,
  `invalid_star_rating_out_of_default_range` — must be **rejected** by SHACL
  validation; included so a port's validator is checked on rejection, not
  only acceptance.
- `invalid_creator_mismatch` — a valid signature by a key that is not the
  creator's; must be **refused**, though it conforms to SHACL.

This corpus does not yet cover: selectors (`TextQuoteSelector` /
`TextPositionSelector`), batch submission, pagination, `/sync` edit-supersede
collapsing, or the full HTTP error-shape surface — those need the black-box
HTTP conformance suite CLAUDE.md also calls for, which is still TODO.
