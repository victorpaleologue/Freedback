# ADR 0028 — Facts about the circumstances of a report

- **Status:** accepted
- **Date:** 2026-12-31
- **Builds on:** ADR 0023 (issues), INVARIANT 2 (typed feedback in the body)

## Context

The first real app to use Freedback sends problem reports and crashes. Whoever
fixes the app needs to know the app version, the phone model, the system version
and, after a crash, where the code failed. An issue only had a text.

We looked for an existing vocabulary, and read these:

| Source | Finding |
|---|---|
| W3C Web Annotation | Has the structure: a `SpecificResource` body with a `purpose`. `oa:describing` is for a description of the target, "as opposed to a comment" about it. |
| OSLC Change Management | `oslc_cm:Defect` is a tracker's record: state, severity, priority. Not what happened on a device. |
| schema.org | `Error` is pending. `operatingSystem` and `device` mean "supported" and "required", not "in use". `Dataset`, `variableMeasured` and `PropertyValue` are stable and generic. |
| DOAP, EARL | Projects and test results, not incidents. |
| OpenTelemetry | Not RDF, but has established names for exactly these facts. Its app and device names are still in development. |

We found no RDF class for an app incident or a crash.

## Decision

Facts are one more body, beside the text or alone:

```json
{
  "type": "SpecificResource",
  "purpose": "describing",
  "source": {
    "id": "urn:uuid:3f0c8a52-6d1e-4b7a-9c35-2e8f41d7b601",
    "type": "schema:Dataset",
    "schema:temporalCoverage": "2026-06-21T09:59:30Z",
    "schema:variableMeasured": [
      { "type": "schema:PropertyValue", "schema:propertyID": "service.version", "schema:value": "1.2.0" }
    ]
  }
}
```

- **No new vocabulary.** The structure is W3C, the facts are schema.org.
- **`propertyID`** should be an OpenTelemetry attribute name when one fits, and
  otherwise a name under a reverse domain, such as `com.example.report.trigger`.
  The shapes do not enforce it.
- **Values are text.** Numbers would bring formatting differences into the signed
  bytes. The order of the facts is signed too.
- **`id`** is an IRI, normally a random `urn:uuid:`. It can link to data kept
  elsewhere, such as a log too private to publish.
- **`temporalCoverage`** is when the facts held. `created` is when the report was
  written, which for a crash may be the next start, after an update.
- **A crash** is an issue without a text: motivation `editing`, facts alone.
- The rules are in `ontology/shapes.ttl`, as always.

Recommended names for an app: `service.version`, `app.build_id`, `os.name`,
`os.version`, `android.os.api_level`, `device.manufacturer`,
`device.model.identifier`, `host.arch`. For a crash: `event.name` = `app.crash`,
`exception.type`, `exception.stacktrace`, `thread.name`.

**Privacy.** Exception messages can contain what the user typed or said, file
names and addresses. Remove them from the stack trace, and do not send logs.

## Attachments

Not implemented: the first app needs none. The place for them is the same kind of
body, whose `source` is a file instead of a `schema:Dataset`. Its `id` would be the
hash of the content (RFC 6920, `ni:///sha-256;…`), so that the signature covers the
file and the id is the same on every server. Upload, access and erasure have to be
designed first. Until then, such a body is refused.

## Alternatives

- **Lines of `key: value` in a comment.** Works without any change, but no reader
  can rely on it, and it mixes what a person wrote with what a program measured.
- **A `freedback:Incident` class.** New vocabulary for something that standard
  terms express (INVARIANT 2).
- **`generator` or `renderedVia`**, the W3C terms for the software involved. They
  describe the program that wrote the annotation or displayed the target, and have
  no room for a phone or a stack trace.
- **A crash reporting service.** It groups, filters and expires reports, which
  Freedback does not. Better for an app with many users; this format does not
  replace one.

## Consequences

- Servers and clients from before this change refuse these annotations (`400`), or
  fail to read them. Upgrade servers and collectors first.
- A server only filters by target. Filtering by version or phone, and grouping
  crashes, is up to whoever reads.
- Mangrove export leaves the facts out. The widgets and the mobile app do not show
  them.
