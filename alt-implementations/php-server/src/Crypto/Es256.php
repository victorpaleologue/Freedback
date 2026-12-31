<?php

declare(strict_types=1);

namespace Freedback\Crypto;

/**
 * ES256 = ECDSA P-256 + SHA-256, matching the Rust `p256` crate's wire
 * format exactly: signatures are raw, fixed-width 64-byte `r||s`
 * (big-endian, zero-padded per coordinate), base64url-no-pad encoded —
 * NOT the DER encoding OpenSSL produces/expects natively. This class
 * converts between the two so PHP can interoperate byte-for-byte with the
 * Rust reference implementation and the JS widgets (which use the same raw
 * r||s convention via WebCrypto).
 */
final class Es256
{
    public const COORD_SIZE = 32; // P-256 field element size in bytes

    /** Sign $message with a PKCS#8 PEM EC private key; returns base64url-no-pad raw r||s. */
    public static function sign(string $privateKeyPem, string $message): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new \RuntimeException('invalid EC private key: ' . openssl_error_string());
        }
        $der = '';
        if (!openssl_sign($message, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('openssl_sign failed: ' . openssl_error_string());
        }
        return self::b64urlEncode(self::derToRaw($der));
    }

    /** Verify a base64url-no-pad raw r||s signature against $message with an SPKI PEM EC public key. */
    public static function verify(string $publicKeyPem, string $message, string $sigB64Url): bool
    {
        try {
            $raw = self::b64urlDecode($sigB64Url);
        } catch (\InvalidArgumentException) {
            return false;
        }
        if (\strlen($raw) !== 2 * self::COORD_SIZE) {
            return false;
        }

        // The key comes from the client. OpenSSL would also take a file:// path,
        // a certificate, or another curve; only a P-256 public key is valid.
        if (!str_starts_with(ltrim($publicKeyPem), '-----BEGIN PUBLIC KEY-----')) {
            return false;
        }
        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false || (openssl_pkey_get_details($key)['ec']['curve_name'] ?? null) !== 'prime256v1') {
            return false;
        }

        try {
            $der = self::rawToDer($raw);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return openssl_verify($message, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        $pad = \strlen($s) % 4;
        if ($pad !== 0) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($s, true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('invalid base64url');
        }
        return $decoded;
    }

    /** DER ECDSA-Sig-Value (SEQUENCE of two INTEGERs) -> fixed-width raw r||s. */
    private static function derToRaw(string $der): string
    {
        $offset = 0;
        self::expectTag($der, $offset, 0x30); // SEQUENCE
        self::readLength($der, $offset); // sequence length, consumed, unused
        $r = self::readInteger($der, $offset);
        $s = self::readInteger($der, $offset);
        return self::padCoord($r) . self::padCoord($s);
    }

    /** Fixed-width raw r||s -> minimal DER ECDSA-Sig-Value. */
    private static function rawToDer(string $raw): string
    {
        $r = substr($raw, 0, self::COORD_SIZE);
        $s = substr($raw, self::COORD_SIZE, self::COORD_SIZE);
        $body = self::encodeInteger($r) . self::encodeInteger($s);
        return "\x30" . self::encodeLength(\strlen($body)) . $body;
    }

    private static function expectTag(string $der, int &$offset, int $tag): void
    {
        if ($offset >= \strlen($der) || \ord($der[$offset]) !== $tag) {
            throw new \InvalidArgumentException('DER: unexpected tag');
        }
        $offset++;
    }

    private static function readLength(string $der, int &$offset): int
    {
        if ($offset >= \strlen($der)) {
            throw new \InvalidArgumentException('DER: truncated length');
        }
        $first = \ord($der[$offset++]);
        if ($first < 0x80) {
            return $first;
        }
        $numBytes = $first & 0x7f;
        if ($numBytes === 0 || $numBytes > 4 || $offset + $numBytes > \strlen($der)) {
            throw new \InvalidArgumentException('DER: unsupported or truncated length encoding');
        }
        $len = 0;
        for ($i = 0; $i < $numBytes; $i++) {
            $len = ($len << 8) | \ord($der[$offset++]);
        }
        return $len;
    }

    private static function readInteger(string $der, int &$offset): string
    {
        self::expectTag($der, $offset, 0x02); // INTEGER
        $len = self::readLength($der, $offset);
        if ($offset + $len > \strlen($der)) {
            throw new \InvalidArgumentException('DER: truncated integer');
        }
        $bytes = substr($der, $offset, $len);
        $offset += $len;
        // Strip a single leading 0x00 sign-guard byte, if present.
        if (\strlen($bytes) > 1 && $bytes[0] === "\x00" && (\ord($bytes[1]) & 0x80)) {
            $bytes = substr($bytes, 1);
        }
        return $bytes;
    }

    private static function padCoord(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if (\strlen($bytes) > self::COORD_SIZE) {
            throw new \InvalidArgumentException('DER: integer too large for a P-256 coordinate');
        }
        return str_pad($bytes, self::COORD_SIZE, "\x00", STR_PAD_LEFT);
    }

    private static function encodeInteger(string $coord): string
    {
        $bytes = ltrim($coord, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes; // DER INTEGERs are signed; guard the high bit
        }
        return "\x02" . self::encodeLength(\strlen($bytes)) . $bytes;
    }

    private static function encodeLength(int $len): string
    {
        if ($len < 0x80) {
            return \chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = \chr($len & 0xff) . $bytes;
            $len >>= 8;
        }
        return \chr(0x80 | \strlen($bytes)) . $bytes;
    }
}
