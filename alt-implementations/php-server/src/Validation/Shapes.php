<?php

declare(strict_types=1);

namespace Freedback\Validation;

/**
 * A SHACL interpreter. It knows what the constraints of the SHACL language
 * mean, and nothing about Freedback: every rule comes from
 * `ontology/shapes.ttl`, as INVARIANT 3 requires. A counterpart of
 * `crates/protocol-lib/src/validation.rs`, with the same constraints.
 *
 * A shapes file that uses any other constraint is refused, rather than
 * validated without it.
 */
final class Shapes
{
    private const SH = 'http://www.w3.org/ns/shacl#';

    private const SHAPE_TERMS = ['targetClass', 'property'];
    private const PROPERTY_TERMS = [
        'path', 'message', 'minCount', 'maxCount', 'nodeKind', 'datatype',
        'minInclusive', 'maxInclusive', 'minLength', 'in', 'lessThanOrEquals',
    ];

    /** @var list<array{classes:list<string>, properties:list<array<string,mixed>>}> */
    private array $shapes = [];

    /** @throws ValidatorException */
    public function __construct(string $turtle)
    {
        $graph = Turtle::parse($turtle);
        foreach ($graph->subjectsOfType(self::SH . 'NodeShape') as $shape) {
            $this->refuseUnknown($graph, $shape, self::SHAPE_TERMS);
            $properties = [];
            foreach ($graph->objects($shape, self::SH . 'property') as $node) {
                $this->refuseUnknown($graph, $node, self::PROPERTY_TERMS);
                $property = [];
                foreach (self::PROPERTY_TERMS as $term) {
                    $value = $graph->first($node, self::SH . $term);
                    $property[$term] = match (true) {
                        $value === null => null,
                        $term === 'in' => $graph->list($value),
                        $term === 'message' => $value[0],
                        \is_array($value) => (float) $value[0],
                        default => $value,
                    };
                }
                $property['message'] ??= "constraint on <{$property['path']}> violated";
                $properties[] = $property;
            }
            $this->shapes[] = [
                'classes' => $graph->objects($shape, self::SH . 'targetClass'),
                'properties' => $properties,
            ];
        }
        if ($this->shapes === []) {
            throw new ValidatorException('the shapes file contains no shape');
        }
    }

    /** @return list<string> the violated constraints; empty if the data conforms */
    public function violations(Graph $data): array
    {
        $violations = [];
        foreach ($this->shapes as ['classes' => $classes, 'properties' => $properties]) {
            $nodes = array_merge(...array_map([$data, 'subjectsOfType'], $classes));
            foreach ($properties as $property) {
                foreach ($nodes as $node) {
                    $count = $this->countViolations($property, $data, $node);
                    array_push($violations, ...array_fill(0, $count, $property['message']));
                }
            }
        }
        return $violations;
    }

    private function countViolations(array $p, Graph $data, string $node): int
    {
        $values = $data->objects($node, $p['path']);
        $failed = (int) ($p['minCount'] !== null && \count($values) < $p['minCount'])
            + (int) ($p['maxCount'] !== null && \count($values) > $p['maxCount']);

        foreach ($values as $value) {
            if (
                ($p['nodeKind'] !== null && self::nodeKind($value) !== $p['nodeKind'])
                || ($p['datatype'] !== null && (!\is_array($value) || $value[1] !== $p['datatype']))
            ) {
                $failed++;
                continue; // of the wrong kind: comparing it further means nothing
            }
            $number = self::number($value);
            $failed += (int) ($p['minInclusive'] !== null && ($number === null || $number < $p['minInclusive']))
                + (int) ($p['maxInclusive'] !== null && ($number === null || $number > $p['maxInclusive']))
                + (int) ($p['minLength'] !== null && self::length($value) < $p['minLength'])
                + (int) ($p['in'] !== null && !self::isIn($value, $p['in']));
        }

        if ($p['lessThanOrEquals'] !== null) {
            $others = array_filter(array_map([self::class, 'number'], $data->objects($node, $p['lessThanOrEquals'])), 'is_float');
            foreach ($values as $value) {
                $number = self::number($value);
                $failed += (int) ($number !== null && $others !== [] && $number > min($others));
            }
        }
        return $failed;
    }

    private static function nodeKind(string|array $value): string
    {
        return self::SH . match (true) {
            \is_array($value) => 'Literal',
            str_starts_with($value, '_:') => 'BlankNode',
            default => 'IRI',
        };
    }

    private static function number(string|array $value): ?float
    {
        return \is_array($value) && is_numeric($value[0]) ? (float) $value[0] : null;
    }

    /** Length in characters, without needing the mbstring extension. */
    private static function length(string|array $value): int
    {
        return \strlen((string) preg_replace('/[\x80-\xBF]+/', '', \is_array($value) ? $value[0] : $value));
    }

    private static function isIn(string|array $value, array $allowed): bool
    {
        $number = self::number($value);
        foreach ($allowed as $candidate) {
            $other = self::number($candidate);
            if ($number !== null && $other !== null ? abs($number - $other) < PHP_FLOAT_EPSILON : $candidate === $value) {
                return true;
            }
        }
        return false;
    }

    private function refuseUnknown(Graph $graph, string $node, array $known): void
    {
        foreach ($graph->predicates($node) as $predicate) {
            if (str_starts_with($predicate, self::SH) && !\in_array(substr($predicate, \strlen(self::SH)), $known, true)) {
                throw new ValidatorException("the shapes file uses a constraint this server does not know: <{$predicate}>");
            }
        }
    }
}
