<?php

declare(strict_types=1);

namespace Freedback\Model;

/** Pinned context/profile constants (CLAUDE.md "Stable-URL policy"). */
final class Context
{
    public const CONTEXT = [
        'http://www.w3.org/ns/anno.jsonld',
        'https://freedback.net/ns/context.jsonld',
    ];

    public const PROFILE_URL = 'https://freedback.net/profile/1';

    public const ANNOTATION_URN_PREFIX = 'urn:freedback:annotation:';
}
