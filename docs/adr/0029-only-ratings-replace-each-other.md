# ADR 0029 — Only ratings replace each other

- **Status:** accepted (amends INVARIANT 4 and ADR 0021, point 5)
- **Date:** 2026-12-31

## Context

A newer annotation by the same author about the same target counted as an edit of
the older one, whatever either contained. `/sync` and the sync client then showed
only the newest.

That is right for ratings: a person has one current opinion of a thing. It is wrong
for the rest. A second problem report hid the first, and a comment hid the rating
given just before. The first app that sends problem reports always has the same
author and the same target, so every report would have hidden the previous one.

## Decision

Only annotations with the motivation `assessing` replace each other, per
`(issuer, target)`, newest first. Comments, tags, issues and replies all stand,
until their author erases them.

To change a comment, publish the new text, then erase the old one (ADR 0021). The
mobile app does this. If the erasure fails, both remain and it can be tried again:
no text is lost.

`/sync?latest_edits_only=false` and `GET /annotations/` always returned everything,
and still do.

## Alternatives

- **An explicit link to the replaced annotation.** More precise, but needs a new
  property, and every old client would ignore it.
- **One target per incident.** Then nobody can ask for all reports about an app.

## Consequences

- `/sync` returns more items than before to existing clients.
- Comments that were edited by publishing again, with an older mobile app, show up
  beside their old version in the sync view, as they already did in
  `GET /annotations/`.
- The sync client brings its local store up to date when it opens it.
