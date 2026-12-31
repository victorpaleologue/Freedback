<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Crypto\Es256;
use Freedback\Identity\Issuer;
use PHPUnit\Framework\TestCase;

/** The public key is client input: only a P-256 SPKI PEM may be accepted. */
final class Es256Test extends TestCase
{
    public function testAcceptsP256AndRejectsOtherCurves(): void
    {
        foreach (['prime256v1' => true, 'secp256k1' => false] as $curve => $accepted) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
            openssl_pkey_export($key, $private);
            $public = openssl_pkey_get_details($key)['key'];
            self::assertSame($accepted, Es256::verify($public, 'hello', Es256::sign($private, 'hello')), $curve);
        }
    }

    public function testNeverReadsAKeyFromAPath(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $private);
        $file = tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($file, openssl_pkey_get_details($key)['key']);
        try {
            self::assertFalse(Es256::verify("file://{$file}", 'hello', Es256::sign($private, 'hello')));
        } finally {
            unlink($file);
        }
    }

    public function testCompressedKeyHasTheSameId(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = openssl_pkey_get_details($key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $sign = \ord(substr($details['ec']['y'], -1)) & 1 ? '03' : '02';
        $der = hex2bin('3039301306072a8648ce3d020106082a8648ce3d030107032200' . $sign) . $x;
        $compressed = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";

        self::assertSame(Issuer::idFromPem($details['key']), Issuer::idFromPem($compressed));
    }
}
