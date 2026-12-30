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
    public static function idFromPem(string $publicKeyPem): string
    {
        return 'urn:freedback:key:' . hash('sha256', self::spkiDerFromPem($publicKeyPem));
    }

    /**
     * A PEM block is just base64 of the DER bytes wrapped in header/footer
     * lines — stripping the armor and decoding recovers the exact SPKI DER
     * the Rust side hashes, with no re-encoding step to introduce drift.
     */
    public static function spkiDerFromPem(string $pem): string
    {
        $b64 = '';
        foreach (preg_split('/\r?\n/', trim($pem)) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '-----')) {
                continue;
            }
            $b64 .= $line;
        }
        $der = base64_decode($b64, true);
        if ($der === false) {
            throw new \InvalidArgumentException('invalid PEM: not valid base64');
        }
        return $der;
    }
}
