<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use SimpleXMLElement;

/** What Namecheap and Enom have in common: one address, a form, and XML back. */
trait Xml
{
    private function post(string $who, string $to, array $with): SimpleXMLElement
    {
        try {
            $answer = Http::asForm()->withoutRedirecting()->connectTimeout(8)->timeout(50)->post($to, $with);
        } catch (ConnectionException) {
            throw new Unsure("$who did not answer.");
        }
        if (in_array($answer->status(), [405, 429], true)) {
            throw new Refused('slow', "$who wants us to wait.");
        }
        $xml = $answer->successful() ? @simplexml_load_string($answer->body(), options: LIBXML_NONET | LIBXML_NOCDATA) : false;

        return $xml ?: throw new Unsure("$who answered with {$answer->status()}.");
    }

    /** Elements by name, whatever name space they are in. */
    private static function all_of(SimpleXMLElement $in, string $name): array
    {
        return $in->xpath("//*[local-name()='$name']") ?: [];
    }

    private static function yes(mixed $said): bool
    {
        return in_array(strtolower(trim((string) $said)), ['true', '1', 'yes'], true);
    }

    /** @return array{0: string, 1: string} */
    private static function parts(string $name): array
    {
        return explode('.', $name, 2);
    }

    private static function money(string $text): bool
    {
        return (bool) preg_match('/insufficient|not enough|fund|balance|credit limit/i', $text);
    }
}
