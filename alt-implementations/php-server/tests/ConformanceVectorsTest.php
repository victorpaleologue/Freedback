<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Canonical\DedupId;
use Freedback\Canonical\Jcs;
use Freedback\Identity\Issuer;
use Freedback\Identity\Verifier;
use PHPUnit\Framework\TestCase;

/**
 * Replays every vector in /spec/conformance-vectors/ against this PHP
 * implementation's canonicalizer, dedup_id, and signature verification —
 * the golden-fixture requirement from CLAUDE.md's "Alternate
 * implementations" section. These vectors are generated from the Rust
 * reference implementation (never hand-derived); if this test fails, this
 * PHP port is wrong, not the vectors.
 */
final class ConformanceVectorsTest extends TestCase
{
    private static function vectorsDir(): string
    {
        return __DIR__ . '/../../../spec/conformance-vectors';
    }

    /** @return list<array{0:string,1:array}> */
    public static function annotationVectorProvider(): array
    {
        $cases = [];
        foreach (glob(self::vectorsDir() . '/*.json') ?: [] as $path) {
            $name = basename($path, '.json');
            if ($name === 'delete') {
                continue;
            }
            $cases[$name] = [$name, json_decode(file_get_contents($path), true)];
        }
        return $cases;
    }

    /** @dataProvider annotationVectorProvider */
    public function testCanonicalBytesMatch(string $case, array $vector): void
    {
        $withoutIdAndSig = $vector['annotation'];
        unset($withoutIdAndSig['id'], $withoutIdAndSig['signature']);

        self::assertSame(
            $vector['canonical_bytes_utf8'],
            Jcs::canonicalize($withoutIdAndSig),
            "canonical bytes mismatch for case '{$case}'"
        );
    }

    /** @dataProvider annotationVectorProvider */
    public function testDedupIdMatches(string $case, array $vector): void
    {
        self::assertSame(
            $vector['dedup_id'],
            DedupId::compute($vector['annotation']),
            "dedup_id mismatch for case '{$case}'"
        );
    }

    /** @dataProvider annotationVectorProvider */
    public function testSignatureVerifies(string $case, array $vector): void
    {
        self::assertTrue(
            Verifier::verifyAnnotation($vector['annotation']),
            "signature should verify for case '{$case}'"
        );
    }

    /** @dataProvider annotationVectorProvider */
    public function testIssuerIdMatchesCreator(string $case, array $vector): void
    {
        $creatorId = $vector['annotation']['creator']['id'] ?? null;
        if ($creatorId === null) {
            self::markTestSkipped("case '{$case}' has no creator");
        }
        self::assertSame(
            $creatorId,
            Issuer::idFromPem($vector['annotation']['signature']['kid']),
            "issuer id derived from kid should match creator.id for case '{$case}'"
        );
    }

    public function testDeleteDocumentCanonicalBytesAndSignature(): void
    {
        $path = self::vectorsDir() . '/delete.json';
        $vector = json_decode(file_get_contents($path), true);

        $withoutSig = $vector['document'];
        unset($withoutSig['signature']);

        self::assertSame($vector['canonical_bytes_utf8'], Jcs::canonicalize($withoutSig));

        $issuer = Verifier::verifyDelete($vector['document']);
        self::assertNotNull($issuer, 'delete document signature should verify');
        self::assertSame(
            Issuer::idFromPem($vector['document']['signature']['kid']),
            $issuer
        );
    }
}
