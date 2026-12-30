<?php

declare(strict_types=1);

namespace Freedback\Http;

use Freedback\Canonical\DedupId;
use Freedback\Identity\Verifier;
use Freedback\Model\Annotation;
use Freedback\Model\Context;
use Freedback\Storage\MySqlStore;
use Freedback\Storage\TombstonedException;
use Freedback\Validation\ShaclGateway;

/**
 * A certified, non-reference feedback-server equivalent (CLAUDE.md
 * "Alternate implementations"): publish/serve/sync/erase, no WebSocket,
 * batch-friendly. Deliberately out of scope for this PHP port: `/submit/
 * {jwt}` and `/submit/mangrove/{jwt}` (export/interop profiles, not core
 * Freedback semantics) and `/negentropy` (additive set-reconciliation, not
 * needed for a minimal PHP-host deployment). See README.md "Status".
 *
 * `handle()` takes a plain array describing the request and returns a plain
 * array describing the response — no PHP superglobals, no direct I/O — so
 * the whole server is testable without a running HTTP stack. `public/
 * index.php` is the thin adapter to real superglobals/`php://input`.
 */
final class Server
{
    /** @param array<string,array{0:string,1:string}> $oauthTokens token => [app_id, user_id] */
    public function __construct(
        private readonly MySqlStore $store,
        private readonly ShaclGateway $shacl,
        private readonly string $baseUrl,
        private readonly array $oauthTokens = [],
        private readonly int $defaultPageSize = 50,
        private readonly int $cacheMaxAge = 30,
    ) {
    }

    /**
     * @param array{method:string, path:string, query:array<string,string>, headers:array<string,string>, body:string} $req
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function handle(array $req): array
    {
        $method = strtoupper($req['method']);
        $path = rtrim($req['path'], '/') === '' ? '/' : $req['path'];

        return match (true) {
            $path === '/.well-known/freedback' && $method === 'GET' => $this->wellKnown(),
            $path === '/annotations/' && $method === 'POST' => $this->postAnnotations($req),
            $path === '/annotations/' && $method === 'GET' => $this->getCollection($req),
            $path === '/annotations/' && $method === 'OPTIONS' => $this->optionsCollection(),
            $path === '/annotations/by-id' && $method === 'POST' => $this->postById($req),
            $path === '/tombstones' && $method === 'GET' => $this->getTombstones($req),
            $path === '/sync' && $method === 'GET' => $this->getSync($req),
            preg_match('#^/annotations/([^/]+)$#', $path, $m) === 1 => $this->itemRoute($method, $m[1], $req),
            default => $this->error(404, 'not found'),
        };
    }

    // --- routes -------------------------------------------------------

    private function wellKnown(): array
    {
        $body = [
            'version' => '0.1.0',
            'protocol' => 'freedback/1',
            'formats' => ['application/ld+json'],
            'capabilities' => ['wap-container', 'sync-cursor', 'jws-identity', 'oauth-identity', 'erasure'],
            'conformsTo' => Context::PROFILE_URL,
            'links' => [
                ['rel' => 'self', 'href' => "{$this->baseUrl}/.well-known/freedback"],
                ['rel' => 'http://www.w3.org/ns/oa#annotationService', 'href' => "{$this->baseUrl}/annotations/"],
            ],
        ];
        return $this->json(200, $body);
    }

    private function postAnnotations(array $req): array
    {
        $decoded = json_decode($req['body'], true);
        if ($decoded === null && trim($req['body']) !== 'null') {
            return $this->error(400, 'invalid JSON body');
        }

        $bearer = $this->bearerToken($req['headers']);
        $oauth = null;
        if ($bearer !== null) {
            if (!isset($this->oauthTokens[$bearer])) {
                return $this->error(401, 'invalid bearer token');
            }
            $oauth = $this->oauthTokens[$bearer];
        }

        if (is_array($decoded) && array_is_list($decoded)) {
            return $this->postBatch($decoded, $oauth);
        }
        if (is_array($decoded) && $decoded !== []) {
            return $this->postSingle($decoded, $oauth);
        }
        return $this->error(400, 'empty submission');
    }

    private function postSingle(array $ann, ?array $oauth): array
    {
        if ($oauth === null) {
            if (!isset($ann['signature'])) {
                return $this->error(401, 'no bearer token and annotation is unsigned');
            }
            if (!Verifier::verifyAnnotation($ann)) {
                return $this->error(401, 'signature verification failed');
            }
        }

        $result = $this->ingestOne($ann, $oauth);
        if (!$result['ok']) {
            return $this->ingestErrorResponse($result);
        }

        return $this->json(201, $result['annotation'], ['Location' => $result['annotation']['id']]);
    }

    private function postBatch(array $items, ?array $oauth): array
    {
        if ($items === []) {
            return $this->error(400, 'empty submission');
        }

        $results = [];
        $succeeded = 0;
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                $results[] = ['index' => $i, 'status' => 400, 'error' => 'item is not a JSON object'];
                continue;
            }

            // ADR 0018 "persist-valid-items": with no bearer, each item is
            // authorized independently by its own signature, so one bad
            // signature only fails that item, not the whole batch.
            if ($oauth === null) {
                if (!isset($item['signature'])) {
                    $results[] = ['index' => $i, 'status' => 401, 'error' => 'no bearer token and annotation is unsigned'];
                    continue;
                }
                if (!Verifier::verifyAnnotation($item)) {
                    $results[] = ['index' => $i, 'status' => 401, 'error' => 'signature verification failed'];
                    continue;
                }
            }

            $result = $this->ingestOne($item, $oauth);
            if (!$result['ok']) {
                $entry = ['index' => $i, 'status' => $result['status'], 'error' => $result['error']];
                if (isset($result['report'])) {
                    $entry['report'] = $result['report'];
                }
                $results[] = $entry;
                continue;
            }

            $results[] = ['index' => $i, 'status' => 201, 'id' => $result['annotation']['id']];
            $succeeded++;
        }

        $body = [
            '@context' => 'https://freedback.net/ns/batch/1',
            'type' => 'BatchResult',
            'total' => count($items),
            'succeeded' => $succeeded,
            'failed' => count($items) - $succeeded,
            'results' => $results,
        ];
        return $this->json(207, $body);
    }

    /**
     * @param array<string,array{0:string,1:string}>|array{0:string,1:string}|null $oauth
     * @return array{ok:true, annotation:array}|array{ok:false, status:int, error:string, report?:array}
     */
    private function ingestOne(array $ann, ?array $oauth): array
    {
        if ($oauth !== null && !isset($ann['creator'])) {
            [$appId, $userId] = $oauth;
            $ann['creator'] = ['id' => "urn:freedback:oauth:{$appId}:{$userId}"];
        }

        $violations = Annotation::structuralCheck($ann);
        if ($violations !== []) {
            return ['ok' => false, 'status' => 400, 'error' => implode('; ', $violations)];
        }

        $shacl = $this->shacl->validate($ann);
        if (!$shacl['conforms']) {
            return [
                'ok' => false,
                'status' => 422,
                'error' => 'SHACL validation failed',
                'report' => ['conforms' => false, 'violations' => $shacl['violations']],
            ];
        }

        $id = DedupId::compute($ann);
        $target = Annotation::targetSource($ann);
        $issuer = Annotation::creatorId($ann) ?? "anon:{$id}";
        $iat = Annotation::iatOf($ann);

        $toStore = $ann;
        unset($toStore['id']);

        try {
            $this->store->put($id, $target, $issuer, $iat, $toStore);
        } catch (TombstonedException) {
            return ['ok' => false, 'status' => 410, 'error' => "annotation {$id} was deleted"];
        }

        return ['ok' => true, 'annotation' => $this->restamp($toStore, $id)];
    }

    private function ingestErrorResponse(array $result): array
    {
        $body = ['error' => $result['error']];
        if (isset($result['report'])) {
            $body['conformsTo'] = Context::PROFILE_URL;
            $body['report'] = $result['report'];
        }
        return $this->json($result['status'], $body);
    }

    private function getCollection(array $req): array
    {
        $target = $req['query']['target'] ?? null;
        $page = max(0, (int) ($req['query']['page'] ?? 0));
        $pageSize = isset($req['query']['page_size']) ? max(0, (int) $req['query']['page_size']) : $this->defaultPageSize;

        $result = $this->store->query($target, $page, $pageSize);
        $items = array_map(fn (array $r) => $this->restamp($r['annotation'], $r['dedup_id']), $result['items']);
        $total = $result['total'];

        $collectionUrl = $this->collectionUrl($target);
        $lastPage = ($total === 0 || $pageSize === 0) ? 0 : (int) ceil($total / $pageSize) - 1;
        $startIndex = $page * $pageSize;

        $body = [
            '@context' => 'http://www.w3.org/ns/anno.jsonld',
            'id' => $this->pageUrl($target, $page),
            'type' => 'AnnotationPage',
            'partOf' => [
                'id' => $collectionUrl,
                'type' => 'AnnotationCollection',
                'total' => $total,
                'first' => $this->pageUrl($target, 0),
                'last' => $this->pageUrl($target, $lastPage),
            ],
            'startIndex' => $startIndex,
            'items' => $items,
        ];
        if ($pageSize > 0 && $startIndex + count($items) < $total) {
            $body['next'] = $this->pageUrl($target, $page + 1);
        }
        if ($page > 0) {
            $body['prev'] = $this->pageUrl($target, $page - 1);
        }

        $etag = 'W/"' . hash('xxh128', (string) json_encode([$total, array_column($items, 'id')])) . '"';
        $lastModified = $this->latestIat($result['items']);

        $headers = [
            'Content-Type' => 'application/ld+json; profile="http://www.w3.org/ns/anno.jsonld"',
            'Cache-Control' => "max-age={$this->cacheMaxAge}",
            'ETag' => $etag,
            'Allow' => 'GET, HEAD, POST, OPTIONS',
        ];
        if ($lastModified !== null) {
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified) . ' GMT';
        }

        $ifNoneMatch = $req['headers']['if-none-match'] ?? null;
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) {
            return ['status' => 304, 'headers' => $headers, 'body' => ''];
        }

        return $this->json(200, $body, $headers);
    }

    private function optionsCollection(): array
    {
        return [
            'status' => 204,
            'headers' => ['Allow' => 'GET, HEAD, POST, OPTIONS', 'Accept-Post' => 'application/ld+json, application/json'],
            'body' => '',
        ];
    }

    private function postById(array $req): array
    {
        $decoded = json_decode($req['body'], true);
        $ids = $decoded['ids'] ?? null;
        if (!is_array($ids)) {
            return $this->error(400, 'body must be {"ids": [...]}');
        }

        $items = [];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                continue;
            }
            $ann = $this->store->get($id);
            if ($ann !== null) {
                $items[] = $this->restamp($ann, $id);
            }
        }
        return $this->json(200, $items);
    }

    private function itemRoute(string $method, string $id, array $req): array
    {
        return match ($method) {
            'GET' => $this->getOne($id),
            'DELETE' => $this->deleteOne($id, $req),
            'OPTIONS' => ['status' => 204, 'headers' => ['Allow' => 'GET, HEAD, DELETE, OPTIONS'], 'body' => ''],
            default => $this->error(405, 'method not allowed'),
        };
    }

    private function getOne(string $id): array
    {
        $ann = $this->store->get($id);
        if ($ann === null) {
            if ($this->store->isTombstoned($id)) {
                return $this->error(410, 'annotation was deleted');
            }
            return $this->error(404, 'annotation not found');
        }
        return $this->json(200, $this->restamp($ann, $id), ['Allow' => 'GET, HEAD, DELETE, OPTIONS']);
    }

    private function deleteOne(string $id, array $req): array
    {
        $doc = json_decode($req['body'], true);
        if (!is_array($doc) || ($doc['type'] ?? null) !== 'Delete' || ($doc['annotation'] ?? null) !== $id) {
            return $this->error(400, 'delete document must be {"type":"Delete","annotation":"<id>",...} matching the path id');
        }

        $ann = $this->store->get($id);
        if ($ann === null) {
            if ($this->store->isTombstoned($id)) {
                // Idempotent: re-deleting an already-erased id succeeds silently.
                return ['status' => 204, 'headers' => [], 'body' => ''];
            }
            return $this->error(404, 'annotation not found');
        }

        $bearer = $this->bearerToken($req['headers']);
        if ($bearer !== null) {
            if (!isset($this->oauthTokens[$bearer])) {
                return $this->error(401, 'invalid bearer token');
            }
            [$appId, $userId] = $this->oauthTokens[$bearer];
            $derived = "urn:freedback:oauth:{$appId}:{$userId}";
            if (Annotation::creatorId($ann) !== $derived) {
                return $this->error(403, "the delete key is not the annotation's creator");
            }
        } else {
            if (!isset($doc['signature'])) {
                return $this->error(401, 'no bearer token and the delete document is unsigned');
            }
            $issuer = Verifier::verifyDelete($doc);
            if ($issuer === null) {
                return $this->error(403, 'delete signature verification failed');
            }
            $sameCreator = $issuer === Annotation::creatorId($ann);
            $sameKey = ($doc['signature']['kid'] ?? null) === ($ann['signature']['kid'] ?? null);
            if (!$sameCreator && !$sameKey) {
                return $this->error(403, "the delete key is not the annotation's creator");
            }
        }

        $this->store->delete($id, time(), $doc);
        return ['status' => 204, 'headers' => ['Allow' => 'GET, HEAD, DELETE, OPTIONS'], 'body' => ''];
    }

    private function getTombstones(array $req): array
    {
        $gt = isset($req['query']['gt_deleted_at']) ? (int) $req['query']['gt_deleted_at'] : PHP_INT_MIN;
        return $this->json(200, $this->store->tombstones($gt));
    }

    private function getSync(array $req): array
    {
        $target = $req['query']['target'] ?? null;
        if ($target === null) {
            return $this->error(400, 'target is required');
        }
        $gtIat = isset($req['query']['gt_iat']) ? (int) $req['query']['gt_iat'] : 0;
        $latestEditsOnly = !isset($req['query']['latest_edits_only']) || !in_array(
            $req['query']['latest_edits_only'],
            ['0', 'false'],
            true
        );

        $rows = $this->store->sync($target, $gtIat, $latestEditsOnly);
        $items = array_map(fn (array $r) => $this->restamp($r['annotation'], $r['dedup_id']), $rows);
        return $this->json(200, $items);
    }

    // --- helpers --------------------------------------------------------

    private function restamp(array $annotation, string $dedupId): array
    {
        $annotation['id'] = "{$this->baseUrl}/annotations/{$dedupId}";
        return $annotation;
    }

    private function bearerToken(array $headers): ?string
    {
        $auth = $headers['authorization'] ?? null;
        if ($auth === null || !str_starts_with($auth, 'Bearer ')) {
            return null;
        }
        return substr($auth, strlen('Bearer '));
    }

    private function collectionUrl(?string $target): string
    {
        $url = "{$this->baseUrl}/annotations/";
        return $target !== null ? $url . '?target=' . rawurlencode($target) : $url;
    }

    private function pageUrl(?string $target, int $page): string
    {
        $url = $this->collectionUrl($target);
        $sep = $target !== null ? '&' : '?';
        return "{$url}{$sep}page={$page}";
    }

    /** @param list<array{dedup_id:string, annotation:array}> $items */
    private function latestIat(array $items): ?int
    {
        $max = null;
        foreach ($items as $item) {
            $iat = Annotation::iatOf($item['annotation']);
            if ($max === null || $iat > $max) {
                $max = $iat;
            }
        }
        return $max;
    }

    private function error(int $status, string $message): array
    {
        return $this->json($status, ['error' => $message]);
    }

    private function json(int $status, mixed $body, array $headers = []): array
    {
        $headers += ['Content-Type' => 'application/json'];
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }
}
