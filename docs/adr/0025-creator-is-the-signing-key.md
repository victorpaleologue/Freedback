# ADR 0025 — A signed annotation's creator is its signing key

- **Status:** accepted (closes a gap in ADR 0003)
- **Date:** 2026-12-31

## Context

INVARIANT 4 says the creating identity owns the annotation: edits supersede by
`(issuer, target)` and only the owner may erase. The server took `issuer` from
`creator.id` but verified the signature only against the key embedded in the
signature itself. Nothing tied the two together.

So anyone could sign with their own key while naming someone else as creator.
A newer forgery then replaced the victim's annotation in `/sync`, and every
reader displayed it as the victim's. The JWT and Mangrove submission routes had
the same gap.

## Decision

If a signed annotation states a `creator`, its `id` must be the issuer id of the
signing key: `urn:freedback:key:<sha256-hex-of-SPKI-DER>`. Otherwise it is
refused with `403 Forbidden`, the answer already given to a delete signed by the
wrong key. A bad signature remains `401`.

The rule holds on every signed path: `POST /annotations/` (each batch item fails
on its own), `PUT /submit/{jwt}` and `PUT /submit/mangrove/{jwt}`. It lives in
`protocol-lib`, so every caller of `verify_annotation` gets it.

An annotation with **no** creator is still accepted. It claims nothing, and the
key that signed it can still erase it.

This is authentication, not shape validation, so it does not belong in SHACL
(INVARIANT 3): no shape can hash a key.

## Alternatives

- **Ignore the stated creator and derive it from the key.** `creator` is part of
  the content address, so the server would store something its author did not
  sign.
- **Key edits by the signing key and leave `creator` alone.** `/sync` would be
  safe, but readers would still show the forged name.

## Consequences

- A client that signs under any other creator id (a `did:`, a profile URL) is now
  refused. The CLI, the widgets and the mobile app already sign correctly.
- Re-exporting someone else's annotation as a JWT with one's own key no longer
  produces a submittable token.
- Annotations stored before this change are not re-checked.
- Bearer tokens are out of scope. An app holding one may still state any creator
  for what it submits; the operator who issued the token vouches for it.
- The `invalid_creator_mismatch` conformance vector pins the rule for other
  implementations.
