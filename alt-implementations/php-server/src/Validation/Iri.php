<?php

declare(strict_types=1);

namespace Freedback\Validation;

/** Recognizes absolute IRIs, by the grammar of RFC 3987. */
final class Iri
{
    private const GRAMMAR = '~(?(DEFINE)
        (?<ucs>[\x{A0}-\x{D7FF}\x{F900}-\x{FDCF}\x{FDF0}-\x{FFEF}\x{10000}-\x{1FFFD}\x{20000}-\x{2FFFD}]
          | [\x{30000}-\x{3FFFD}\x{40000}-\x{4FFFD}\x{50000}-\x{5FFFD}\x{60000}-\x{6FFFD}\x{70000}-\x{7FFFD}]
          | [\x{80000}-\x{8FFFD}\x{90000}-\x{9FFFD}\x{A0000}-\x{AFFFD}\x{B0000}-\x{BFFFD}\x{C0000}-\x{CFFFD}]
          | [\x{D0000}-\x{DFFFD}\x{E1000}-\x{EFFFD}])
        (?<private>[\x{E000}-\x{F8FF}\x{F0000}-\x{FFFFD}\x{100000}-\x{10FFFD}])
        (?<c>[A-Za-z0-9._\~!$&\'()*+,;=-]|%[0-9A-Fa-f]{2}|(?&ucs))
        )
        ^[A-Za-z][A-Za-z0-9+.-]*:
        (?: // (?:(?:(?&c)|:)*+@)?
            (?: \[(?<ip>[0-9A-Fa-f:.]+)\] | \[[vV][0-9A-Fa-f]+\.[A-Za-z0-9._\~!$&\'()*+,;=:-]+\] | (?&c)*+ )
            (?: :[0-9]*)? (?=[/?\#]|\z)
          | (?!//)
        )
        (?:(?&c)|[/:@])*+
        (?:\?(?:(?&c)|[/:@?]|(?&private))*+)?
        (?:\#(?:(?&c)|[/:@?])*+)?
        \z~xu';

    /**
     * Whether a string is meant as an absolute IRI: a scheme, then no character
     * that is forbidden everywhere. It may still be malformed.
     */
    public static function looksAbsolute(string $s): bool
    {
        return preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:[^\x00-\x20<>"{}|^`\\\\]*\z~', $s) === 1;
    }

    public static function isAbsolute(string $s): bool
    {
        return preg_match(self::GRAMMAR, $s, $m) === 1
            && (($m['ip'] ?? '') === '' || filter_var($m['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false);
    }
}
