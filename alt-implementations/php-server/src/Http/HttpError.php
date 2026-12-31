<?php

declare(strict_types=1);

namespace Freedback\Http;

/** Ends a request with an error status and a message meant for the client. */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
