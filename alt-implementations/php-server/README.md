# Freedback PHP+MySQL server (certified, non-reference)

A feedback-server equivalent for PHP-only hosts that can't run a persistent
Rust process or Docker. Built under CLAUDE.md's **"Alternate
implementations"** rules: Rust (`crates/feedback-server`) is the sole
reference implementation; this exists purely for hosting reach, and any
behavioral divergence from Rust that survives review is a spec bug, not a
PHP bug.

## Status: experimental — not yet certified

Per CLAUDE.md, this MUST NOT be advertised as a conforming Freedback server
until every item below is done. Current state:

| Requirement | Status |
|---|---|
| Golden fixture vectors (canonical bytes, dedup_id, signature, issuer id) | ✅ `tests/ConformanceVectorsTest.php` passes against every vector in `/spec/conformance-vectors/` |
| SHACL validation sourced from the real engine, not hand-rolled | ⚠️ Delegates to the Rust reference validator via a sidecar process (`crates/protocol-lib/examples/shacl_sidecar.rs`) — correct, but see "SHACL sidecar" below for why this isn't yet deployment-ready |
| External formal oracles (RFC 8785 reference vectors, Project Wycheproof) | ❌ Not run yet. `src/Canonical/Jcs.php` and `src/Crypto/Es256.php` document their own known gaps (object-key sort uses byte order not UTF-16 code units; number formatting doesn't reproduce ECMA's exponential-notation thresholds) — harmless for every value Freedback actually produces, unverified beyond that |
| Black-box HTTP conformance suite (implementation-agnostic, run against both servers) | ❌ Not built yet. `tests/ServerTest.php` only exercises this PHP server in isolation |
| Storage honors `FeedbackStore`'s semantics | ✅ `tests/MySqlStoreTest.php`: idempotent put, `(iat, dedup_id)` ordering, edit-supersede collapsing in `/sync`, first-delete-wins / cannot-resurrect erasure |

## Scope

Implements: `GET /.well-known/freedback`, `POST /annotations/` (single +
batch, `207 Multi-Status` with per-item results per ADR 0018's
persist-valid-items policy), `GET /annotations/` (pagination, `ETag`/
`Last-Modified`/conditional GET), `GET /annotations/{id}` (`200`/`404`/`410`),
`DELETE /annotations/{id}` (erasure, ADR 0021), `GET /tombstones`,
`GET /sync`, `POST /annotations/by-id`.

Deliberately **not** implemented (CLAUDE.md: "does not need to cover
discovery-server or collection-server unless a PHP host specifically needs
them" — same reasoning extends to these feedback-server extras, which are
export/interop/additive, not core publish/serve/sync/erase semantics):
`PUT /submit/{jwt}`, `PUT /submit/mangrove/{jwt}`, `POST /negentropy`.

## SHACL sidecar

`src/Validation/ShaclGateway.php` shells out to a compiled Rust binary built
from `crates/protocol-lib/examples/shacl_sidecar.rs` — the same `Validator`
the Rust servers use, reading `ontology/shapes.ttl` at compile time. This
satisfies invariant 3 (validation lives entirely in SHACL, never
re-implemented by hand) correctly, but awkwardly for a PHP-only host: it
needs a Rust toolchain to build the sidecar once, and process-spawn
(`proc_open`) permission at runtime. Both are reasonable to assume on a VPS
but not on the most restrictive shared PHP hosts — the same hosting
constraint this whole implementation exists to work around. A real
deployment should either ship the pre-built sidecar binary alongside the PHP
code, or point `FREEDBACK_SHACL_SIDECAR` at a small always-on validation
microservice reachable over HTTP/a Unix socket instead. Flagged here rather
than hidden.

## Configuration (environment variables, `public/index.php`)

| Variable | Default |
|---|---|
| `FREEDBACK_MYSQL_DSN` | `mysql:host=127.0.0.1;dbname=freedback;charset=utf8mb4` |
| `FREEDBACK_MYSQL_USER` | `root` |
| `FREEDBACK_MYSQL_PASSWORD` | *(empty)* |
| `FREEDBACK_BASE_URL` | `http://localhost:8080` |
| `FREEDBACK_SHACL_SIDECAR` | `../../../target/release/examples/shacl_sidecar` (relative to `public/`) |

## Running

```sh
composer install

# Schema (MySQL/MariaDB):
mysql -u root freedback < schema/schema.sql

# Build the SHACL sidecar once (from the repo root):
cargo build --release --example shacl_sidecar -p freedback-protocol

# Dev server:
FREEDBACK_SHACL_SIDECAR=$(pwd)/../../target/release/examples/shacl_sidecar \
  php -S 127.0.0.1:8080 -t public public/index.php
```

## Testing

```sh
composer install

# A MySQL instance reachable via FREEDBACK_TEST_MYSQL_{DSN,USER,PASSWORD}
# (storage/HTTP tests skip gracefully if none is reachable):
mysql -u root -e 'CREATE DATABASE IF NOT EXISTS freedback_test'
mysql -u root freedback_test < schema/schema.sql

# The SHACL sidecar (debug build is fine for tests):
( cd ../.. && cargo build -p freedback-protocol --example shacl_sidecar )

vendor/bin/phpunit
```

`tests/ConformanceVectorsTest.php` needs no MySQL or sidecar — it only
exercises canonicalization, hashing, and signature verification against
`/spec/conformance-vectors/`, so it's the fastest first thing to run after
touching `src/Canonical/` or `src/Crypto/`.

## Known gaps before this can be called "supported"

- No RFC 8785 / Project Wycheproof oracle testing yet (see table above).
- No black-box HTTP conformance suite shared with the Rust server — a real
  implementation-agnostic test suite, not this repo's own `ServerTest.php`.
- `TextQuoteSelector`/`TextPositionSelector` targets round-trip through
  storage untouched (they're just part of the stored JSON blob) but have no
  dedicated tests here.
- The SHACL sidecar's process-spawn dependency (see above).
