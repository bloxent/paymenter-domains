<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Generator;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** domainnameapi.com/docs, version 1 */
class DomainNameApi extends Registrar
{
    use Json;

    private const array HOSTS = ['tr.apiname.com', 'eu.apiname.com'];

    private const array REASONS = [
        'taken' => ['Domain:1026'], 'gone' => ['Domain:10007'], 'credit' => ['Deposit:10001'], 'code' => ['Domain:10008', 'Domain:10035', 'Domain:10047'], 'locked' => ['Domain:10006', 'Domain:10029'],
        'young' => ['Domain:10031', 'Domain:10057'], 'dear' => ['Domain:10071', 'Domain:10072', 'Domain:10073'], 'cannot' => ['Domain:10002', 'Domain:10004', 'Domain:10011', 'Domain:10023'],
    ];

    /** These say: the registry has done it, or is at it, we only stumbled afterwards. */
    private const array DONE = ['Domain:10028', 'Domain:10058', 'Domain:10059', 'Domain:10060'];

    private ?array $list = null;

    private function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $base = config('bxdomains.base') ?? ($this->test() ? 'https://ote.domainresellerapi.com/api/v1' : 'https://api.domainresellerapi.com/api/v1');
        $answer = $this->ask('Domain Name API', fn ($http) => $http->withHeaders(['X-API-KEY' => $this->is('secret'), '__reseller' => $this->is('user')])->send($method, $base.$path.($query ? '?'.http_build_query($query) : ''), $body === null ? [] : ['json' => $body]));
        if ($answer->successful()) {
            return (array) $answer->json();
        }
        $error = $answer->json('error');
        if ($answer->status() === 401 || is_string($error) && str_starts_with($error, 'Ip')) {
            throw new Refused('setup', 'Domain Name API: '.(is_string($error) ? "$error. Allow the address of this shop there." : 'the number or the key is not accepted.'));
        }
        $code = implode(':', array_slice(explode(':', (string) ($error['code'] ?? '')), -2));
        $says = "Domain Name API $code: ".($error['message'] ?? $answer->status());
        if (in_array($code, self::DONE, true) && ! preg_match('/\bscripts?\b/i', $says)) {
            return [];
        }
        foreach (self::REASONS as $reason => $codes) {
            if (in_array($code, $codes, true)) {
                throw new Refused($reason, $says);
            }
        }
        throw match (true) {
            $code === '' || $answer->serverError() => new Unsure($says),
            $answer->status() === 402 => new Refused('credit', $says),
            str_contains((string) $error['code'], ':Contact:') => new Refused('data', $says),
            default => new Refused('no', $says),
        };
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        $its = $this->send('GET', '/deposit/accounts/me');

        return 'Domain Name API lets us in. Your balance: '.($its['usdBalance'] ?? '?').' USD.';
    }

    /** Every ending with its prices. It costs nothing to ask. */
    private function endings(): array
    {
        if ($this->list === null) {
            $this->list = [];
            for ($at = 0; $at < 5000; $at += 500) {
                $page = $this->send('GET', '/products/tlds', ['skipCount' => $at, 'maxResultCount' => 500]);
                foreach ($page['items'] ?? [] as $one) {
                    $this->list[strtolower(ltrim((string) ($one['name'] ?? ''), '.'))] = $one;
                }
                if ($at + 500 >= (int) ($page['totalCount'] ?? 0)) {
                    break;
                }
            }
        }

        return $this->list;
    }

    public function asks(string $ending): bool
    {
        $one = $this->endings()[$ending] ?? throw new Refused('cannot', "Domain Name API does not sell .$ending.");
        foreach (['isRequireDocument', 'isTrusteeRequired'] as $flag) {
            if ($one[$flag] ?? $one['flags'][$flag] ?? false) {
                return true;
            }
        }

        return (bool) array_filter($one['attributes'] ?? [], fn (array $its): bool => (bool) ($its['isRequired'] ?? false));
    }

    public function check(array $names): array
    {
        $out = [];
        foreach (array_chunk($names, 30) as $some) {
            foreach ($this->send('POST', '/domains/bulk-search', [], array_map(fn (string $one): array => ['domainName' => $one], $some))['infos'] ?? [] as $one) {
                if (in_array($one['status'] ?? '', ['AVAILABLE', 'NOTAVAILABLE'], true)) {
                    $out[strtolower((string) $one['domainName'])] = ['free' => $one['status'] === 'AVAILABLE', 'dear' => (bool) ($one['isPremium'] ?? false), 'cost' => null, 'money' => null];
                }
            }
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $group = (string) ($this->send('GET', '/deposit/accounts/me')['resellerGroupName'] ?? '');
        $out = [];
        foreach (array_intersect_key($this->endings(), array_flip($endings)) as $ending => $one) {
            $its = collect($one['prices'] ?? [])->firstWhere('priceGroup', $group);
            $of = fn (string $what): ?array => collect($its[$what] ?? [])->firstWhere('period', 1);
            if ($first = $of('register')) {
                $same = fn (string $what): ?float => ($price = $of($what)) && $price['currency'] === $first['currency'] ? (float) $price['price'] : null;
                $out[$ending] = ['register' => (float) $first['price'], 'renew' => $same('renew'), 'transfer' => $same('transfer'), 'money' => (string) $first['currency']];
            }
        }

        return $out;
    }

    private static function person(array $owner, string $as = 'Registrant'): array
    {
        [$code, $phone] = self::phone($owner['phone']);

        return ['contactType' => $as, 'firstName' => $owner['first'], 'lastName' => $owner['last'], 'eMail' => $owner['mail'], 'address' => "{$owner['street']} {$owner['number']}", 'city' => $owner['city'], 'state' => $owner['state'] !== '' ? $owner['state'] : $owner['city'],
            'postalCode' => $owner['zip'], 'country' => $owner['country'], 'phoneCountryCode' => $code, 'phone' => $phone] + ($owner['company'] !== '' ? ['companyName' => $owner['company']] : []);
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $this->send('POST', '/domains/register-with-contacts', [], ['domainName' => $name, 'period' => $years, 'nameServers' => $hosts ?: self::HOSTS, 'contacts' => [self::person($owner)]]);
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $this->send('POST', '/domains/transfer', [], ['domainName' => $name, 'authCode' => $code, 'period' => 1, 'contacts' => [self::person($owner)]]);
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('POST', '/domains/renew', [], ['domainName' => $name, 'period' => $years]);
    }

    private function raw(string $name): array
    {
        return $this->send('GET', '/domains/info', ['domainName' => $name]);
    }

    public function info(string $name): ?Info
    {
        try {
            $one = $this->raw($name);
        } catch (Refused $e) {
            if ($e->reason === 'gone') {
                return null;
            }
            throw $e;
        }
        $day = fn (string $key): ?Carbon => preg_match('/^(19[7-9]|2\d\d)\d-\d\d-\d\d/', (string) ($one[$key] ?? '')) ? Carbon::parse($one[$key], 'UTC') : null;
        $state = match ($one['status'] ?? '') {
            'TransferredOut', 'Deleted' => null,
            'WaitingForIncomingTransfer' => Info::MOVING,
            'TransferRejected' => Info::FAILED,
            'Active', 'ModificationPending', 'PendingHold', 'PendingDelete', 'PendingRestore', 'InCase', 'WaitingForOutgoingTransfer' => Info::LIVE,
            '' => throw new Unsure('Domain Name API named no state.'),
            default => Info::WAIT,
        };
        $hosts = array_values(array_filter(array_map(fn ($one): string => strtolower(is_array($one) ? (string) ($one['name'] ?? '') : (string) $one), $one['nameservers'] ?? [])));

        return $state ? new Info($state, $day('expirationDate'), $day('startDate'), isset($one['lockStatus']) ? (bool) $one['lockStatus'] : null, $hosts, (string) ($one['statusReason'] ?? '')) : null;
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('PUT', '/domains/dns/name-server', [], ['domainName' => $name, 'nameServers' => $hosts, 'dnssecMode' => 2]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('POST', $on ? '/domains/lock' : '/domains/unlock', [], ['domainName' => $name]);
    }

    /** The code that is there. Only without one a new one is made: that would end the old one. */
    public function code(string $name): ?string
    {
        $code = (string) ($this->raw($name)['authCode'] ?? '');

        return $code !== '' ? $code : ((string) ($this->send('PUT', '/domains/auth', [], ['domainName' => $name])['authCode'] ?? '') ?: throw new Unsure('Domain Name API gave no code.'));
    }

    public function stop(string $name): void
    {
        $this->send('POST', '/domains/renewal-mode', [], ['domainName' => $name, 'renewalMode' => 'AutoExpire']);
    }

    public function owner(string $name, array $owner): void
    {
        $this->send('PUT', '/domains/contacts/update', [], ['domainName' => $name, 'contacts' => array_map(fn (string $as): array => self::person($owner, $as), ['Registrant', 'Admin', 'Tech', 'Billing'])]);
    }

    public function all(): Generator
    {
        for ($at = 0; $at < 100000; $at += 500) {
            $page = $this->send('GET', '/domains', ['skipCount' => $at, 'maxResultCount' => 500]);
            foreach ($page['items'] ?? [] as $one) {
                yield strtolower((string) $one['domainName']);
            }
            if ($at + 500 >= (int) ($page['totalCount'] ?? 0)) {
                return;
            }
        }
    }

    /** @return list<array> they keep all values of a name and a type together, we one by one */
    private function rows(string $name): array
    {
        $out = [];
        foreach ($this->send('GET', '/domains/zones', ['domainName' => $name]) as $set) {
            $at = self::less((string) ($set['name'] ?? ''), $name);
            $type = strtoupper((string) ($set['type'] ?? ''));
            foreach ($type === 'SOA' || $type === 'NS' && $at === '@' ? [] : $set['records'] ?? [] as $one) {
                $said = (string) ($one['content'] ?? '');
                $prio = 0;
                if (in_array($type, ['MX', 'SRV'], true)) {
                    [$prio, $said] = explode(' ', $said, 2) + [0, ''];
                }
                $out[] = ['name' => $at, 'type' => $type, 'value' => $type === 'TXT' ? trim($said, '"') : ($type === 'CAA' ? $said : rtrim($said, '.')), 'ttl' => (int) ($set['ttl'] ?? 3600), 'prio' => (int) $prio];
            }
        }

        return $out;
    }

    public function records(string $name): ?array
    {
        return array_filter($this->info($name)?->hosts ?? [], fn (string $one): bool => str_ends_with(rtrim($one, '.'), '.apiname.com')) ? $this->rows($name) : null;
    }

    public function write(string $name, array $had, array $new): void
    {
        [$gone, $come] = Records::change($had, $new);
        $set = fn (array $one): string => "{$one['name']} {$one['type']}";
        $now = collect($this->rows($name))->groupBy($set);
        $then = collect($had)->groupBy($set);
        $next = collect($new)->groupBy($set);
        $plain = fn ($rows): array => collect($rows)->map(fn (array $one): string => Records::key($one))->sort()->values()->all();
        $says = fn (array $one): string => (in_array($one['type'], ['MX', 'SRV'], true) ? "{$one['prio']} " : '').$one['value'];
        $touched = collect([...$gone, ...$come])->map($set)->unique()->sortBy(fn (string $one): int => $next->has($one) ? 1 : 0);
        foreach ($touched as $one) {
            if ($plain($now[$one] ?? []) !== $plain($then[$one] ?? [])) {
                throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            }
        }
        foreach ($touched as $one) {
            [$at, $type] = explode(' ', $one);
            $full = $at === '@' ? $name : "$at.$name";
            if (! $next->has($one)) {
                foreach ($then[$one] as $old) {
                    $this->send('DELETE', '/domains/zones', ['domainName' => $name], ['name' => $full, 'recordType' => $type, 'record' => $says($old)]);
                }

                continue;
            }
            $ttl = collect($come)->first(fn (array $row): bool => $set($row) === $one)['ttl'] ?? $next[$one][0]['ttl'];
            $body = ['zoneStruct' => ['name' => $at, 'type' => $type, 'ttl' => $ttl, 'contents' => $next[$one]->map($says)->all()]];
            $then->has($one) ? $this->send('PUT', '/domains/zones', ['domainName' => $name, 'recordName' => $at], $body) : $this->send('POST', '/domains/zones', ['domainName' => $name], $body);
        }
    }
}
