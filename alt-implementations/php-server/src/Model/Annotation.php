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
        // strtotime() alone would also accept "tomorrow".
        if (
            !is_string($created)
            || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/i', $created) !== 1
        ) {
            return 0;
        }
        $ts = strtotime($created);
        return $ts === false ? 0 : $ts;
    }
}
