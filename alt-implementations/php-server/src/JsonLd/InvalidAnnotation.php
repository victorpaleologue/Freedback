<?php

declare(strict_types=1);

namespace Freedback\JsonLd;

/** The document cannot be read as an annotation. The client's problem. */
final class InvalidAnnotation extends \RuntimeException
{
    public static function missing(string $field): self
    {
        return new self("missing required field: {$field}");
    }

    public static function outOfBounds(string $what): self
    {
        return new self("value out of bounds: {$what}");
    }
}
