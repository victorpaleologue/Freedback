<?php

declare(strict_types=1);

namespace Freedback\Identity;

use Freedback\Canonical\Jcs;
use Freedback\Crypto\Es256;

/**
 * Signature verification for annotations and delete documents. Mirrors
 * `freedback_protocol::{verify_annotation, verify_delete}`: recompute the
 * canonical bytes with `signature` absent, then verify against `signature.sig`
 * using the public key embedded in `signature.kid`.
 */
final class Verifier
{
    public static function verifyAnnotation(array $annotation): bool
    {
        $sig = $annotation['signature'] ?? null;
        if (!is_array($sig) || ($sig['alg'] ?? null) !== 'ES256') {
            return false;
        }
        if (!isset($sig['kid'], $sig['sig']) || !is_string($sig['kid']) || !is_string($sig['sig'])) {
            return false;
        }

        $withoutSig = $annotation;
        unset($withoutSig['id'], $withoutSig['signature']);
        $bytes = Jcs::canonicalize($withoutSig);

        return Es256::verify($sig['kid'], $bytes, $sig['sig']);
    }

    /**
     * Whether an annotation, whose signature was already verified, is by the
     * creator it states (ADR 0025). Stating none claims nothing, and passes.
     */
    public static function isByStatedCreator(array $annotation): bool
    {
        return !isset($annotation['creator'])
            || $annotation['creator']['id'] === Issuer::idFromPem($annotation['signature']['kid']);
    }

    /** Verify a `DeleteRequest` document's signature; returns the derived
     *  issuer id on success, null on failure (mirrors `verify_delete`'s
     *  `Result<String>`, flattened to an optional since PHP has no Result). */
    public static function verifyDelete(array $doc): ?string
    {
        $sig = $doc['signature'] ?? null;
        if (!is_array($sig) || ($sig['alg'] ?? null) !== 'ES256') {
            return null;
        }
        if (!isset($sig['kid'], $sig['sig']) || !is_string($sig['kid']) || !is_string($sig['sig'])) {
            return null;
        }

        $withoutSig = $doc;
        unset($withoutSig['signature']);
        $bytes = Jcs::canonicalize($withoutSig);

        if (!Es256::verify($sig['kid'], $bytes, $sig['sig'])) {
            return null;
        }

        return Issuer::idFromPem($sig['kid']);
    }
}
