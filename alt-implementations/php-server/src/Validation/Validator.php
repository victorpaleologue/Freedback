<?php

declare(strict_types=1);

namespace Freedback\Validation;

use Freedback\JsonLd\ForeignContext;
use Freedback\JsonLd\InvalidAnnotation;
use Freedback\JsonLd\Normalizer;

/**
 * Normalizes submitted annotations and validates them against the SHACL shapes,
 * giving the same verdicts as the Rust server.
 */
final class Validator
{
    private ?Shapes $shapes = null;

    /** @param string $ontologyDir where shapes.ttl and context.jsonld are; read on first use */
    public function __construct(private readonly string $ontologyDir)
    {
    }

    /** The validator for this copy of the server: an installed package, or the repository. */
    public static function default(): self
    {
        $root = \dirname(__DIR__, 2);
        return new self(is_dir("{$root}/ontology") ? "{$root}/ontology" : \dirname($root, 2) . '/ontology');
    }

    /**
     * @param mixed $doc one annotation, decoded with JSON objects as stdClass
     * @return array `annotation` (normalized), `conforms` and `violations`; or
     *   `error`, with `annotation` too if it could at least be read as one
     * @throws ValidatorException if this server is not able to validate
     */
    public function check(mixed $doc): array
    {
        $this->shapes ??= $this->loadShapes();
        try {
            $annotation = $this->normalize($doc);
        } catch (InvalidAnnotation $e) {
            return ['error' => 'invalid annotation: ' . $e->getMessage()];
        }
        if ($annotation['body'] === []) {
            return ['annotation' => $annotation, 'error' => 'protocol: missing required field: body'];
        }
        try {
            $violations = $this->shapes->violations(AnnotationGraph::of($annotation));
        } catch (InvalidAnnotation $e) {
            return ['annotation' => $annotation, 'error' => 'protocol: ' . $e->getMessage()];
        }
        return ['annotation' => $annotation, 'conforms' => $violations === [], 'violations' => $violations];
    }

    private function loadShapes(): Shapes
    {
        foreach (['shapes.ttl', 'context.jsonld', 'vendor/anno.jsonld', 'vendor/schema-rating.jsonld'] as $file) {
            if (!is_file("{$this->ontologyDir}/{$file}")) {
                throw new ValidatorException("{$this->ontologyDir}/{$file} is missing: upload the whole package again");
            }
        }
        return new Shapes((string) file_get_contents("{$this->ontologyDir}/shapes.ttl"));
    }

    private function normalize(mixed $doc): array
    {
        try {
            return Normalizer::normalize($doc);
        } catch (InvalidAnnotation $e) {
            if (!$doc instanceof \stdClass) {
                throw $e;
            }
        }
        try {
            return Normalizer::normalize((new ForeignContext($this->ontologyDir))->compact($doc));
        } catch (InvalidAnnotation $full) {
            throw new InvalidAnnotation("{$e->getMessage()} (full compaction also failed: {$full->getMessage()})");
        }
    }
}
