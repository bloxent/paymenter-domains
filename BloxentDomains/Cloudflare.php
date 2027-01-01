<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use Illuminate\Http\Client\Response;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Cloud;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Parts\Json;

/** developers.cloudflare.com/api, version 4: one domain in the account of a customer, opened with a token of their own. */
final class Cloudflare
{
    use Json;

    /** They take so many changes in one go. */
    private const int ONCE = 200;

    public function __construct(#[\SensitiveParameter] private readonly string $token, private readonly string $domain, public string $zone = '') {}

    /** @return array{result: mixed, pages: int} */
    private function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $base = config('bxdomains.cloud') ?? 'https://api.cloudflare.com/client/v4';
        $answer = $this->ask('Cloudflare', fn ($http): Response => $http->withToken($this->token)->send($method, $base.$path.($query ? '?'.http_build_query($query) : ''), $body === null ? [] : ['json' => $body]));
        if ($answer->successful() && $answer->json('success') === true) {
            return ['result' => $answer->json('result'), 'pages' => (int) $answer->json('result_info.total_pages', 1)];
        }
        $codes = array_column((array) $answer->json('errors'), 'code');
        $says = 'Cloudflare '.implode(', ', $codes).': '.implode(' ', array_column((array) $answer->json('errors'), 'message'));
        throw match (true) {
            in_array($answer->status(), [401, 403], true), (bool) array_intersect($codes, [6003, 6111, 9109, 10000]) => new Refused('token', $says),
            $answer->serverError(), $answer->status() < 400 && ! $codes => new Unsure($says),
            $answer->status() === 404 => new Refused('nozone', $says),
            default => new Refused('cloud', $says),
        };
    }

    /** @return array{id: string, status: string, name_servers?: list<string>}|null */
    private function find(): ?array
    {
        return collect($this->send('GET', '/zones', ['name' => $this->domain])['result'] ?? [])->first(fn (array $one): bool => strtolower((string) $one['name']) === $this->domain || Word::ascii((string) $one['name']) === $this->domain);
    }

    /** @return array<string, string> the accounts this token opens */
    public function accounts(): array
    {
        return array_column($this->send('GET', '/accounts', ['per_page' => 50])['result'] ?? [], 'name', 'id');
    }

    /**
     * Brings a domain there: a place for it, its records, and only then the name servers. Done twice it changes nothing twice.
     *
     * @return ?array<string, string> the accounts to choose from, when there are several
     */
    public static function bring(Name $name, #[\SensitiveParameter] string $token, string $account = ''): ?array
    {
        $at = new self($token, $name->name);
        $registrar = $name->registrar();
        $zone = $at->find();
        if (! $zone) {
            $all = $at->accounts();
            if (count($all) !== 1 && ! isset($all[$account])) {
                return $all ?: throw new Refused('token', 'This token opens no account.');
            }
            $zone = $at->send('POST', '/zones', [], ['name' => $name->name, 'type' => 'full', 'account' => ['id' => isset($all[$account]) ? $account : (string) array_key_first($all)]])['result'];
        }
        $at->zone = (string) $zone['id'];
        $hosts = array_values(array_map(strtolower(...), $zone['name_servers'] ?? []));
        count($hosts) >= 2 || throw new Unsure('Cloudflare named no name servers.');
        $left = $at->fill($registrar->can('records') ? $registrar->records($name->name) ?? [] : []);
        $before = array_values(array_diff($name->hosts ?? [], $hosts)) ?: $name->cloud()->value('before');
        $registrar->hosts($name->name, $hosts);
        $name->update(['hosts' => $hosts]);
        $name->cloud()->updateOrCreate([], ['user_id' => $name->service->user_id, 'token' => $token, 'zone' => $at->zone, 'state' => (string) ($zone['status'] ?? 'pending'), 'hosts' => $hosts, 'before' => is_string($before) ? json_decode($before, true) : $before, 'left' => $left]);

        return null;
    }

    /** Takes the records along that are not there yet. What somebody made there already stays as it is. */
    private function fill(array $rows): int
    {
        $there = array_column($this->records(), null, 'name');
        $come = [];
        $left = 0;
        foreach ($rows as $row) {
            if (isset($there[$row['name']])) {
                continue;
            }
            try {
                $come[] = Records::one($row, $this->domain);
            } catch (Refused) {
                $left++;
            }
        }
        $come && $this->write($this->domain, [], $come);

        return $left;
    }

    /** How far they are. Once an hour they may be asked to look again. */
    public function state(bool $again): string
    {
        $is = (string) ($this->send('GET', "/zones/{$this->zone}")['result']['status'] ?? 'pending');
        if ($again && $is === 'pending') {
            rescue(fn () => $this->send('PUT', "/zones/{$this->zone}/activation_check"), report: false);
        }

        return $is;
    }

    private function short(array $one): array
    {
        $type = (string) $one['type'];
        $said = (string) ($one['content'] ?? '');
        $its = $one['data'] ?? [];
        $name = Registrar::less((string) $one['name'], $this->domain);

        return ['name' => str_ends_with($name, '.'.Word::shown($this->domain)) || $name === Word::shown($this->domain) ? Registrar::less($name, Word::shown($this->domain)) : $name, 'type' => $type, 'value' => match ($type) {
            // A long text comes in pieces.
            'TXT' => preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $said, $m) ? stripslashes(implode('', $m[1])) : $said,
            'SRV' => isset($its['target']) ? "{$its['weight']} {$its['port']} ".rtrim((string) $its['target'], '.') : $said,
            'CAA' => isset($its['tag']) ? "{$its['flags']} {$its['tag']} \"{$its['value']}\"" : $said,
            default => rtrim($said, '.'),
        // 1 means "as you like" there, and that is five minutes.
        }, 'ttl' => max(300, (int) ($one['ttl'] ?? 300)), 'prio' => in_array($type, ['MX', 'SRV'], true) ? (int) ($one['priority'] ?? $its['priority'] ?? 0) : 0] + (in_array($type, ['A', 'AAAA', 'CNAME'], true) ? ['proxy' => (bool) ($one['proxied'] ?? false)] : []);
    }

    /** @return list<array{id: string, row: array}> kinds of records we do not know stay untouched there */
    private function raw(): array
    {
        $out = [];
        $page = 1;
        do {
            $said = $this->send('GET', "/zones/{$this->zone}/dns_records", ['per_page' => 100, 'page' => $page]);
            foreach ($said['result'] ?? [] as $one) {
                $row = $this->short($one);
                if (in_array($row['type'], Records::TYPES, true) && ! ($row['type'] === 'NS' && $row['name'] === '@')) {
                    $out[] = ['id' => (string) $one['id'], 'row' => $row];
                }
            }
        } while ($page++ < min(50, $said['pages']));

        return $out;
    }

    /** @return list<array> */
    public function records(string $name = ''): array
    {
        return array_column($this->raw(), 'row');
    }

    /** All in one piece: it happens as a whole or not at all. */
    public function write(string $name, array $had, array $new): void
    {
        $ids = [];
        foreach ($this->raw() as $one) {
            $ids[json_encode($one['row'])][] = $one['id'];
        }
        [$drop, $swap, $come] = self::steps($ids, $had, $new);
        count($drop) + count($swap) + count($come) <= self::ONCE || throw new Refused('cloud', 'Too many changes at once.');
        $say = function (array $one): array {
            $proxy = (bool) ($one['proxy'] ?? false);
            $bits = explode(' ', $one['value'], 3) + ['', '', ''];

            return ['type' => $one['type'], 'name' => $one['name'] === '@' ? $this->domain : "{$one['name']}.{$this->domain}", 'ttl' => $proxy ? 1 : $one['ttl']] + match ($one['type']) {
                'SRV' => ['data' => ['priority' => $one['prio'], 'weight' => (int) $bits[0], 'port' => (int) $bits[1], 'target' => $bits[2]]],
                'CAA' => ['data' => ['flags' => (int) $bits[0], 'tag' => $bits[1], 'value' => trim($bits[2], '"')]],
                'TXT' => ['content' => implode(' ', array_map(fn (string $part): string => '"'.addcslashes($part, '"\\').'"', str_split($one['value'], 255)))],
                'MX' => ['content' => $one['value'], 'priority' => $one['prio']],
                'A', 'AAAA', 'CNAME' => ['content' => $one['value'], 'proxied' => $proxy],
                default => ['content' => $one['value']],
            };
        };
        if ($drop || $swap || $come) {
            $this->send('POST', "/zones/{$this->zone}/dns_records/batch", [], array_filter(['deletes' => array_map(fn (string $id): array => ['id' => $id], $drop), 'puts' => array_map(fn (string $id, array $one): array => ['id' => $id] + $say($one), array_map(strval(...), array_keys($swap)), $swap), 'posts' => array_map($say, $come)]));
        }
    }
}
