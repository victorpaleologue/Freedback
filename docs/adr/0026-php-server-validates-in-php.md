# ADR 0026 — The PHP server validates in PHP

- **Status:** accepted
- **Date:** 2026-12-31

## Context

The PHP server exists for hosts that offer PHP, MySQL and nothing else. Its first
version ran JSON-LD normalization and SHACL validation in a Rust program started
with `proc_open`, because `CLAUDE.md` asked for a SHACL engine outside PHP. The
first real host we tried disables `proc_open` and every similar function, as
shared hosting often does. The server could not run where it is needed.

The Rust server does not use an external SHACL engine either. `validation.rs`
interprets the constraints that `ontology/shapes.ttl` uses.

## Decision

The PHP server does the same, in PHP, and starts no program.

- `ontology/shapes.ttl` stays the only place where rules are written
  (INVARIANT 3). The PHP code knows what `sh:maxInclusive` means, not that stars
  stop at 5.
- A shapes file that uses an unknown constraint is refused, so a new kind of rule
  cannot be skipped in silence.
- Third-party `@context`s (ADR 0011) go through `digitalbazaar/json-ld`, a pure
  PHP library, with the same bundled contexts and no network access.
- `spec/conformance-vectors/ingest/` records what Rust answers to several hundred
  documents, valid and not. The PHP tests must give the same answers.

## Alternatives

- **A validation service shared by PHP servers.** Publishing anywhere would
  depend on that one service, and it would see everything published.
- **Asking hosts to allow `proc_open`.** Most people cannot get that.

## Consequences

- Two implementations of normalization must change together. The recorded
  verdicts are what catches a difference.
- The JSON-LD library implements JSON-LD 1.0. A third-party `@context` that needs
  1.1 features is refused with a `400`. Documents that use the usual Web
  Annotation or Freedback terms never reach it.
- The package no longer depends on the machine type, and builds without Rust.
