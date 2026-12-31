# ADR 0027 — Access keys for private servers

- **Status:** accepted
- **Date:** 2026-12-31

## Context

A server is open by default: anyone may read, and anyone who signs may publish.
Someone who collects feedback from their own mobile app wants neither. Bug reports
are addressed to them, not to the public.

Bearer tokens (ADR 0003) do not fit. A token stands for one user, and may state any
creator. Shipped inside an app, a single token would be shared by all users, and
whoever extracted it could act as any of them.

## Decision

A server may be given two lists of keys. Both are empty by default, which changes
nothing. A client sends a key in the header `Freedback-Key`.

| Request | Needs |
|---|---|
| `GET /`, `GET /.well-known/freedback`, any `OPTIONS` | nothing |
| `DELETE /annotations/{id}` | nothing more than the author's proof (ADR 0021) |
| `POST /annotations/`, `PUT /submit/…` | an **app key**, if there are any |
| everything else, including unknown paths | a **read key**, if there are any |

- A missing or wrong key gets a `401`.
- An app key never allows reading, and a read key never allows publishing.
- A key identifies no author. Signatures and bearer tokens work as before.
- When reading is restricted, responses carry `Cache-Control: private, no-cache`.
- `/.well-known/freedback` lists the restricted operations in `keyRequired`:
  `["publish", "read"]`.
- Keys have at least 20 characters. A wrong configuration stops the server rather
  than opening it.

## Why an app key is not a secret

An app is distributed to people who can unpack it. The key keeps robots and
passers-by away, and can be revoked. It is designed so that extracting it gives
nothing but the ability to publish under one's own signature.

## Alternatives

- **Platform attestation** (Play Integrity). Stronger, but tied to Google services,
  so it excludes F-Droid builds and many devices.
- **HTTP Basic authentication by the web server.** It cannot tell publishing from
  reading, and hides `/.well-known/freedback`.

## Consequences

- A server that restricts reading does not federate: collection servers cannot
  read it. That is the point.
- The web widgets have no way to send a key yet, so they do not work with a server
  that requires one.
- Users of the app cannot list what they sent. The app must remember the ids of
  its own annotations if it wants to offer erasure.
- There is still no limit on how much a holder of the app key can publish.
