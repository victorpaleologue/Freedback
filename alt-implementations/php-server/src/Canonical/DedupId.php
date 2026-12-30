<?php

declare(strict_types=1);

namespace Freedback\Canonical;

/**
 * `dedup_id = lowercase_hex(SHA-256(JCS(annotation \ {id, signature})))`
 * (CLAUDE.md "Dedup id"). The same stripping rule works for a `DeleteRequest`
 * document too — it never has an `id` key, so `unset` on a missing key is a
 * no-op and only `signature` is actually removed.
 */
final class DedupId
{
    public static function compute(array $value): string
    {
        $stripped = $value;
        unset($stripped['id'], $stripped['signature']);
        return hash('sha256', Jcs::canonicalize($stripped));
    }
}
