<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Crypto\Es256;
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
}
