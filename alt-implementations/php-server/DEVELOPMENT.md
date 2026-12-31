# Developing the PHP server

For installing it, see [README.md](README.md). This page is for changing it.

## Rules

`CLAUDE.md`, "Alternate implementations", governs this folder. In short: Rust
(`crates/feedback-server`) defines the behavior, and this server exists only to
reach hosts Rust cannot. A difference between the two is a bug here or a gap in
the specification, never a feature.

Everything runs in PHP: many hosts forbid starting programs (ADR 0026). The parts
that mirror Rust code must change together with it:

| PHP | Rust (`crates/protocol-lib/src/`) |
|---|---|
| `src/JsonLd/Normalizer.php` | `jsonld.rs` |
| `src/JsonLd/ForeignContext.php` | `jsonld_full.rs` |
| `src/Validation/AnnotationGraph.php` | `rdf.rs` |
| `src/Validation/Shapes.php` | `validation.rs` |

No validation rule is written in PHP. `Shapes.php` interprets
`ontology/shapes.ttl`, and refuses a shapes file that uses a constraint it does
not know. `tests/IngestVectorsTest.php` compares the whole chain with verdicts
recorded from Rust, in `/spec/conformance-vectors/ingest/`.

## Certification status

This server is **experimental**, and must not be advertised as conforming until
every line below is done.

| Requirement | Status |
|---|---|
| Golden vectors (`/spec/conformance-vectors/`) | Done: `tests/ConformanceVectorsTest.php` |
| Validation from `ontology/shapes.ttl` | Done: `tests/IngestVectorsTest.php` |
| Storage semantics of `FeedbackStore` | Done: `tests/MySqlStoreTest.php` |
| Black-box HTTP suite run on both servers | Started: `bin/smoke-test.php` passes on both; not yet exhaustive |
| RFC 8785 and Project Wycheproof vectors | Not done |
| All of it in CI | Not done |

Known gaps in `src/Canonical/Jcs.php`: numbers from 1e21 up or below 1e-6, and
object keys outside ASCII. Neither occurs in ordinary annotations.

Known differences with Rust, where Rust looks wrong (not fixed there yet):

- Rust pastes the target into N-Triples text unescaped, so it accepts some
  targets that are not IRIs, such as `https://a/> .\n_:x <urn:y> <https://b`.
- Rust reads the strings `"NaN"` and `"inf"` as numbers, accepts them as ratings
  and stores `null`. PHP ignores them, as it does any other word.

Not implemented: `PUT /submit/{jwt}`, `PUT /submit/mangrove/{jwt}` and
`POST /negentropy`. The well-known document does not announce them.

## Tests

```sh
composer install
mysql -e "CREATE DATABASE freedback_test; CREATE USER freedback IDENTIFIED BY 'freedback'; GRANT ALL ON freedback_test.* TO freedback"
mysql freedback_test < schema/schema.sql

FREEDBACK_TEST_MYSQL_USER=freedback FREEDBACK_TEST_MYSQL_PASSWORD=freedback vendor/bin/phpunit
```

Without a database, the tests that need one are skipped.

To compare with the reference, run the same smoke test on the Rust server:

```sh
FREEDBACK_CORS_PERMISSIVE=1 cargo run -p freedback-feedback-server   # from the repository root
php bin/smoke-test.php http://127.0.0.1:8080
```

## Building the package

```sh
bin/build-package.sh
```

It writes `dist/freedback-php-server-<version>.zip`. It needs PHP,
Composer and `zip`.
