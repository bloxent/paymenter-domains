<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

/** Names. Inside everything is written as in DNS (xn--…), people see their own letters. */
final class Word
{
    private const string LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    /** What somebody typed, as a name for DNS, or null. */
    public static function ascii(?string $typed): ?string
    {
        $name = mb_strtolower(trim((string) $typed));
        $name = preg_replace('~^[a-z]+://~', '', $name);
        $name = trim(preg_split('~[/?#:\s]~u', $name)[0] ?? '', '.');
        $name = preg_replace('/^www\.(?=[^.]+\.)/', '', $name);
        if ($name === '' || strlen($name) > 500) {
            return null;
        }
        $ascii = preg_match('/^[\x21-\x7e]+$/', $name) ? $name : idn_to_ascii($name, IDNA_DEFAULT | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && self::fine($ascii) ? strtolower($ascii) : null;
    }

    public static function fine(string $ascii): bool
    {
        return strlen($ascii) <= 253 && preg_match('/^'.self::LABEL.'(?:\.'.self::LABEL.')*$/D', $ascii) === 1;
    }

    public static function shown(string $ascii): string
    {
        $own = str_contains($ascii, 'xn--') ? idn_to_utf8($ascii, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : $ascii;

        // Letters of two alphabets in one name are how others are imitated: then the plain form is the honest one.
        return is_string($own) && ! preg_match('/(?=.*\p{Latin})(?=.*[\p{Cyrillic}\p{Greek}])/u', explode('.', $own)[0]) ? $own : $ascii;
    }

    /** The part before the ending, when it is exactly one. */
    public static function before(string $name, string $ending): ?string
    {
        $rest = str_ends_with($name, ".$ending") ? substr($name, 0, -strlen($ending) - 1) : '';

        return $rest !== '' && ! str_contains($rest, '.') ? $rest : null;
    }

    /** A host name: labels may begin with a line under. */
    public static function host(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^(?:_?'.self::LABEL.'\.)*_?'.self::LABEL.'$/iD', $name) === 1;
    }

    /** Other names a game server could have. */
    public static function ideas(string $word): array
    {
        $word = str_replace('xn--', '', $word) === $word ? $word : '';
        if ($word === '' || strlen($word) > 40) {
            return [];
        }

        return array_values(array_filter(["play$word", "{$word}mc", "{$word}server", "join$word", "{$word}hq"], self::fine(...)));
    }
}
