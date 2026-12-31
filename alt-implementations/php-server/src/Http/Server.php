<?php

declare(strict_types=1);

namespace Freedback\Http;

use Freedback\Canonical\DedupId;
use Freedback\Identity\Verifier;
use Freedback\Model\Annotation;
use Freedback\Model\Context;
use Freedback\Storage\MySqlStore;
use Freedback\Storage\TombstonedException;
use Freedback\Validation\Validator;
use Freedback\Validation\ValidatorException;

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
    public const VERSION = '0.4.0';

    /** Same cap as the Rust server (axum's default body limit). */
    private const MAX_BODY_BYTES = 2 * 1024 * 1024;

    /** Column widths in schema/schema.sql. */
    private const MAX_TARGET_BYTES = 2048;
    private const MAX_ISSUER_BYTES = 512;

    private const CONTAINER_ALLOW = 'GET, HEAD, POST, OPTIONS';
    private const ITEM_ALLOW = 'GET, HEAD, DELETE, OPTIONS';

    /**
     * @param array<string,array{0:string,1:string}> $oauthTokens token => [app_id, user_id]
     * @param array<string> $appKeys if any, publishing needs one of them
     * @param array<string> $readKeys if any, reading needs one of them
     */
    public function __construct(
        private readonly MySqlStore $store,
        private readonly Validator $validator,
        private readonly string $baseUrl,
        private readonly array $oauthTokens = [],
        private readonly int $defaultPageSize = 50,
        private readonly int $cacheMaxAge = 30,
        private readonly bool $corsAllowAll = false,
        private readonly ?string $defaultLicense = null,
        private readonly array $appKeys = [],
        private readonly array $readKeys = [],
    ) {
    }

    /**
     * @param array{method:string, path:string, query:array<string,string>, headers:array<string,string>, body:string} $req
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function handle(array $req): array
    {
        $method = strtoupper($req['method']);
        try {
            $access = $this->accessNeeded($method, $req['path']);
            $this->requireKey($access, $req['headers']['freedback-key'] ?? '');
            $res = $this->route($method === 'HEAD' ? 'GET' : $method, $req);
            if ($access !== null && $this->readKeys !== []) {
                // A shared cache must never hand this to someone without the key.
                $res['headers']['Cache-Control'] = 'private, no-cache';
            }
        } catch (HttpError $e) {
            $res = $this->json($e->status, ['error' => $e->getMessage()]);
        } catch (ValidatorException $e) {
            // Our fault, not the author's: never report it as an invalid annotation.
            error_log('freedback: ' . $e->getMessage());
            $res = $this->json(503, ['error' => 'validation is unavailable on this server']);
        }

        if ($method === 'HEAD') {
            $res['body'] = '';
        }
        if ($this->corsAllowAll) {
            $res['headers'] += [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Expose-Headers' => 'ETag, Last-Modified, Link',
            ];
            if ($method === 'OPTIONS') {
                $res['headers'] += [
                    'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Accept, Freedback-Key',
                ];
            }
        }
        return $res;
    }

    /**
     * What a request asks for: 'publish', 'read', or null if it is open to all
     * (ADR 0027). Anything unrecognized counts as reading, so that a route added
     * later is closed until someone decides otherwise.
     */
    private function accessNeeded(string $method, string $path): ?string
    {
        return match (true) {
            $method === 'OPTIONS' => null,
            $method === 'DELETE' => null, // the author's signature is the proof
            \in_array($path, ['', '/', '/.well-known/freedback'], true) => null,
            $method === 'POST' && $path === '/annotations/' => 'publish',
            default => 'read',
        };
    }

    private function requireKey(?string $access, string $sent): void
    {
        $keys = match ($access) {
            'publish' => $this->appKeys,
            'read' => $this->readKeys,
            null => [],
        };
        if ($keys === []) {
            return;
        }
        $known = false;
        foreach ($keys as $key) {
            $known = hash_equals($key, $sent) || $known;
        }
        if (!$known) {
            throw new HttpError(401, $access === 'publish' ? 'publishing here needs an app key' : 'reading here needs a read key');
        }
    }

    private function route(string $method, array $req): array
    {
        if (\strlen($req['body']) > self::MAX_BODY_BYTES) {
            throw new HttpError(413, 'request body is larger than 2 MB');
        }

        $path = $req['path'];
        $routes = match (true) {
            $path === '/' || $path === '' => ['GET' => fn () => $this->root()],
            $path === '/.well-known/freedback' => ['GET' => fn () => $this->wellKnown()],
            $path === '/annotations/' => [
                'GET' => fn () => $this->getCollection($req),
                'POST' => fn () => $this->postAnnotations($req),
                'OPTIONS' => fn () => $this->noContent([
                    'Allow' => self::CONTAINER_ALLOW,
                    'Accept-Post' => 'application/ld+json, application/json',
                ]),
            ],
            $path === '/annotations/by-id' => ['POST' => fn () => $this->postById($req)],
            $path === '/tombstones' => ['GET' => fn () => $this->getTombstones($req)],
            $path === '/sync' => ['GET' => fn () => $this->getSync($req)],
            preg_match('#^/annotations/([^/]+)$#', $path, $m) === 1 => [
                'GET' => fn () => $this->getOne($m[1]),
                'DELETE' => fn () => $this->deleteOne($m[1], $req),
                'OPTIONS' => fn () => $this->noContent(['Allow' => self::ITEM_ALLOW]),
            ],
            default => throw new HttpError(404, 'not found'),
        };

        // Browsers send a CORS preflight to any route before a non-simple request.
        $routes += ['OPTIONS' => fn () => $this->noContent()];
        $handler = $routes[$method] ?? throw new HttpError(405, 'method not allowed');
        return $handler();
    }

    // --- routes -------------------------------------------------------

    private function root(): array
    {
        return $this->json(200, [
            'name' => 'freedback-php-server',
            'version' => self::VERSION,
            'annotations' => "{$this->baseUrl}/annotations/",
            'well_known' => "{$this->baseUrl}/.well-known/freedback",
            'docs' => 'https://freedback.net/',
        ]);
    }

    private function wellKnown(): array
    {
        $body = [
            'version' => self::VERSION,
            'protocol' => 'freedback/1',
            'formats' => ['application/ld+json'],
            'capabilities' => ['wap-container', 'sync-cursor', 'jws-identity', 'oauth-identity', 'batch-multistatus', 'erasure'],
            'conformsTo' => Context::PROFILE_URL,
            'links' => [
                ['rel' => 'self', 'href' => "{$this->baseUrl}/.well-known/freedback"],
                ['rel' => 'http://www.w3.org/ns/oa#annotationService', 'href' => "{$this->baseUrl}/annotations/"],
            ],
        ];
        if ($this->defaultLicense !== null) {
            $body['license'] = $this->defaultLicense;
        }
        $restricted = array_keys(array_filter(['publish' => $this->appKeys, 'read' => $this->readKeys]));
        if ($restricted !== []) {
            $body['keyRequired'] = $restricted;
        }
        return $this->json(200, $body);
    }

    private function postAnnotations(array $req): array
    {
        $oauthCreator = $this->oauthCreator($req['headers']);
        $doc = $this->decode($req['body'], objects: true);
        $isBatch = \is_array($doc);
        if ($doc === []) {
            throw new HttpError(400, 'empty submission');
        }
        $verdicts = array_map([$this->validator, 'check'], $isBatch ? $doc : [$doc]);
        // As in the Rust server, a document that is not an annotation at all
        // fails the whole request; any later problem fails only its own item.
        foreach ($verdicts as $verdict) {
            if (!isset($verdict['annotation'])) {
                throw new HttpError(400, $verdict['error']);
            }
        }

        if (!$isBatch) {
            $ann = $this->ingest($verdicts[0], $oauthCreator);
            return isset($ann['id'])
                ? $this->json(201, $ann, ['Location' => $ann['id']])
                : $this->json($ann['status'], array_diff_key($ann, ['status' => 0]));
        }

        // ADR 0018: valid items are stored even when their neighbours fail.
        $results = [];
        $succeeded = 0;
        foreach ($verdicts as $index => $verdict) {
            $ann = $this->ingest($verdict, $oauthCreator);
            if (isset($ann['id'])) {
                $succeeded++;
                $results[] = ['index' => $index, 'status' => 201, 'id' => $ann['id']];
            } else {
                $results[] = ['index' => $index] + $ann;
            }
        }
        return $this->json(207, [
            '@context' => 'https://freedback.net/ns/batch/1',
            'type' => 'BatchResult',
            'total' => \count($results),
            'succeeded' => $succeeded,
            'failed' => \count($results) - $succeeded,
            'results' => $results,
        ]);
    }

    /**
     * Authorize and store one item, from the validator's verdict on it.
     *
     * @return array the stored annotation (it has an `id`), or a failure:
     *   `status`, `error` and, for a SHACL failure, `conformsTo` + `report`
     */
    private function ingest(array $verdict, ?string $oauthCreator): array
    {
        $ann = $verdict['annotation'];
        unset($ann['id']); // server-assigned

        if ($oauthCreator !== null) {
            $ann['creator'] ??= ['id' => $oauthCreator];
        } elseif (!isset($ann['signature'])) {
            return ['status' => 401, 'error' => 'no bearer token and annotation is unsigned'];
        } elseif (!Verifier::verifyAnnotation($ann)) {
            return ['status' => 401, 'error' => 'signature verification failed'];
        } elseif (!Verifier::isByStatedCreator($ann)) {
            return ['status' => 403, 'error' => "the signing key is not the annotation's creator"];
        }

        if (isset($verdict['error'])) {
            return ['status' => 400, 'error' => $verdict['error']];
        }
        if (!$verdict['conforms']) {
            return [
                'status' => 422,
                'error' => 'SHACL validation failed',
                'conformsTo' => Context::PROFILE_URL,
                'report' => ['conforms' => false, 'violations' => $verdict['violations']],
            ];
        }

        $id = DedupId::compute($ann);
        $target = Annotation::targetSource($ann);
        $issuer = Annotation::creatorId($ann) ?? "anon:{$id}";
        if (\strlen($target) > self::MAX_TARGET_BYTES || \strlen($issuer) > self::MAX_ISSUER_BYTES) {
            return ['status' => 400, 'error' => 'target or creator id is too long for this server'];
        }

        try {
            $this->store->put($id, $target, $issuer, Annotation::iatOf($ann), $ann);
        } catch (TombstonedException) {
            return ['status' => 410, 'error' => "annotation {$id} was deleted"];
        }
        return $this->restamp($ann, $id);
    }

    private function getCollection(array $req): array
    {
        if (!$this->acceptsJson($req['headers']['accept'] ?? '')) {
            throw new HttpError(406, 'this container serves application/ld+json');
        }
        $target = $req['query']['target'] ?? null;
        $page = max(0, $this->intParam($req, 'page', 0));
        $pageSize = max(0, $this->intParam($req, 'page_size', $this->defaultPageSize));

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
        $links = [
            "<{$body['id']}>; rel=\"canonical\"",
            '<http://www.w3.org/ns/ldp#Page>; rel="type"',
            "<{$body['partOf']['first']}>; rel=\"first\"",
            "<{$body['partOf']['last']}>; rel=\"last\"",
        ];
        if ($pageSize > 0 && $startIndex + \count($items) < $total) {
            $body['next'] = $this->pageUrl($target, $page + 1);
            $links[] = "<{$body['next']}>; rel=\"next\"";
        }
        if ($page > 0) {
            $body['prev'] = $this->pageUrl($target, $page - 1);
            $links[] = "<{$body['prev']}>; rel=\"prev\"";
        }

        $tag = hash('xxh128', (string) json_encode([$total, array_column($items, 'id')]));
        $lastModified = $this->latestIat($result['items']);

        $headers = [
            'Content-Type' => 'application/ld+json; profile="http://www.w3.org/ns/anno.jsonld"',
            'Cache-Control' => "max-age={$this->cacheMaxAge}",
            'ETag' => "W/\"{$tag}\"",
            'Link' => implode(', ', $links),
            'Allow' => self::CONTAINER_ALLOW,
        ];
        if ($lastModified !== null) {
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified) . ' GMT';
        }

        if ($this->notModified($req['headers'], $tag, $lastModified)) {
            unset($headers['Content-Type'], $headers['Link']);
            return ['status' => 304, 'headers' => $headers, 'body' => ''];
        }
        return $this->json(200, $body, $headers);
    }

    /** `If-None-Match` wins over `If-Modified-Since` (RFC 7232 §3.3). */
    private function notModified(array $headers, string $tag, ?int $lastModified): bool
    {
        if (isset($headers['if-none-match'])) {
            // Search for the tag rather than compare: when Apache compresses a
            // response it rewrites W/"abc" to W/"abc-gzip".
            return str_contains($headers['if-none-match'], $tag);
        }
        $since = strtotime($headers['if-modified-since'] ?? '');
        return $since !== false && $lastModified !== null && $lastModified <= $since;
    }

    private function acceptsJson(string $accept): bool
    {
        $served = ['', '*/*', 'application/*', 'application/json', 'application/ld+json', 'application/activity+json'];
        foreach (explode(',', $accept) as $part) {
            if (\in_array(trim(explode(';', $part)[0]), $served, true)) {
                return true;
            }
        }
        return false;
    }

    private function postById(array $req): array
    {
        $ids = $this->decode($req['body'])['ids'] ?? null;
        if (!is_array($ids)) {
            throw new HttpError(400, 'body must be {"ids": [...]}');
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

    private function getOne(string $id): array
    {
        $ann = $this->store->get($id);
        if ($ann === null) {
            if ($this->store->isTombstoned($id)) {
                throw new HttpError(410, 'annotation was deleted');
            }
            throw new HttpError(404, 'annotation not found');
        }
        return $this->json(200, $this->restamp($ann, $id), ['Allow' => self::ITEM_ALLOW]);
    }

    private function deleteOne(string $id, array $req): array
    {
        $raw = $this->decode($req['body']);
        if (
            !\is_array($raw)
            || ($raw['type'] ?? null) !== 'Delete'
            || ($raw['annotation'] ?? null) !== $id
            || !\is_string($raw['created'] ?? null)
        ) {
            throw new HttpError(400, 'the body must be {"type":"Delete","annotation":"<id in the path>","created":"<date>"}');
        }
        // Keep only the known fields: this document is stored as the proof of
        // erasure, which must not carry content (ADR 0021).
        $doc = ['type' => 'Delete', 'annotation' => $id, 'created' => $raw['created']];
        if (\is_array($raw['signature'] ?? null)) {
            $doc['signature'] = array_intersect_key($raw['signature'], ['alg' => 0, 'kid' => 0, 'sig' => 0]);
        }

        $ann = $this->store->get($id);
        if ($ann === null) {
            if ($this->store->isTombstoned($id)) {
                // Idempotent: re-deleting an already-erased id succeeds silently.
                return $this->noContent(['Allow' => self::ITEM_ALLOW]);
            }
            throw new HttpError(404, 'annotation not found');
        }

        $oauthCreator = $this->oauthCreator($req['headers']);
        if ($oauthCreator !== null) {
            if (Annotation::creatorId($ann) !== $oauthCreator) {
                throw new HttpError(403, "bearer identity is not the annotation's creator");
            }
        } else {
            if (!isset($doc['signature'])) {
                throw new HttpError(401, 'no bearer token and the delete document is unsigned');
            }
            $issuer = Verifier::verifyDelete($doc);
            if ($issuer === null) {
                throw new HttpError(403, 'delete signature verification failed');
            }
            $sameCreator = $issuer === Annotation::creatorId($ann);
            $sameKey = ($doc['signature']['kid'] ?? null) === ($ann['signature']['kid'] ?? null);
            if (!$sameCreator && !$sameKey) {
                throw new HttpError(403, "the delete key is not the annotation's creator");
            }
        }

        $this->store->delete($id, time(), $doc);
        return $this->noContent(['Allow' => self::ITEM_ALLOW]);
    }

    private function getTombstones(array $req): array
    {
        $gt = $this->intParam($req, 'gt_deleted_at', PHP_INT_MIN);
        return $this->json(200, $this->store->tombstones($gt));
    }

    private function getSync(array $req): array
    {
        $target = $req['query']['target'] ?? null;
        if ($target === null) {
            throw new HttpError(400, 'target is required');
        }
        $gtIat = $this->intParam($req, 'gt_iat', 0);
        $latestEditsOnly = match ($req['query']['latest_edits_only'] ?? 'true') {
            'true' => true,
            'false' => false,
            default => throw new HttpError(400, 'latest_edits_only must be true or false'),
        };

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

    /**
     * The creator id behind a bearer token, or null when no token was sent
     * (the caller then falls back to signatures). An unknown token is fatal.
     */
    private function oauthCreator(array $headers): ?string
    {
        $auth = $headers['authorization'] ?? '';
        if (!str_starts_with($auth, 'Bearer ')) {
            return null;
        }
        $identity = $this->oauthTokens[substr($auth, \strlen('Bearer '))] ?? null;
        if ($identity === null) {
            throw new HttpError(401, 'invalid bearer token');
        }
        return "urn:freedback:oauth:{$identity[0]}:{$identity[1]}";
    }

    private function decode(string $body, bool $objects = false): mixed
    {
        try {
            // 127 levels is what the Rust JSON parser accepts.
            return json_decode($body, !$objects, 127, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid JSON body');
        }
    }

    private function intParam(array $req, string $name, int $default): int
    {
        if (!isset($req['query'][$name])) {
            return $default;
        }
        $value = filter_var($req['query'][$name], FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new HttpError(400, "{$name} must be an integer");
        }
        return $value;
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

    private function noContent(array $headers = []): array
    {
        return ['status' => 204, 'headers' => $headers, 'body' => ''];
    }

    private function json(int $status, mixed $body, array $headers = []): array
    {
        $headers += ['Content-Type' => 'application/json'];
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
    }
}
