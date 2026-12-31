<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Canonical\Jcs;
use Freedback\Validation\Shapes;
use Freedback\Validation\Validator;
use Freedback\Validation\ValidatorException;
use PHPUnit\Framework\TestCase;

/**
 * Normalization and validation must give the verdicts recorded from the Rust
 * reference in /spec/conformance-vectors/ingest/. If this fails, this port is
 * wrong, not the vectors.
 */
final class IngestVectorsTest extends TestCase
{
    public function testVerdictsMatchTheReference(): void
    {
        $file = dirname(__DIR__, 3) . '/spec/conformance-vectors/ingest/cases.json';
        $cases = json_decode(file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(500, \count($cases));

        $validator = Validator::default();
        foreach ($cases as $case) {
            self::assertSame(
                self::comparable(json_decode(json_encode($case->verdict), true)),
                self::comparable($validator->check($case->input)),
                "case '{$case->case}'"
            );
        }
    }

    /** Everything but the wording of errors, and with numbers in one notation. */
    private static function comparable(array $verdict): array
    {
        return [
            'error' => isset($verdict['error']),
            'annotation' => isset($verdict['annotation']) ? Jcs::canonicalize($verdict['annotation']) : null,
            'conforms' => $verdict['conforms'] ?? null,
            'violations' => $verdict['violations'] ?? null,
        ];
    }

    /** The rules come from the shapes file, not from the code. */
    public function testChangingTheShapesChangesTheVerdict(): void
    {
        $dir = dirname(__DIR__, 3) . '/ontology';
        $copy = sys_get_temp_dir() . '/freedback-' . bin2hex(random_bytes(6));
        mkdir("{$copy}/vendor", recursive: true);
        foreach (['context.jsonld', 'vendor/anno.jsonld', 'vendor/schema-rating.jsonld'] as $file) {
            copy("{$dir}/{$file}", "{$copy}/{$file}");
        }
        $shapes = str_replace('sh:maxInclusive 5 ;', 'sh:maxInclusive 9 ;', file_get_contents("{$dir}/shapes.ttl"), $count);
        self::assertSame(1, $count);
        file_put_contents("{$copy}/shapes.ttl", $shapes);

        $doc = (object) [
            'type' => 'Annotation',
            'motivation' => 'assessing',
            'target' => 'https://example.com/',
            'body' => (object) ['type' => 'StarRating', 'ratingValue' => 8],
        ];
        self::assertFalse(Validator::default()->check($doc)['conforms']);
        self::assertTrue((new Validator($copy))->check($doc)['conforms']);

        array_map('unlink', [...glob("{$copy}/*.*"), ...glob("{$copy}/vendor/*")]);
        rmdir("{$copy}/vendor");
        rmdir($copy);
    }

    /** @return list<array{0:string}> */
    public static function unsupportedConstraints(): array
    {
        return [['sh:pattern "x"'], ['sh:minCount 1 ; sh:or ()'], ["sh:minCount '1'"]];
    }

    /** @dataProvider unsupportedConstraints */
    public function testShapesItCannotHonourAreRefused(string $constraint): void
    {
        $this->expectException(ValidatorException::class);
        new Shapes("@prefix sh: <http://www.w3.org/ns/shacl#> .
            <urn:shape> a sh:NodeShape ; sh:targetClass <urn:c> ; sh:property [ sh:path <urn:p> ; {$constraint} ] .");
    }
}
