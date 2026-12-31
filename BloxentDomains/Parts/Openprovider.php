<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** docs.openprovider.com, version 1 */
class Openprovider extends Registrar
{
    private const array REASONS = [
        'credit' => [310, 920], 'taken' => [311, 326, 346, 350, 362], 'dear' => [379], 'code' => [317, 318, 352, 358], 'locked' => [328, 369, 1540], 'young' => [542, 19004],
        'slow' => [342, 4007, 10005], 'setup' => [196, 309, 10006], 'data' => [374, 375], 'cannot' => [319, 321, 324, 338, 343, 390, 391, 19307],
    ];

    private const array TIMES = [900, 3600, 10800, 21600, 43200, 86400];

    private function base(): string
    {
        return config('bxdomains.base') ?? ($this->test() ? 'https://api.sandbox.openprovider.nl/v1' : 'https://api.openprovider.eu/v1');
    }

    private function key(): string
    {
        return 'bxdomains:op:'.hash('sha256', $this->base().$this->is('user').$this->is('secret'));
    }

    private function token(): string
    {
        if ($kept = Cache::get($this->key())) {
            return decrypt($kept);
        }
        $token = $this->send('post', '/auth/login', ['username' => $this->is('user'), 'password' => $this->is('secret')], false)['token'] ?? null;
        is_string($token) && $token !== '' || throw new Refused('setup', 'Openprovider does not accept the name or the password.');
        Cache::put($this->key(), encrypt($token), now()->addHours(12));

        return $token;
    }

    /** They answer a clear no with 500, too: only what has no code of theirs is unclear. */
    private function send(string $method, string $path, array $data = [], bool $signed = true, bool $again = true): array
    {
        $http = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(8)->timeout(40);
        try {
            $answer = ($signed ? $http->withToken($this->token()) : $http)->$method($this->base().$path, $data);
        } catch (ConnectionException) {
            throw new Unsure('Openprovider did not answer.');
        }
        $code = $answer->json('code');
        if ($signed && $again && $answer->status() === 401) {
            Cache::forget($this->key());

            return $this->send($method, $path, $data, true, false);
        }
        if ($answer->status() === 429) {
            throw new Refused('slow', 'Openprovider wants us to wait.');
        }
        if (! is_int($code) || ($code === 0 && ! $answer->successful())) {
            throw new Unsure('Openprovider answered with '.$answer->status().'.');
        }
        if ($code !== 0) {
            foreach (self::REASONS as $reason => $codes) {
                if (in_array($code, $codes, true)) {
                    throw new Refused($reason, "Openprovider $code: ".$answer->json('desc'));
                }
            }
            throw new Refused($signed ? 'no' : 'setup', "Openprovider $code: ".$answer->json('desc'));
        }

        return (array) $answer->json('data');
    }

    private static function parts(string $name): array
    {
        [$first, $rest] = explode('.', $name, 2);

        return ['name' => $first, 'extension' => $rest];
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        Cache::forget($this->key());
        $this->token();

        return 'Openprovider lets us in.';
    }

    public function asks(string $ending): bool
    {
        foreach (['', '/customers'] as $what) {
            foreach ($this->send('get', "/domains/additional-data$what", ['domain.extension' => $ending]) as $one) {
                if (is_array($one) && ($one['required'] ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function check(array $names): array
    {
        $out = [];
        foreach ($this->send('post', '/domains/check', ['domains' => array_map(self::parts(...), $names), 'with_price' => true])['results'] ?? [] as $one) {
            $price = $one['price']['reseller'] ?? [];
            $out[strtolower((string) ($one['domain'] ?? ''))] = ['free' => ($one['status'] ?? '') === 'free', 'dear' => (bool) ($one['is_premium'] ?? false), 'cost' => null, 'money' => $price['currency'] ?? null];
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $out = [];
        foreach ($endings as $ending) {
            try {
                $its = $this->send('get', "/tlds/$ending", ['with_price' => 'true'])['prices'] ?? [];
            } catch (Refused $e) {
                if (in_array($e->reason, ['slow', 'setup'], true)) {
                    throw $e;
                }

                continue;
            }
            $of = fn (string $what): ?float => isset($its["{$what}_price"]['reseller']['price']) ? (float) $its["{$what}_price"]['reseller']['price'] : null;
            if ($of('create') !== null) {
                $out[$ending] = ['register' => $of('create'), 'renew' => $of('renew'), 'transfer' => $of('transfer'), 'money' => (string) $its['create_price']['reseller']['currency']];
            }
        }

        return $out;
    }

    private function person(array $owner): string
    {
        return Handle::for($this->account, Owner::hash($owner + ['at' => $this->base().' '.$this->is('user')]), function () use ($owner): string {
            [$code, $rest] = explode('.', $owner['phone']);

            return (string) ($this->send('post', '/customers', [
                'name' => ['first_name' => $owner['first'], 'last_name' => $owner['last'], 'initials' => mb_substr($owner['first'], 0, 1), 'full_name' => "{$owner['first']} {$owner['last']}"],
                'address' => ['street' => $owner['street'], 'number' => $owner['number'], 'zipcode' => $owner['zip'], 'city' => $owner['city'], 'state' => $owner['state'], 'country' => $owner['country']],
                'phone' => ['country_code' => $code, 'area_code' => substr($rest, 0, 3), 'subscriber_number' => substr($rest, 3)], 'email' => $owner['mail'],
            ] + ($owner['company'] !== '' ? ['company_name' => $owner['company']] : []))['handle'] ?? throw new Unsure('Openprovider named no contact.'));
        });
    }

    private function order(string $name, array $owner, array $hosts): array
    {
        $who = $this->person($owner);

        return ['domain' => self::parts($name), 'owner_handle' => $who, 'admin_handle' => $who, 'tech_handle' => $who, 'billing_handle' => $who, 'autorenew' => 'off']
            + ($hosts ? ['name_servers' => array_map(fn (string $one, int $at): array => ['name' => $one, 'seq_nr' => $at], $hosts, array_keys($hosts))] : ['ns_group' => 'dns-openprovider']);
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        if (! $hosts) {
            $this->zone($name);
        }
        $this->send('post', '/domains', $this->order($name, $owner, $hosts) + ['period' => $years, 'unit' => 'y']);
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $order = $this->order($name, $owner, $hosts) + ['auth_code' => $code];
        if (! $hosts) {
            // The website and the mail stay where they are.
            unset($order['ns_group']);
            $order['import_nameservers_from_registry'] = true;
        }
        $this->send('post', '/domains/transfer', $order);
    }

    private function find(string $name): ?array
    {
        foreach ($this->send('get', '/domains', ['full_name' => $name, 'limit' => 20])['results'] ?? [] as $one) {
            if (strtolower(($one['domain']['name'] ?? '').'.'.($one['domain']['extension'] ?? '')) === $name && ($one['status'] ?? '') !== 'DEL') {
                return $one;
            }
        }

        return null;
    }

    private function id(string $name): int
    {
        return (int) ($this->find($name)['id'] ?? throw new Refused('gone', 'The domain is not in this account.'));
    }

    public function info(string $name): ?Info
    {
        $one = $this->find($name);
        if (! $one) {
            return null;
        }
        $day = fn (string $key): ?Carbon => preg_match('/^[1-9]\d{3}-\d\d-\d\d/', (string) ($one[$key] ?? '')) ? Carbon::parse($one[$key], 'UTC') : null;
        $state = match ($one['status'] ?? '') {
            'ACT' => Info::LIVE, 'FAI' => ($one['type'] ?? '') === 'TRANSFER' ? Info::FAILED : null, default => ($one['type'] ?? '') === 'TRANSFER' ? Info::MOVING : Info::WAIT
        };

        return $state ? new Info($state, $day('renewal_date') ?? $day('expiration_date'), $day('creation_date'), isset($one['is_locked']) ? (bool) $one['is_locked'] : null, array_column($one['name_servers'] ?? [], 'name')) : null;
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('post', '/domains/'.$this->id($name).'/renew', ['period' => $years]);
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('put', '/domains/'.$this->id($name), ['name_servers' => array_map(fn (string $one, int $at): array => ['name' => $one, 'seq_nr' => $at], $hosts, array_keys($hosts))]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('put', '/domains/'.$this->id($name), ['is_locked' => $on]);
    }

    public function code(string $name): ?string
    {
        try {
            $code = $this->send('get', '/domains/'.$this->id($name).'/authcode')['auth_code'] ?? '';
        } catch (Refused $e) {
            if (str_contains($e->getMessage(), 'Openprovider 393:')) {
                return null;
            }
            throw $e;
        }

        return $code === '' ? null : (string) $code;
    }

    public function stop(string $name): void
    {
        $this->send('put', '/domains/'.$this->id($name), ['autorenew' => 'off']);
    }

    public function owner(string $name, array $owner): void
    {
        $this->send('put', '/domains/'.$this->id($name), ['owner_handle' => $this->person($owner)]);
    }

    private function zone(string $name): void
    {
        try {
            $this->send('post', '/dns/zones', ['domain' => self::parts($name), 'type' => 'master', 'records' => []]);
        } catch (Refused $e) {
            // It is there already. Anything else shows when records are changed, and must not stop a purchase.
            in_array($e->reason, ['setup', 'slow'], true) && throw $e;
        }
    }

    /** @return ?list<array> as they write them */
    private function raw(string $name): ?array
    {
        try {
            return array_values(array_filter($this->send('get', "/dns/zones/$name/records", ['limit' => 500, 'offset' => 0])['results'] ?? [], fn (array $one): bool => ($one['type'] ?? '') !== 'SOA' && ! ($one['type'] === 'NS' && in_array(rtrim((string) $one['name'], '.'), ['', $name], true))));
        } catch (Refused $e) {
            if (preg_match('/ (800|872):/', $e->getMessage())) {
                return null;
            }
            throw $e;
        }
    }

    public function records(string $name): ?array
    {
        $hosts = $this->info($name)?->hosts ?? [];
        if (! array_filter($hosts, fn (string $one): bool => (bool) preg_match('/\.openprovider\.(nl|be|eu)$/i', rtrim($one, '.')))) {
            return null;
        }

        return array_map(fn (array $one): array => $this->short($one, $name), $this->raw($name) ?? []);
    }

    private function short(array $one, string $name): array
    {
        return ['name' => self::less((string) $one['name'], $name), 'type' => (string) $one['type'], 'value' => $one['type'] === 'TXT' ? trim((string) $one['value'], '"') : rtrim((string) $one['value'], '.'), 'ttl' => (int) ($one['ttl'] ?? 3600), 'prio' => (int) ($one['prio'] ?? 0)];
    }

    public function write(string $name, array $had, array $new): void
    {
        $raw = $this->raw($name);
        if ($raw === null) {
            $this->zone($name);
        }
        [$gone, $come] = Records::change($had, $new);
        $gone = array_map(fn (array $one): string => json_encode($one), $gone);
        $remove = array_values(array_filter($raw ?? [], fn (array $one): bool => in_array(json_encode($this->short($one, $name)), $gone, true)));
        $add = array_map(function (array $one) use ($name): array {
            $time = array_values(array_filter(self::TIMES, fn (int $t): bool => $t >= $one['ttl']))[0] ?? 86400;

            return ['name' => $one['name'] === '@' ? $name : "{$one['name']}.$name", 'type' => $one['type'], 'value' => $one['value'], 'ttl' => $time] + ($one['type'] === 'MX' || $one['type'] === 'SRV' ? ['prio' => $one['prio']] : []);
        }, $come);
        if ($add || $remove) {
            $this->send('put', "/dns/zones/$name", ['records' => array_filter(['remove' => array_map(fn (array $one): array => array_intersect_key($one, array_flip(['name', 'type', 'value', 'ttl', 'prio'])), $remove), 'add' => $add])]);
        }
    }
}
