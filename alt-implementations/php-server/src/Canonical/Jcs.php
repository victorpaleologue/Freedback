<?php

declare(strict_types=1);

namespace Freedback\Canonical;

/**
 * RFC 8785 JSON Canonicalization Scheme (JCS), scoped to what Freedback
 * annotations actually contain: nested objects/arrays, UTF-8 strings,
 * booleans, null, and numbers that are either small integers or ordinary
 * decimal floats.
 *
 * Known gaps versus full RFC 8785 — flagged, not hidden, per CLAUDE.md's
 * "external formal oracle" requirement. Both need checking against the
 * official RFC 8785 reference vectors before this can be certified:
 *  - Object-key sorting compares PHP byte strings, not UTF-16 code units.
 *    Identical for the ASCII-only keys this protocol actually emits; would
 *    differ only for non-ASCII keys containing characters outside the Basic
 *    Multilingual Plane adjacent to the surrogate range.
 *  - Number formatting uses PHP's own shortest-round-trip float-to-string
 *    (matches ECMA-262 Number::toString for ordinary magnitudes, which is
 *    all Freedback's rating values and selector offsets ever produce), but
 *    does not reproduce ECMA's exponential-notation thresholds (>=1e21 or
 *    <1e-6) exactly.
 */
final class Jcs
{
    /** Canonicalize a decoded JSON value (nested arrays/scalars from
     *  `json_decode($s, true)`) to its exact RFC 8785 byte representation. */
    public static function canonicalize(mixed $value): string
    {
        return self::encode(self::normalize($value));
    }

    /** Recursively sort object keys; arrays (JSON lists) keep their order —
     *  JCS only reorders object members, never array elements. */
    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (self::isList($value)) {
                return array_map([self::class, 'normalize'], $value);
            }
            $keys = array_keys($value);
            usort($keys, [self::class, 'compareKeys']);
            $out = [];
            foreach ($keys as $k) {
                $out[$k] = self::normalize($value[$k]);
            }
            return $out;
        }
        return $value;
    }

    private static function isList(array $a): bool
    {
        return $a === [] || array_keys($a) === range(0, count($a) - 1);
    }

    private static function compareKeys(string $a, string $b): int
    {
        return strcmp($a, $b);
    }

    private static function encode(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::encodeNumber($value);
        }
        if (is_string($value)) {
            return self::encodeString($value);
        }
        if (is_array($value)) {
            if (self::isList($value)) {
                return '[' . implode(',', array_map([self::class, 'encode'], $value)) . ']';
            }
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = self::encodeString((string) $k) . ':' . self::encode($v);
            }
            return '{' . implode(',', $parts) . '}';
        }
        throw new \InvalidArgumentException('cannot canonicalize value of type ' . get_debug_type($value));
    }

    private static function encodeNumber(float $value): string
    {
        if (is_nan($value) || is_infinite($value)) {
            throw new \InvalidArgumentException('JCS cannot encode NaN/Infinity');
        }
        if ($value === 0.0) {
            // Normalizes -0.0 to "0" too — ECMA-262 Number::toString does the same.
            return '0';
        }

        // Force shortest-round-trip formatting regardless of the host's
        // php.ini (serialize_precision=-1 is the modern default, but a
        // library meant to run on arbitrary hosts shouldn't depend on it).
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            $encoded = json_encode($value);
        } finally {
            ini_set('serialize_precision', $previous);
        }
        if ($encoded === false) {
            throw new \InvalidArgumentException('failed to encode float');
        }
        return $encoded;
    }

    private static function encodeString(string $value): string
    {
        // Without the last flag, PHP escapes U+2028 and U+2029; RFC 8785 does not.
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        if ($encoded === false) {
            throw new \InvalidArgumentException('failed to encode string (invalid UTF-8?)');
        }
        return $encoded;
    }
}
