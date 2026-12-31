<?php

declare(strict_types=1);

namespace Freedback\Validation;

use Freedback\JsonLd\InvalidAnnotation;

/**
 * The RDF meaning of a normalized annotation, for the SHACL shapes to judge.
 * A counterpart of `crates/protocol-lib/src/rdf.rs`: it describes, and leaves
 * every rule to the shapes.
 */
final class AnnotationGraph
{
    private const OA = 'http://www.w3.org/ns/oa#';
    private const DCTERMS = 'http://purl.org/dc/terms/';
    private const PREFIXES = ['freedback:' => 'https://freedback.net/ns#', 'schema:' => 'http://schema.org/'];

    /** @throws InvalidAnnotation if the target or the license is a malformed IRI */
    public static function of(array $annotation): Graph
    {
        $g = new Graph();
        $type = Graph::RDF . 'type';
        $g->add('_:ann', $type, self::OA . 'Annotation');
        $g->add('_:ann', self::OA . 'motivatedBy', self::OA . $annotation['motivation']);
        if (isset($annotation['created'])) {
            $g->add('_:ann', self::DCTERMS . 'created', [$annotation['created'], Graph::XSD . 'dateTime']);
        }
        if (isset($annotation['rights'])) {
            // Anything that is not an IRI becomes a string, which the shapes refuse.
            $rights = $annotation['rights'];
            $g->add('_:ann', self::DCTERMS . 'rights', Iri::looksAbsolute($rights) ? self::iri($rights) : [$rights, Graph::XSD . 'string']);
        }

        $target = $annotation['target'];
        if (\is_string($target)) {
            $g->add('_:ann', self::OA . 'hasTarget', self::iri($target));
        } else {
            // No shape looks inside a selector, so it is left out.
            $g->add('_:ann', self::OA . 'hasTarget', '_:target');
            $g->add('_:target', $type, self::OA . 'SpecificResource');
            $g->add('_:target', self::OA . 'hasSource', self::iri($target['source']));
        }

        foreach ($annotation['body'] as $i => $body) {
            $node = "_:body{$i}";
            $g->add('_:ann', self::OA . 'hasBody', $node);
            if ($body['type'] === 'TextualBody') {
                $g->add($node, $type, self::OA . 'TextualBody');
                $g->add($node, Graph::RDF . 'value', [$body['value'], Graph::XSD . 'string']);
                $g->add($node, self::OA . 'hasPurpose', self::OA . $body['purpose']);
                continue;
            }
            if ($body['type'] === 'SpecificResource') {
                self::addFacts($g, $node, $body['source']);
                continue;
            }
            foreach ($body['type'] as $class) {
                $g->add($node, $type, strtr($class, self::PREFIXES));
            }
            foreach (['ratingValue', 'worstRating', 'bestRating'] as $term) {
                $g->add($node, self::PREFIXES['schema:'] . $term, [
                    \sprintf('%.17G', $body["schema:{$term}"]),
                    Graph::XSD . 'double',
                ]);
            }
        }
        return $g;
    }

    /** An id that is not an IRI becomes a blank node, which the shapes refuse. */
    private static function addFacts(Graph $g, string $node, array $facts): void
    {
        $type = Graph::RDF . 'type';
        $schema = self::PREFIXES['schema:'];
        $string = Graph::XSD . 'string';
        $id = $facts['id'] ?? '';
        $source = Iri::looksAbsolute($id) ? self::iri($id) : "{$node}source";

        $g->add($node, $type, self::OA . 'SpecificResource');
        $g->add($node, self::OA . 'hasPurpose', self::OA . 'describing');
        $g->add($node, self::OA . 'hasSource', $source);
        $g->add($source, $type, "{$schema}Dataset");
        if (isset($facts['schema:temporalCoverage'])) {
            $g->add($source, "{$schema}temporalCoverage", [$facts['schema:temporalCoverage'], $string]);
        }
        foreach ($facts['schema:variableMeasured'] as $i => $fact) {
            $g->add($source, "{$schema}variableMeasured", "{$node}fact{$i}");
            $g->add("{$node}fact{$i}", $type, "{$schema}PropertyValue");
            foreach (['propertyID', 'value'] as $term) {
                $g->add("{$node}fact{$i}", $schema . $term, [$fact["schema:{$term}"], $string]);
            }
        }
    }

    private static function iri(string $s): string
    {
        return Iri::isAbsolute($s) ? $s : throw InvalidAnnotation::outOfBounds("not a valid absolute IRI: {$s}");
    }
}
