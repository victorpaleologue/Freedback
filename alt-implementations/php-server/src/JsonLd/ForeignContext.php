<?php

declare(strict_types=1);

namespace Freedback\JsonLd;

/**
 * Rewrites an annotation that uses its own vocabulary (a third-party
 * `@context`) with Freedback's terms, using a JSON-LD processor. The equivalent
 * of `crates/protocol-lib/src/jsonld_full.rs` (ADR 0011).
 *
 * Never touches the network: the well-known contexts are bundled, and any other
 * remote one is refused.
 */
final class ForeignContext
{
    private const BUNDLED = [
        'http://www.w3.org/ns/anno.jsonld' => 'vendor/anno.jsonld',
        'https://www.w3.org/ns/anno.jsonld' => 'vendor/anno.jsonld',
        'http://schema.org/' => 'vendor/schema-rating.jsonld',
        'https://schema.org/' => 'vendor/schema-rating.jsonld',
        'http://schema.org' => 'vendor/schema-rating.jsonld',
        'https://schema.org' => 'vendor/schema-rating.jsonld',
        'https://schema.org/docs/jsonldcontext.json' => 'vendor/schema-rating.jsonld',
    ];

    public function __construct(private readonly string $ontologyDir)
    {
    }

    /** @throws InvalidAnnotation */
    public function compact(\stdClass $doc): \stdClass
    {
        $pinned = $this->read('context.jsonld');
        unset($pinned->{'@context'}->{'@version'}); // the processor speaks JSON-LD 1.0, which has no such key

        // The processor predates PHP 8.2, whose notices would fill the host's error log.
        $reporting = error_reporting(error_reporting() & ~E_DEPRECATED);
        try {
            $compacted = jsonld_compact($doc, $pinned, [
                'base' => 'https://freedback.net/.well-known/in',
                'documentLoader' => fn (string $url): \stdClass => (object) [
                    'contextUrl' => null,
                    'documentUrl' => $url,
                    'document' => $this->read(
                        self::BUNDLED[$url] ?? throw new InvalidAnnotation("unknown remote @context: {$url}")
                    ),
                ],
            ]);
        } catch (\Exception $e) {
            throw new InvalidAnnotation('json-ld compact: ' . $e->getMessage(), 0, $e);
        } finally {
            error_reporting($reporting);
        }
        return $compacted instanceof \stdClass ? $compacted : throw InvalidAnnotation::missing('annotation object');
    }

    private function read(string $file): \stdClass
    {
        return json_decode((string) file_get_contents("{$this->ontologyDir}/{$file}"), false, 64, JSON_THROW_ON_ERROR);
    }
}
