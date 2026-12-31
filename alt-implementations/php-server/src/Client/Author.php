<?php

declare(strict_types=1);

namespace Freedback\Client;

use Freedback\Canonical\Jcs;
use Freedback\Crypto\Es256;
use Freedback\Identity\Issuer;
use Freedback\Model\Context;

/** A throwaway signing identity, for the installation check, the smoke test and the tests. */
final class Author
{
    private readonly string $privateKeyPem;
    private readonly string $publicKeyPem;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new \RuntimeException('OpenSSL could not create a P-256 key: ' . openssl_error_string());
        }
        $this->privateKeyPem = $private;
        $this->publicKeyPem = openssl_pkey_get_details($key)['key'];
    }

    /** A signed star rating. */
    public function rating(string $target, int|float $stars, ?int $time = null): array
    {
        return $this->annotation($target, 'assessing', [
            'type' => ['freedback:StarRating', 'schema:Rating'],
            'schema:ratingValue' => $stars,
            'schema:worstRating' => 1,
            'schema:bestRating' => 5,
        ], $time);
    }

    /** A signed text comment. */
    public function comment(string $target, string $text, ?int $time = null): array
    {
        return $this->annotation($target, 'commenting', [
            'type' => 'TextualBody',
            'value' => $text,
            'format' => 'text/plain',
            'purpose' => 'commenting',
        ], $time);
    }

    /**
     * A signed problem report, with facts about its circumstances (ADR 0028).
     *
     * @param array<string,string> $facts property => value
     */
    public function report(string $target, string $text, string $factsId, array $facts, ?int $time = null): array
    {
        $note = ['type' => 'TextualBody', 'value' => $text, 'format' => 'text/plain', 'purpose' => 'editing'];
        $items = [];
        foreach ($facts as $property => $value) {
            $items[] = ['type' => 'schema:PropertyValue', 'schema:propertyID' => $property, 'schema:value' => $value];
        }
        return $this->annotation($target, 'editing', $note, $time, [
            'type' => 'SpecificResource',
            'purpose' => 'describing',
            'source' => [
                'id' => $factsId,
                'type' => 'schema:Dataset',
                'schema:temporalCoverage' => self::rfc3339($time ?? time()),
                'schema:variableMeasured' => $items,
            ],
        ]);
    }

    /** A signed request to erase one of this author's annotations. */
    public function delete(string $dedupId): array
    {
        return $this->sign(['type' => 'Delete', 'annotation' => $dedupId, 'created' => self::rfc3339(time())]);
    }

    private function annotation(string $target, string $motivation, array $body, ?int $time, array ...$more): array
    {
        return $this->sign([
            '@context' => Context::CONTEXT,
            'type' => 'Annotation',
            'motivation' => $motivation,
            'creator' => ['id' => Issuer::idFromPem($this->publicKeyPem)],
            'created' => self::rfc3339($time ?? time()),
            'target' => $target,
            'body' => [$body, ...$more],
            'conformsTo' => Context::PROFILE_URL,
        ]);
    }

    /** Sign a document as it is, even one that names someone else as creator. */
    public function sign(array $doc): array
    {
        unset($doc['signature']);
        $doc['signature'] = [
            'alg' => 'ES256',
            'kid' => $this->publicKeyPem,
            'sig' => Es256::sign($this->privateKeyPem, Jcs::canonicalize($doc)),
        ];
        return $doc;
    }

    private static function rfc3339(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
