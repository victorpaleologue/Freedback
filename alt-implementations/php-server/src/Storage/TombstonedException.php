<?php

declare(strict_types=1);

namespace Freedback\Storage;

/** Thrown by `MySqlStore::put()` when `$dedupId` is already tombstoned — the
 *  "cannot resurrect erased content" guarantee from ADR 0021. Callers map
 *  this to HTTP 410 Gone. */
final class TombstonedException extends \RuntimeException
{
    public function __construct(public readonly string $dedupId)
    {
        parent::__construct("annotation {$dedupId} was deleted");
    }
}
