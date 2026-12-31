<?php

declare(strict_types=1);

// End-to-end test of a running Freedback server, over HTTP only. It knows
// nothing about the implementation, so it also runs against the Rust server.
//
//   php bin/smoke-test.php https://feedback.example.com [app-token]
//
// It publishes under a made-up target with a throwaway key and erases all of it
// again. Each run leaves a few tombstones (ids of erased items, no content).
//
// For a private server, give the keys in the environment variables
// FREEDBACK_APP_KEY and FREEDBACK_READ_KEY.

require __DIR__ . '/../vendor/autoload.php';

use Freedback\Canonical\DedupId;
use Freedback\Client\Author;

$base = rtrim($argv[1] ?? '', '/');
$token = $argv[2] ?? null;
if (preg_match('#^https?://#', $base) !== 1 || !extension_loaded('curl')) {
    fwrite(STDERR, "usage: php bin/smoke-test.php https://feedback.example.com [app-token]\n(needs the PHP curl extension)\n");
    exit(2);
}

/**
 * @param ?string $key the access key to send; by default, the right one if there is one
 * @return array{status:int, headers:array<string,string>, text:string, json:mixed}
 */
function http(string $method, string $url, mixed $body = null, array $headers = [], ?string $key = null): array
{
    $publishing = $method === 'POST' && str_ends_with($url, '/annotations/');
    $key ??= (string) getenv($publishing ? 'FREEDBACK_APP_KEY' : 'FREEDBACK_READ_KEY');
    if ($key !== '' && $method !== 'DELETE') {
        $headers[] = "Freedback-Key: {$key}";
    }
    $curl = curl_init($url);
    $received = [];
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_NOBODY => $method === 'HEAD',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [...$headers, ...($body === null ? [] : ['Content-Type: application/ld+json'])],
        CURLOPT_HEADERFUNCTION => function ($_, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower($name)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
    }
    $text = curl_exec($curl);
    if ($text === false) {
        fwrite(STDERR, "Cannot reach {$url}: " . curl_error($curl) . "\n");
        exit(2);
    }
    return [
        'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => $received,
        'text' => (string) $text,
        'json' => json_decode((string) $text, true),
    ];
}

$failures = 0;
function check(string $label, bool $ok, ?array $response = null): bool
{
    global $failures;
    echo $ok ? "OK    {$label}\n" : "FAIL  {$label}\n";
    if (!$ok) {
        $failures++;
        if ($response !== null) {
            echo "      -> got HTTP {$response['status']}: " . substr(trim($response['text']), 0, 300) . "\n";
        }
    }
    return $ok;
}

$author = new Author();
$stranger = new Author();
$target = 'https://smoke-test.example/Page-' . bin2hex(random_bytes(8));
$annotations = "{$base}/annotations/";
$list = "{$annotations}?target=" . rawurlencode($target);
$now = time();

// --- Is it there, and does it know its own address?
$r = http('GET', "{$base}/.well-known/freedback");
if (!check('describes itself at /.well-known/freedback', ($r['json']['protocol'] ?? null) === 'freedback/1', $r)) {
    exit(1);
}
check('its configured address is the one tested', ($r['json']['links'][0]['href'] ?? null) === "{$base}/.well-known/freedback", $r);

$closed = $r['json']['keyRequired'] ?? [];

$old = $author->rating($target, 2, $now - 60);
$oldId = DedupId::compute($old);

// --- Is it as private as it says?
$appKey = (string) getenv('FREEDBACK_APP_KEY');
$readKey = (string) getenv('FREEDBACK_READ_KEY');
foreach (['publish' => ['FREEDBACK_APP_KEY', $appKey], 'read' => ['FREEDBACK_READ_KEY', $readKey]] as $what => [$variable, $key]) {
    if (in_array($what, $closed, true) !== ($key !== '')) {
        check($key === '' ? "this server needs a key to {$what}: set {$variable}" : "needs a key to {$what}, as {$variable} suggests", false);
        exit(1);
    }
}
if ($appKey !== '') {
    $statuses = array_map(fn (string $k): int => http('POST', $annotations, $old, key: $k)['status'], ['', "{$appKey}x", $readKey ?: 'x']);
    check('publishes nothing without the app key', $statuses === [401, 401, 401]);
}
if ($readKey !== '') {
    $urls = [$annotations, $list, "{$annotations}{$oldId}", "{$base}/tombstones", "{$base}/sync?target=x", "{$base}/nothing-here"];
    $statuses = array_map(fn (string $url): int => http('GET', $url, key: '')['status'], $urls);
    $statuses[] = http('HEAD', $annotations, key: '')['status'];
    $statuses[] = http('GET', $annotations, key: $appKey ?: 'x')['status'];
    $statuses[] = http('POST', "{$annotations}by-id", ['ids' => [$oldId]], key: $appKey ?: 'x')['status'];
    check('shows nothing without the read key, even to an app', array_unique($statuses) === [401]);
}

// --- Publish and read
$r = http('POST', $annotations, $old);
if (!check('accepts a signed rating', $r['status'] === 201 && ($r['json']['id'] ?? null) === "{$annotations}{$oldId}", $r)) {
    exit(1);
}
$r = http('GET', "{$annotations}{$oldId}");
check('serves it back unchanged', $r['status'] === 200 && array_diff_key($r['json'], ['id' => 0]) == $old, $r);
check('answers HEAD', http('HEAD', "{$annotations}{$oldId}")['status'] === 200);

// The same rating, written differently, plus a property outside the protocol.
$variant = [
    'motivation' => 'oa:assessing',
    'target' => ['id' => $target],
    'body' => ['type' => 'StarRating', 'ratingValue' => '2'],
    'unknown' => 'dropped',
] + $old;
$r = http('POST', $annotations, $variant);
check('recognizes the same rating written differently', $r['status'] === 201 && ($r['json']['id'] ?? null) === "{$annotations}{$oldId}" && !isset($r['json']['unknown']), $r);

$r = http('GET', $list);
check('lists it once', $r['status'] === 200 && ($r['json']['partOf']['total'] ?? null) === 1, $r);
if ($readKey !== '') {
    check('keeps private pages out of shared caches', str_contains($r['headers']['cache-control'] ?? '', 'private'), $r);
}
check('links pages', str_contains($r['headers']['link'] ?? '', 'rel="last"'), $r);
$cached = http('GET', $list, null, ['If-None-Match: ' . ($r['headers']['etag'] ?? 'none')]);
check('answers 304 when nothing changed', $cached['status'] === 304, $cached);
$r = http('GET', "{$annotations}?target=" . rawurlencode(strtolower($target)));
check('treats /Page and /page as different targets', ($r['json']['partOf']['total'] ?? null) === 0, $r);

// --- Refuse
$unsigned = $old;
unset($unsigned['signature']);
$r = http('POST', $annotations, $unsigned);
check('refuses an unsigned annotation', $r['status'] === 401, $r);
$r = http('POST', $annotations, ['created' => '2020-01-01T00:00:00Z'] + $old);
check('refuses an altered annotation', $r['status'] === 401, $r);
$r = http('POST', $annotations, $stranger->sign($author->rating($target, 1)));
check('refuses an author posing as someone else', $r['status'] === 403, $r);
$r = http('POST', $annotations, $author->rating($target, 9));
check('refuses nine stars out of five', $r['status'] === 422 && ($r['json']['report']['conforms'] ?? null) === false, $r);
$r = http('POST', $annotations, $author->report($target, 'broken', 'not an IRI', ['os.version' => '15']));
check('refuses facts without a proper id', $r['status'] === 422, $r);
$r = http('POST', $annotations, ['type' => 'Thing']);
check('refuses something that is not an annotation', $r['status'] === 400, $r);
$r = http('POST', $annotations, $old, ['Authorization: Bearer not-a-real-token']);
check('sees the Authorization header', $r['status'] === 401 && ($r['json']['error'] ?? null) === 'invalid bearer token', $r);

// --- Batch, edit, sync
$new = $author->rating($target, 5, $now);
$newId = DedupId::compute($new);
$comment = $stranger->comment($target, "Ça marche ! / \"quotes\" \u{1F600}\n", $now - 30);
$commentId = DedupId::compute($comment);
$report = $author->report($target, 'broken', 'urn:uuid:3f0c8a52-6d1e-4b7a-9c35-2e8f41d7b601', ['os.version' => '15', 'exception.stacktrace' => "E\n\tat f"], $now + 1);
$reportId = DedupId::compute($report);
$r = http('POST', $annotations, [$new, $unsigned, $comment, $report]);
check('stores the valid items of a batch', $r['status'] === 207 && array_column($r['json']['results'] ?? [], 'status') === [201, 401, 201, 201], $r);
$r = http('GET', "{$annotations}{$reportId}");
check('keeps the facts of a problem report', $r['status'] === 200 && array_diff_key($r['json'], ['id' => 0]) == $report, $r);
$r = http('GET', "{$list}&page_size=2");
check('splits results into pages', count($r['json']['items'] ?? []) === 2 && isset($r['json']['next']), $r);
$r = http('GET', "{$base}/sync?target=" . rawurlencode($target));
$ids = array_map(fn (array $a): string => basename($a['id']), is_array($r['json']) ? $r['json'] : []);
check('sync gives the latest rating by each author, and everything else', $ids === [$commentId, $newId, $reportId], $r);

// --- Browsers
$r = http('OPTIONS', $annotations, null, ['Origin: https://example.org', 'Access-Control-Request-Method: POST', 'Access-Control-Request-Headers: content-type']);
if (isset($r['headers']['access-control-allow-origin'])) {
    check('lets widgets on other sites publish', stripos($r['headers']['access-control-allow-headers'] ?? '', 'content-type') !== false, $r);
} else {
    echo "NOTE  widgets on other sites cannot publish here ('cors_allow_all' is off)\n";
}

// --- App token
if ($token !== null) {
    $bearer = ["Authorization: Bearer {$token}"];
    $appAnnotation = $unsigned;
    unset($appAnnotation['creator']);
    $r = http('POST', $annotations, $appAnnotation, $bearer);
    check('accepts the app token', $r['status'] === 201 && str_starts_with($r['json']['creator']['id'] ?? '', 'urn:freedback:oauth:'), $r);
    $appId = basename($r['json']['id'] ?? 'none');
    $r = http('DELETE', "{$annotations}{$appId}", ['type' => 'Delete', 'annotation' => $appId, 'created' => '2026-01-01T00:00:00Z'], $bearer);
    check('lets the app erase it', $r['status'] === 204, $r);
}

// --- Erase
$r = http('DELETE', "{$annotations}{$oldId}", $stranger->delete($oldId));
check('refuses erasure by someone else', $r['status'] === 403, $r);
$erased = [];
foreach ([[$author, $oldId], [$author, $newId], [$stranger, $commentId], [$author, $reportId]] as [$owner, $id]) {
    $r = http('DELETE', "{$annotations}{$id}", $owner->delete($id));
    $erased[] = $r['status'];
}
check('lets authors erase their annotations', $erased === [204, 204, 204, 204], $r);
$r = http('GET', "{$annotations}{$oldId}");
check('says 410 Gone afterwards', $r['status'] === 410, $r);
$r = http('POST', $annotations, $old);
check('never takes an erased annotation back', $r['status'] === 410, $r);
$r = http('GET', "{$base}/tombstones?gt_deleted_at=" . ($now - 3600));
$gone = array_column(is_array($r['json']) ? $r['json'] : [], 'dedup_id');
check('announces what was erased', array_diff([$oldId, $newId, $commentId], $gone) === [], $r);

echo $failures === 0 ? "\nAll good.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
