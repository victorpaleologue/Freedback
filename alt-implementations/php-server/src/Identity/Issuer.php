<?php

declare(strict_types=1);

namespace Freedback\Identity;

/**
 * `creator`/issuer id derivation: `urn:freedback:key:<lowercase-hex(SHA-256(
 * SPKI DER bytes))>` — the hash is over the DER-encoded public key, not the
 * PEM text and not the raw EC point.
 */
final class Issuer
{
    /** SPKI DER header of an uncompressed P-256 public key, up to its x and y. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

    /**
     * The key is re-encoded before hashing, as in Rust: one key can be written
     * in several ways (compressed or not) but must have a single id.
     */
    public static function idFromPem(string $publicKeyPem): string
    {
        $key = openssl_pkey_get_public($publicKeyPem);
        $ec = $key === false ? [] : (openssl_pkey_get_details($key)['ec'] ?? []);
        if (($ec['curve_name'] ?? null) !== 'prime256v1') {
            throw new \InvalidArgumentException('not a P-256 public key');
        }
        $der = hex2bin(self::P256_SPKI_PREFIX)
            . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
            . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        return 'urn:freedback:key:' . hash('sha256', $der);
    }
}
