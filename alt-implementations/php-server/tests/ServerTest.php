<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Http\Server;
use Freedback\Storage\MySqlStore;
use Freedback\Validation\ShaclGateway;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end tests of the HTTP route logic via `Server::handle()` (plain
 * array in, plain array out — no real socket needed). Uses the real MySQL
 * store and the real SHACL sidecar, and reuses the signed annotations from
 * /spec/conformance-vectors/ as request bodies so these tests exercise the
 * exact same bytes the Rust reference implementation produced.
 */
final class ServerTest extends TestCase
{
    private Server $server;
    private PDO $pdo;

    protected function setUp(): void
    {
        $dsn = getenv('FREEDBACK_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;dbname=freedback_test;charset=utf8mb4';
        $user = getenv('FREEDBACK_TEST_MYSQL_USER') ?: 'root';
        $password = getenv('FREEDBACK_TEST_MYSQL_PASSWORD') ?: '';

        try {
            $store = MySqlStore::connect($dsn, $user, $password);
        } catch (\PDOException $e) {
            self::markTestSkipped('MySQL not reachable: ' . $e->getMessage());
        }

        $this->pdo = new PDO($dsn, $user, $password);
        $this->pdo->exec('DELETE FROM annotations');
        $this->pdo->exec('DELETE FROM tombstones');

        $sidecar = getenv('FREEDBACK_SHACL_SIDECAR')
            ?: dirname(__DIR__, 3) . '/target/debug/examples/shacl_sidecar';
        if (!is_file($sidecar)) {
            self::markTestSkipped("SHACL sidecar not built at {$sidecar}");
        }

        $this->server = new Server($store, new ShaclGateway($sidecar), 'http://test.local');
    }

    private function vector(string $case): array
    {
        $path = dirname(__DIR__, 3) . "/spec/conformance-vectors/{$case}.json";
        return json_decode(file_get_contents($path), true);
    }

    private function req(string $method, string $path, array $query = [], array $headers = [], string $body = ''): array
    {
        return ['method' => $method, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body];
    }

    public function testWellKnown(): void
    {
        $res = $this->server->handle($this->req('GET', '/.well-known/freedback'));
        self::assertSame(200, $res['status']);
        $body = json_decode($res['body'], true);
        self::assertSame('freedback/1', $body['protocol']);
        self::assertSame('https://freedback.net/profile/1', $body['conformsTo']);
    }

    public function testPostSelfSignedValidAnnotationSucceeds(): void
    {
        $vector = $this->vector('comment');
        $res = $this->server->handle($this->req(
            'POST',
            '/annotations/',
            body: json_encode($vector['annotation'])
        ));

        self::assertSame(201, $res['status']);
        self::assertArrayHasKey('Location', $res['headers']);
        $body = json_decode($res['body'], true);
        self::assertSame($vector['dedup_id'], basename((string) $body['id']));
    }

    public function testPostUnsignedWithoutBearerIsRejected(): void
    {
        $vector = $this->vector('comment');
        $ann = $vector['annotation'];
        unset($ann['signature']);

        $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($ann)));
        self::assertSame(401, $res['status']);
    }

    public function testPostTamperedSignatureIsRejected(): void
    {
        $vector = $this->vector('comment');
        $ann = $vector['annotation'];
        $ann['body'][0]['value'] = 'tampered after signing';

        $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($ann)));
        self::assertSame(401, $res['status']);
    }

    public function testPostInvalidAnnotationIsRejectedWithShaclReport(): void
    {
        $vector = $this->vector('invalid_scalar_rating_out_of_bounds');
        $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($vector['annotation'])));

        self::assertSame(422, $res['status']);
        $body = json_decode($res['body'], true);
        self::assertSame('SHACL validation failed', $body['error']);
        self::assertFalse($body['report']['conforms']);
        self::assertNotEmpty($body['report']['violations']);
    }

    public function testBatchPersistsValidItemsAndReportsFailedOnes(): void
    {
        $good = $this->vector('comment')['annotation'];
        $bad = $this->vector('invalid_textual_body_empty')['annotation'];

        $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode([$good, $bad])));

        self::assertSame(207, $res['status']);
        $body = json_decode($res['body'], true);
        self::assertSame(2, $body['total']);
        self::assertSame(1, $body['succeeded']);
        self::assertSame(1, $body['failed']);
        self::assertSame(201, $body['results'][0]['status']);
        self::assertSame(422, $body['results'][1]['status']);
    }

    public function testGetOneReturns404ThenTombstoneAfterDelete(): void
    {
        $missing = $this->server->handle($this->req('GET', '/annotations/does-not-exist'));
        self::assertSame(404, $missing['status']);

        $vector = $this->vector('comment');
        $this->server->handle($this->req('POST', '/annotations/', body: json_encode($vector['annotation'])));
        $id = $vector['dedup_id'];

        $found = $this->server->handle($this->req('GET', "/annotations/{$id}"));
        self::assertSame(200, $found['status']);

        $deleteDoc = $this->signedDeleteFor($id);
        $del = $this->server->handle($this->req('DELETE', "/annotations/{$id}", body: json_encode($deleteDoc)));
        self::assertSame(204, $del['status']);

        $gone = $this->server->handle($this->req('GET', "/annotations/{$id}"));
        self::assertSame(410, $gone['status']);

        // Idempotent re-delete.
        $redel = $this->server->handle($this->req('DELETE', "/annotations/{$id}", body: json_encode($deleteDoc)));
        self::assertSame(204, $redel['status']);
    }

    public function testDeleteByWrongKeyIsForbidden(): void
    {
        $vector = $this->vector('comment');
        $this->server->handle($this->req('POST', '/annotations/', body: json_encode($vector['annotation'])));
        $id = $vector['dedup_id'];

        // Sign the delete with the *other* fixed identity used by the "tag"
        // vector's... no: all vectors share one fixed identity. Simulate a
        // wrong key by corrupting the signature instead.
        $deleteDoc = $this->signedDeleteFor($id);
        $deleteDoc['signature']['sig'] = strrev($deleteDoc['signature']['sig']);

        $res = $this->server->handle($this->req('DELETE', "/annotations/{$id}", body: json_encode($deleteDoc)));
        self::assertSame(403, $res['status']);
    }

    public function testCollectionPaginationAndTarget(): void
    {
        // comment/tag/issue all target https://example.com/item/1 in the
        // generator (crates/protocol-lib/examples/gen_conformance_vectors.rs)
        // — reused as-is, since mutating `target` would invalidate the
        // signature these vectors carry.
        foreach (['comment', 'tag', 'issue'] as $case) {
            $ann = $this->vector($case)['annotation'];
            $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($ann)));
            self::assertSame(201, $res['status'], "setup POST for '{$case}' must succeed");
        }

        $res = $this->server->handle($this->req('GET', '/annotations/', ['target' => 'https://example.com/item/1', 'page_size' => '2']));
        self::assertSame(200, $res['status']);
        $body = json_decode($res['body'], true);
        self::assertSame(3, $body['partOf']['total']);
        self::assertCount(2, $body['items']);
        self::assertArrayHasKey('next', $body);
    }

    public function testSyncRequiresTarget(): void
    {
        $res = $this->server->handle($this->req('GET', '/sync'));
        self::assertSame(400, $res['status']);
    }

    /** Sign a well-formed DeleteRequest for $id using the same fixed
     *  identity the conformance-vector generator uses (frozen PEM, so this
     *  test doesn't need a live Rust process to produce a signature). */
    private function signedDeleteFor(string $id): array
    {
        $pem = <<<'PEM'
        -----BEGIN PRIVATE KEY-----
        MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgteFKBoEaBB6StTxD
        iw9/wc2ZKSc9Iub7f3Nxprxp9mGhRANCAASrHLYpLoNGBNJrc1r3HnmXb+SpyUwv
        I/f1o4/Wn+Rpfnq/KlHXy8+iR/KDEgnTnTTRhRLA7zb3u3ohtKpd3320
        -----END PRIVATE KEY-----
        PEM;
        $pubPem = <<<'PEM'
        -----BEGIN PUBLIC KEY-----
        MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEqxy2KS6DRgTSa3Na9x55l2/kqclM
        LyP39aOP1p/kaX56vypR18vPokfygxIJ05000YUSwO8297t6IbSqXd99tA==
        -----END PUBLIC KEY-----
        PEM;

        $doc = ['type' => 'Delete', 'annotation' => $id, 'created' => '2026-07-05T12:00:00Z'];
        $bytes = \Freedback\Canonical\Jcs::canonicalize($doc);
        $sig = \Freedback\Crypto\Es256::sign($pem, $bytes);
        $doc['signature'] = ['alg' => 'ES256', 'kid' => $pubPem, 'sig' => $sig];
        return $doc;
    }
}
