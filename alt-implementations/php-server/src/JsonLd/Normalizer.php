<?php

declare(strict_types=1);

namespace Freedback\JsonLd;

use Freedback\Model\Context;

/**
 * Turns any accepted JSON-LD serialization of an annotation into the one form
 * that is hashed, signed and stored. A port of `from_jsonld` in
 * `crates/protocol-lib/src/jsonld.rs`: keep the two in step, and check them
 * against each other with `spec/conformance-vectors/ingest/`.
 *
 * Input is decoded with objects as `stdClass`, because `{}` and `[]` differ here.
 */
final class Normalizer
{
    private const MOTIVATIONS = ['assessing', 'commenting', 'tagging', 'editing', 'replying'];

    /** Rating type => default [worst, best]. The order matters: first match wins. */
    private const RATINGS = ['StarRating' => [1.0, 5.0], 'ScalarRating' => [0.0, 1.0]];

    /** @throws InvalidAnnotation */
    public static function normalize(mixed $doc): array
    {
        if (!$doc instanceof \stdClass) {
            throw InvalidAnnotation::missing('annotation object');
        }
        if (!\in_array('Annotation', self::types($doc), true)) {
            throw InvalidAnnotation::outOfBounds('type must include "Annotation"');
        }

        $motivation = self::string($doc, 'motivation', 'oa:motivatedBy', 'motivatedBy')
            ?? throw InvalidAnnotation::missing('motivation');
        $motivation = self::local($motivation);
        if (!\in_array($motivation, self::MOTIVATIONS, true)) {
            throw InvalidAnnotation::outOfBounds("unknown motivation: {$motivation}");
        }

        [$found, $target] = self::find($doc, 'target', 'oa:hasTarget', 'hasTarget');
        $target = $found ? self::target($target) : throw InvalidAnnotation::missing('target');
        [$found, $body] = self::find($doc, 'body', 'oa:hasBody', 'hasBody');
        if (!$found) {
            throw InvalidAnnotation::missing('body');
        }

        return array_filter([
            '@context' => Context::CONTEXT,
            'id' => self::string($doc, 'id', '@id'),
            'type' => 'Annotation',
            'motivation' => $motivation,
            'creator' => self::creator(self::get($doc, 'creator', 'dcterms:creator')),
            'created' => self::string($doc, 'created', 'dcterms:created'),
            'target' => $target,
            'body' => array_map([self::class, 'body'], \is_array($body) ? $body : [$body]),
            'conformsTo' => self::string($doc, 'conformsTo', 'dcterms:conformsTo') ?? Context::PROFILE_URL,
            'rights' => self::iri(self::get($doc, 'rights', 'dcterms:rights')),
            'signature' => self::signature(self::get($doc, 'signature', 'freedback:signature')),
        ], static fn (mixed $v): bool => $v !== null);
    }

    private static function target(mixed $v): string|array
    {
        if (\is_string($v)) {
            return $v;
        }
        if (\is_array($v)) {
            return $v === [] ? throw InvalidAnnotation::missing('target') : self::target($v[0]);
        }
        if (!$v instanceof \stdClass) {
            throw InvalidAnnotation::outOfBounds('target must be an IRI or object');
        }
        $source = self::string($v, 'source', 'id', '@id', 'oa:hasSource', 'hasSource')
            ?? throw InvalidAnnotation::missing('target.source');
        [$found, $selector] = self::find($v, 'selector', 'oa:hasSelector', 'hasSelector');
        return $found ? ['source' => $source, 'selector' => self::selector($selector)] : $source;
    }

    private static function selector(mixed $v): array
    {
        if (!$v instanceof \stdClass) {
            throw InvalidAnnotation::outOfBounds('selector must be an object');
        }
        $types = self::types($v);
        if (\in_array('TextQuoteSelector', $types, true)) {
            return ['type' => 'TextQuoteSelector', 'exact' => self::string($v, 'exact', 'oa:exact') ?? '']
                + array_filter([
                    'prefix' => self::string($v, 'prefix', 'oa:prefix'),
                    'suffix' => self::string($v, 'suffix', 'oa:suffix'),
                ], 'is_string');
        }
        if (\in_array('TextPositionSelector', $types, true)) {
            return [
                'type' => 'TextPositionSelector',
                'start' => self::offset(self::number($v, 'start', 'oa:start')),
                'end' => self::offset(self::number($v, 'end', 'oa:end')),
            ];
        }
        throw InvalidAnnotation::outOfBounds('unsupported selector type');
    }

    private static function body(mixed $v): array
    {
        if (!$v instanceof \stdClass) {
            throw InvalidAnnotation::outOfBounds('body must be an object');
        }
        $types = self::types($v);
        $value = self::number($v, 'ratingValue', 'schema:ratingValue') ?? 0.0;

        foreach (self::RATINGS as $type => [$worst, $best]) {
            if (\in_array($type, $types, true)) {
                return self::rating(
                    $type,
                    $value,
                    self::number($v, 'worstRating', 'schema:worstRating') ?? $worst,
                    self::number($v, 'bestRating', 'schema:bestRating') ?? $best,
                );
            }
        }
        if (\in_array('ThumbRating', $types, true)) {
            return self::rating('ThumbRating', $value >= 0.5 ? 1.0 : 0.0, 0.0, 1.0);
        }
        if (\in_array('TextualBody', $types, true)) {
            $purpose = self::local(self::string($v, 'purpose', 'oa:hasPurpose', 'hasPurpose') ?? '');
            return [
                'type' => 'TextualBody',
                'value' => self::string($v, 'value', 'rdf:value') ?? '',
                'format' => 'text/plain',
                'purpose' => \in_array($purpose, ['tagging', 'editing', 'replying'], true) ? $purpose : 'commenting',
            ];
        }
        return self::facts($v, $types) ?? throw InvalidAnnotation::outOfBounds('unrecognized body type');
    }

    /**
     * A `SpecificResource` that describes the target with a `schema:Dataset`
     * (ADR 0028); null if the body is something else. Missing or non-text parts
     * become empty text, which the shapes refuse.
     */
    private static function facts(\stdClass $body, array $types): ?array
    {
        $source = self::get($body, 'source', 'oa:hasSource', 'hasSource');
        if (
            !\in_array('SpecificResource', $types, true)
            || self::local(self::string($body, 'purpose', 'oa:hasPurpose', 'hasPurpose') ?? '') !== 'describing'
            || !$source instanceof \stdClass
            || !\in_array('Dataset', self::types($source), true)
        ) {
            return null;
        }

        [$found, $items] = self::find($source, 'schema:variableMeasured', 'variableMeasured');
        $items = $found ? (\is_array($items) ? $items : [$items]) : [];
        return [
            'type' => 'SpecificResource',
            'purpose' => 'describing',
            'source' => array_filter([
                'id' => self::string($source, 'id', '@id'),
                'type' => 'schema:Dataset',
                'schema:temporalCoverage' => self::string($source, 'schema:temporalCoverage', 'temporalCoverage'),
                'schema:variableMeasured' => array_map([self::class, 'fact'], $items),
            ], static fn (mixed $v): bool => $v !== null),
        ];
    }

    private static function fact(mixed $v): array
    {
        if (!$v instanceof \stdClass || !\in_array('PropertyValue', self::types($v), true)) {
            throw InvalidAnnotation::outOfBounds('a fact must be a schema:PropertyValue');
        }
        return [
            'type' => 'schema:PropertyValue',
            'schema:propertyID' => self::string($v, 'schema:propertyID', 'propertyID') ?? '',
            // Not plain `value`: that term is rdf:value.
            'schema:value' => self::string($v, 'schema:value') ?? '',
        ];
    }

    private static function rating(string $type, float $value, float $worst, float $best): array
    {
        return [
            'type' => ["freedback:{$type}", 'schema:Rating'],
            'schema:ratingValue' => $value,
            'schema:worstRating' => $worst,
            'schema:bestRating' => $best,
        ];
    }

    private static function creator(mixed $v): ?array
    {
        if (\is_string($v)) {
            return ['id' => $v];
        }
        $id = $v instanceof \stdClass ? self::string($v, 'id', '@id') : null;
        if ($id === null) {
            return null;
        }
        $type = self::string($v, 'type', '@type');
        return ['id' => $id] + ($type === null ? [] : ['type' => $type]);
    }

    private static function signature(mixed $v): ?array
    {
        if (!$v instanceof \stdClass) {
            return null;
        }
        $signature = [
            'alg' => self::string($v, 'alg', 'freedback:alg'),
            'kid' => self::string($v, 'kid', 'freedback:kid'),
            'sig' => self::string($v, 'sig', 'freedback:sig'),
        ];
        return \in_array(null, $signature, true) ? null : $signature;
    }

    // --- reading fields ---------------------------------------------------

    /**
     * The first of these names that is present, even if its value is null.
     *
     * @return array{0:bool, 1:mixed} whether one was found, and its value
     */
    private static function find(\stdClass $o, string ...$names): array
    {
        foreach ($names as $name) {
            if (property_exists($o, $name)) {
                return [true, $o->{$name}];
            }
        }
        return [false, null];
    }

    private static function get(\stdClass $o, string ...$names): mixed
    {
        return self::find($o, ...$names)[1];
    }

    private static function string(\stdClass $o, string ...$names): ?string
    {
        $v = self::get($o, ...$names);
        return \is_string($v) ? $v : null;
    }

    /** A number, or a string holding one. */
    private static function number(\stdClass $o, string ...$names): ?float
    {
        $v = self::get($o, ...$names);
        if (\is_string($v) && preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/D', $v) === 1) {
            $v = (float) $v;
        }
        if (!\is_int($v) && !\is_float($v)) {
            return null;
        }
        return is_finite((float) $v) ? (float) $v : throw InvalidAnnotation::outOfBounds('number is too large');
    }

    /** A character offset. Like Rust's `as u64`: truncated, and never negative. */
    private static function offset(?float $v): int|float
    {
        $v = max(0.0, $v ?? 0.0);
        return $v < 9.2e18 ? (int) $v : min(floor($v), 18446744073709551615.0);
    }

    /** An IRI given as a string or as a `{"id": …}` node. */
    private static function iri(mixed $v): ?string
    {
        if ($v instanceof \stdClass) {
            return self::string($v, 'id', '@id');
        }
        return \is_string($v) ? $v : null;
    }

    /** @return list<string> the local names of the node's types */
    private static function types(\stdClass $o): array
    {
        $types = self::get($o, 'type', '@type');
        $types = \is_array($types) ? $types : [$types];
        return array_map([self::class, 'local'], array_values(array_filter($types, 'is_string')));
    }

    /** `oa:Annotation` and `http://www.w3.org/ns/oa#Annotation` => `Annotation`. */
    private static function local(string $s): string
    {
        return substr($s, \strlen($s) - strcspn(strrev($s), ':/#'));
    }
}
