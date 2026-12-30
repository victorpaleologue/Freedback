<?php

declare(strict_types=1);

namespace Freedback\Model;

/**
 * Stateless helpers over an annotation's decoded-JSON array form. This
 * implementation deliberately does not wrap annotations in a rich class
 * hierarchy — the wire shape *is* the model, and every operation that
 * matters (canonicalization, signing, storage) operates on that shape
 * directly, so a parallel typed hierarchy would just be another place for
 * the exact field names/shapes to drift from the Rust reference.
 */
final class Annotation
{
    /** The target's bare source IRI, whether `target` is a plain string or
     *  `{"source":..., "selector":...}`. */
    public static function targetSource(array $annotation): string
    {
        $target = $annotation['target'] ?? null;
        if (is_string($target)) {
            return $target;
        }
        if (is_array($target) && isset($target['source']) && is_string($target['source'])) {
            return $target['source'];
        }
        throw new \InvalidArgumentException('annotation has no valid target');
    }

    /** `creator.id`, or null if the annotation has no creator. */
    public static function creatorId(array $annotation): ?string
    {
        $creator = $annotation['creator'] ?? null;
        if (is_array($creator) && isset($creator['id']) && is_string($creator['id'])) {
            return $creator['id'];
        }
        return null;
    }

    /** Unix timestamp parsed from `created` (RFC3339), or 0 if absent/unparseable. */
    public static function iatOf(array $annotation): int
    {
        $created = $annotation['created'] ?? null;
        if (!is_string($created) || $created === '') {
            return 0;
        }
        $ts = strtotime($created);
        return $ts === false ? 0 : $ts;
    }

    /** Minimal structural check (mirrors the Rust server's `structural_check`,
     *  which runs before SHACL validation): `type` must be `"Annotation"` and
     *  `body` must be a non-empty array. Returns violation messages (empty = ok). */
    public static function structuralCheck(array $annotation): array
    {
        $violations = [];
        if (($annotation['type'] ?? null) !== 'Annotation') {
            $violations[] = 'type must be "Annotation"';
        }
        if (!isset($annotation['body']) || !is_array($annotation['body']) || $annotation['body'] === []) {
            $violations[] = 'body must be a non-empty array';
        }
        return $violations;
    }
}
