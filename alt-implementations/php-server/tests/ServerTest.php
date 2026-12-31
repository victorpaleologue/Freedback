<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Client\Author;
use Freedback\Http\Server;
use Freedback\Storage\MySqlStore;
use Freedback\Validation\Validator;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end tests of the HTTP route logic via `Server::handle()` (plain
 * array in, plain array out — no real socket needed). Uses the real MySQL
 * store and the real SHACL validator, and reuses the signed annotations from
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

        $this->server = new Server($store, Validator::default(), 'http://test.local');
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
        $manifest = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
        self::assertSame($manifest['version'], $body['version']);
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

    public function testDeleteByAnotherAuthorIsForbidden(): void
    {
        $id = $this->publish($this->vector('comment')['annotation']);

        $res = $this->server->handle($this->req('DELETE', "/annotations/{$id}", body: json_encode((new Author())->delete($id))));
        self::assertSame(403, $res['status']);
        self::assertSame(200, $this->server->handle($this->req('GET', "/annotations/{$id}"))['status']);
    }

    public function testClaimingAnotherCreatorIsForbidden(): void
    {
        $forged = (new Author())->sign((new Author())->rating('https://example.com/', 1));
        $single = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($forged)));
        self::assertSame(403, $single['status']);
        $batch = $this->server->handle($this->req('POST', '/annotations/', body: json_encode([$forged])));
        self::assertSame(403, json_decode($batch['body'], true)['results'][0]['status']);

        unset($forged['creator']);
        $this->publish((new Author())->sign($forged)); // anonymous claims nothing
    }

    public function testErasureProofKeepsNoExtraContent(): void
    {
        $author = new Author();
        $id = $this->publish($author->comment('https://example.com/', 'secret'));

        $doc = $author->delete($id) + ['note' => 'secret'];
        self::assertSame(204, $this->server->handle($this->req('DELETE', "/annotations/{$id}", body: json_encode($doc)))['status']);
        self::assertStringNotContainsString('secret', $this->server->handle($this->req('GET', '/tombstones'))['body']);
    }

    public function testEquivalentSerializationsShareOneId(): void
    {
        $vector = $this->vector('star_rating');
        $variant = ['motivation' => 'oa:assessing', 'body' => $vector['annotation']['body'][0], 'junk' => 1] + $vector['annotation'];

        self::assertSame($vector['dedup_id'], $this->publish($variant));
        self::assertStringNotContainsString('junk', $this->server->handle($this->req('GET', '/annotations/'))['body']);
    }

    public function testTargetsAreCaseSensitive(): void
    {
        $this->publish((new Author())->rating('https://example.com/A', 4));
        $res = $this->server->handle($this->req('GET', '/annotations/', ['target' => 'https://example.com/a']));
        self::assertSame(0, json_decode($res['body'], true)['partOf']['total']);
    }

    public function testBrokenValidatorIsNotBlamedOnTheClient(): void
    {
        $store = (new \ReflectionProperty($this->server, 'store'))->getValue($this->server);
        $server = new Server($store, new Validator('/nonexistent'), 'http://test.local');
        $previous = ini_set('error_log', '/dev/null');
        $res = $server->handle($this->req('POST', '/annotations/', body: json_encode($this->vector('comment')['annotation'])));
        ini_set('error_log', (string) $previous);
        self::assertSame(503, $res['status']);
    }

    public function testBadRequestsGetClientErrors(): void
    {
        $cases = [
            [400, $this->req('POST', '/annotations/', body: '')],
            [400, $this->req('POST', '/annotations/', body: '{')],
            [400, $this->req('POST', '/annotations/', body: '[]')],
            [400, $this->req('POST', '/annotations/', body: '{}')],
            [400, $this->req('POST', '/annotations/', body: '3')],
            [413, $this->req('POST', '/annotations/', body: str_repeat(' ', 2 * 1024 * 1024 + 1))],
            [400, $this->req('POST', '/annotations/', body: json_encode((new Author())->rating('https://example.com/' . str_repeat('a', 2048), 3)))],
            [400, $this->req('POST', '/annotations/by-id', body: '3')],
            [400, $this->req('GET', '/annotations/', ['page' => 'x'])],
            [200, $this->req('GET', '/annotations/', ['page' => (string) PHP_INT_MAX])],
            [406, $this->req('GET', '/annotations/', headers: ['accept' => 'text/html'])],
            [405, $this->req('PUT', '/annotations/')],
            [404, $this->req('GET', '/nope')],
        ];
        foreach ($cases as $i => [$status, $req]) {
            self::assertSame($status, $this->server->handle($req)['status'], "case {$i}");
        }
    }

    public function testPrivateServerNeedsTheRightKey(): void
    {
        $store = (new \ReflectionProperty($this->server, 'store'))->getValue($this->server);
        $server = new Server($store, Validator::default(), 'http://test.local', appKeys: ['a' => 'app-key'], readKeys: ['r' => 'read-key']);
        $author = new Author();
        $ann = $author->comment('https://example.com/', 'private');
        $id = \Freedback\Canonical\DedupId::compute($ann);
        $status = fn (string $method, string $path, string $key, string $body = ''): int => $server->handle(
            $this->req($method, $path, ['target' => 'x'], $key === '' ? [] : ['freedback-key' => $key], $body)
        )['status'];

        foreach (['', 'read-key', 'app-keyX', 'app-ke'] as $key) {
            self::assertSame(401, $status('POST', '/annotations/', $key, json_encode($ann)), $key);
        }
        self::assertSame(201, $status('POST', '/annotations/', 'app-key', json_encode($ann)));
        unset($ann['signature']);
        self::assertSame(401, $status('POST', '/annotations/', 'app-key', json_encode($ann)), 'still needs a signature');

        foreach (['GET /annotations/', 'HEAD /annotations/', "GET /annotations/{$id}", 'POST /annotations/by-id', 'GET /tombstones', 'GET /sync', 'GET /nope', 'PUT /annotations/'] as $route) {
            [$method, $path] = explode(' ', $route);
            self::assertSame(401, $status($method, $path, ''), $route);
            self::assertSame(401, $status($method, $path, 'app-key'), $route);
            self::assertNotSame(401, $status($method, $path, 'read-key'), $route);
        }
        $page = $server->handle($this->req('GET', '/annotations/', headers: ['freedback-key' => 'read-key']));
        self::assertSame('private, no-cache', $page['headers']['Cache-Control']);

        $wellKnown = $server->handle($this->req('GET', '/.well-known/freedback'));
        self::assertSame(['publish', 'read'], json_decode($wellKnown['body'], true)['keyRequired']);
        self::assertSame(204, $status('OPTIONS', '/annotations/', ''));
        self::assertSame(204, $status('DELETE', "/annotations/{$id}", '', json_encode($author->delete($id))), 'erasure needs no key');
    }

    private function publish(array $annotation): string
    {
        $res = $this->server->handle($this->req('POST', '/annotations/', body: json_encode($annotation)));
        self::assertSame(201, $res['status'], $res['body']);
        return basename(json_decode($res['body'], true)['id']);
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
