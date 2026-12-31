# Developing the PHP server

For installing it, see [README.md](README.md). This page is for changing it.

## Rules

`CLAUDE.md`, "Alternate implementations", governs this folder. In short: Rust
(`crates/feedback-server`) defines the behavior, and this server exists only to
reach hosts Rust cannot. A difference between the two is a bug here or a gap in
the specification, never a feature.

Two steps are therefore not written in PHP at all. JSON-LD normalization and
SHACL validation run in `bin/freedback-sidecar`, a static build of
`crates/protocol-lib/examples/shacl_sidecar.rs`, started once per write request.

## Certification status

This server is **experimental**, and must not be advertised as conforming until
every line below is done.

| Requirement | Status |
|---|---|
| Golden vectors (`/spec/conformance-vectors/`) | Done: `tests/ConformanceVectorsTest.php` |
| Validation by a real SHACL engine | Done: the sidecar |
| Storage semantics of `FeedbackStore` | Done: `tests/MySqlStoreTest.php` |
| Black-box HTTP suite run on both servers | Started: `bin/smoke-test.php` passes on both; not yet exhaustive |
| RFC 8785 and Project Wycheproof vectors | Not done |
| All of it in CI | Not done |

Known gaps in `src/Canonical/Jcs.php`: numbers from 1e21 up or below 1e-6, and
object keys outside ASCII. Neither occurs in ordinary annotations.

Not implemented: `PUT /submit/{jwt}`, `PUT /submit/mangrove/{jwt}` and
`POST /negentropy`. The well-known document does not announce them.

## Tests

```sh
composer install
mysql -e "CREATE DATABASE freedback_test; CREATE USER freedback IDENTIFIED BY 'freedback'; GRANT ALL ON freedback_test.* TO freedback"
mysql freedback_test < schema/schema.sql
(cd ../.. && cargo build -p freedback-protocol --example shacl_sidecar)

FREEDBACK_TEST_MYSQL_USER=freedback FREEDBACK_TEST_MYSQL_PASSWORD=freedback vendor/bin/phpunit
```

Without a database or a sidecar, the tests that need them are skipped.

To compare with the reference, run the same smoke test on the Rust server:

```sh
FREEDBACK_CORS_PERMISSIVE=1 cargo run -p freedback-feedback-server   # from the repository root
php bin/smoke-test.php http://127.0.0.1:8080
```

## Building the package

```sh
bin/build-package.sh
```

It writes `dist/freedback-php-server-<version>.zip`. It needs Rust, PHP,
Composer and `zip`.
