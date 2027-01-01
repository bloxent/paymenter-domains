<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** What the younger registrars have in common: they speak JSON, and some forget who the owner is while they sell. */
trait Json
{
    /** @param Closure(PendingRequest): Response $do */
    private function ask(string $who, Closure $do): Response
    {
        try {
            $answer = $do(Http::acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(50));
        } catch (ConnectionException) {
            throw new Unsure("$who did not answer.");
        }
        if ($answer->status() === 429) {
            throw new Refused('slow', "$who wants us to wait.");
        }
        // Some say their no with 500: who can read it looks at it first.
        if ($answer->serverError() && ! is_array($answer->json())) {
            throw new Unsure("$who answered with {$answer->status()}.");
        }

        return $answer;
    }

    /** What a sentence in English means, where a company gives no numbers for it. */
    private static function means(string $text): string
    {
        return match (true) {
            (bool) preg_match('/insufficient|not enough|low balance|credit limit/i', $text) => 'credit',
            (bool) preg_match('/api.?key|password|credential|whitelist|ip address|not authori[sz]ed|access denied|unauthori[sz]ed/i', $text) => 'setup',
            (bool) preg_match('/auth(ori[sz]ation|entication)?[ _-]?(code|info)|domain secret|epp/i', $text) => 'code',
            (bool) preg_match('/not available|unavailable|already (been )?registered|already exists/i', $text) => 'taken',
            (bool) preg_match('/60 ?days|sixty/i', $text) => 'young',
            (bool) preg_match('/\block/i', $text) => 'locked',
            default => 'no',
        };
    }

    /** @return array{0: string, 1: string} "+43" without the plus, and the rest */
    private static function phone(string $phone): array
    {
        [$code, $rest] = explode('.', ltrim($phone, '+'), 2) + ['', ''];

        return [$code, $rest];
    }

    /** What still has to be said to them about a domain that is bought already. It is written down, so a silence loses nothing. */
    private function afterwards(string $name, string $owner): void
    {
        Handle::updateOrCreate(['server_id' => $this->account, 'hash' => self::note($name)], ['handle' => $owner]);
    }

    private static function note(string $name): string
    {
        return hash('sha256', "after $name");
    }

    /** @param Closure(string): void $say */
    private function catchUp(string $name, Closure $say): void
    {
        $open = Handle::where(['server_id' => $this->account, 'hash' => self::note($name)])->first();
        if ($open) {
            $say((string) $open->handle);
            $open->delete();
        }
    }

    /**
     * Single records with numbers of their own. One that changes keeps its place, so nothing is missing in between.
     *
     * @param  array<string, list<string>>  $ids  a record as JSON => its numbers
     * @return array{list<string>, array<string, array>, list<array>} what goes, what changes, what comes
     */
    private static function steps(array $ids, array $had, array $new): array
    {
        [$gone, $come] = Records::change($had, $new);
        $drop = $swap = [];
        foreach ($gone as $old) {
            $same = json_encode($old);
            $id = ($ids[$same] ?? []) ? array_shift($ids[$same]) : throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            $pair = array_key_first(array_filter($come, fn (array $one): bool => $one['name'] === $old['name'] && $one['type'] === $old['type']));
            if ($pair === null) {
                $drop[] = $id;
            } else {
                $swap[$id] = $come[$pair] + ['was' => $old];
                unset($come[$pair]);
            }
        }

        return [$drop, $swap, array_values($come)];
    }
}
