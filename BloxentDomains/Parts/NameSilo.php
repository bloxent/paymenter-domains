<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Generator;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** namesilo.com/api-reference, version 1 */
class NameSilo extends Registrar
{
    use Json;

    private const array ASKS = ['us', 'ca', 'eu'];

    /** Done, or it was like that before. */
    private const array FINE = [250, 251, 252, 253, 255, 256, 300, 301, 302];

    private function send(string $what, array $with = []): array
    {
        $base = config('bxdomains.base') ?? ($this->test() ? 'https://ote.namesilo.com/api' : 'https://www.namesilo.com/api');
        $answer = $this->ask('NameSilo', fn ($http) => $http->get("$base/$what", ['version' => 1, 'type' => 'json', 'key' => $this->is('secret')] + $with));
        $said = $answer->json('reply');
        $code = (int) ($said['code'] ?? 0);
        $says = "NameSilo $code: ".($said['detail'] ?? '');
        if (in_array($code, self::FINE, true)) {
            return ['code' => $code] + $said;
        }
        throw match (true) {
            // Somewhere behind them it got stuck. It can have happened all the same.
            in_array($code, [0, 115, 201, 210, 261], true) => new Unsure($says),
            $code === 400, $code === 268 => new Refused('slow', $says),
            $code === 119 => new Refused('credit', $says),
            $code === 200 => new Refused('gone', $says),
            $code === 262 => new Refused('taken', $says),
            $code === 264, $code === 267 => new Refused('cannot', $says),
            $code === 265 => new Refused(in_array($why = self::means($says), ['code', 'young', 'locked'], true) ? $why : 'no', $says),
            $code < 200 && ! in_array($code, [108, 114], true) => new Refused('setup', $says),
            default => new Refused('no', $says),
        };
    }

    /** One of something comes without a list around it. */
    private static function many(mixed $said): array
    {
        return ! is_array($said) ? ($said === null ? [] : [$said]) : (array_is_list($said) ? $said : [$said]);
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        return 'NameSilo lets us in. Your balance: '.($this->send('getAccountBalance')['balance'] ?? '?').' USD.';
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, self::ASKS, true);
    }

    public function check(array $names): array
    {
        $out = [];
        foreach (array_chunk($names, 100) as $some) {
            $said = $this->send('checkRegisterAvailability', ['domains' => implode(',', $some)]);
            foreach (['available' => true, 'unavailable' => false] as $key => $free) {
                foreach (self::many($said[$key] ?? null) as $one) {
                    // Without anything to say but the names, they give the names alone.
                    foreach (self::many(is_array($one) ? $one['domain'] ?? null : $one) as $name) {
                        $out[strtolower((string) $name)] = ['free' => $free, 'dear' => is_array($one) && (int) ($one['premium'] ?? 0) === 1, 'cost' => null, 'money' => null];
                    }
                }
            }
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $said = $this->send('getPrices');
        $out = [];
        foreach ($endings as $ending) {
            if (is_array($one = $said[$ending] ?? null) && isset($one['registration'])) {
                $out[$ending] = ['register' => (float) $one['registration'], 'renew' => isset($one['renew']) ? (float) $one['renew'] : null, 'transfer' => isset($one['transfer']) ? (float) $one['transfer'] : null, 'money' => 'USD'];
            }
        }

        return $out;
    }

    private function person(array $owner): string
    {
        return Handle::for($this->account, Owner::hash($owner + ['at' => 'namesilo '.$this->is('secret')]), fn (): string => (string) ($this->send('contactAdd', [
            'fn' => mb_substr($owner['first'], 0, 32), 'ln' => mb_substr($owner['last'], 0, 32), 'ad' => "{$owner['street']} {$owner['number']}", 'cy' => $owner['city'], 'st' => $owner['state'] !== '' ? $owner['state'] : $owner['city'],
            'zp' => $owner['zip'], 'ct' => $owner['country'], 'em' => $owner['mail'], 'ph' => $owner['phone'],
        ] + ($owner['company'] !== '' ? ['cp' => mb_substr($owner['company'], 0, 64)] : []))['contact_id'] ?? throw new Unsure('NameSilo named no contact.')));
    }

    private static function ns(array $hosts): array
    {
        $out = [];
        foreach (array_values($hosts) as $at => $one) {
            $out['ns'.($at + 1)] = $one;
        }

        return $out;
    }

    private function buy(string $what, string $name, string $who, array $with): void
    {
        // 302: bought, but in the name of the account. That is put right as soon as it is here.
        if ($this->send($what, ['domain' => $name, 'contact_id' => $who, 'private' => 1, 'auto_renew' => 0, 'allow_premium' => 0] + $with)['code'] === 302) {
            $this->afterwards($name, $who);
        }
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $this->buy('registerDomain', $name, $this->person($owner), ['years' => $years] + self::ns($hosts));
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $this->buy('transferDomain', $name, $this->person($owner), ['auth' => 'base64:'.base64_encode($code)] + self::ns($hosts));
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('renewDomain', ['domain' => $name, 'years' => $years]);
    }

    public function info(string $name): ?Info
    {
        try {
            $one = $this->send('getDomainInfo', ['domain' => $name]);
        } catch (Refused $e) {
            if ($e->reason !== 'gone') {
                throw $e;
            }

            return $this->comes($name);
        }
        $day = fn (string $key): ?Carbon => preg_match('/^\d{4}-\d\d-\d\d/', (string) ($one[$key] ?? '')) ? Carbon::parse($one[$key], 'UTC') : null;
        $hosts = collect(self::many($one['nameservers'] ?? null))->sortBy('position')->map(fn ($one): string => strtolower((string) (is_array($one) ? $one['nameserver'] ?? '' : $one)))->filter()->values()->all();

        return new Info(Info::LIVE, $day('expires'), $day('created'), isset($one['locked']) ? strcasecmp((string) $one['locked'], 'yes') === 0 : null, $hosts);
    }

    private function comes(string $name): ?Info
    {
        try {
            $one = $this->send('checkTransferStatus', ['domain' => $name]);
        } catch (Refused $e) {
            if (str_contains($e->getMessage(), 'NameSilo 266:') || $e->reason === 'gone') {
                return null;
            }
            throw $e;
        }
        $says = trim(($one['status'] ?? '').': '.($one['message'] ?? ''), ': ');

        return match (true) {
            (bool) preg_match('/fail|cancel|reject|denied|expired|invalid|incorrect/i', (string) ($one['status'] ?? '')) => new Info(Info::FAILED, why: $says),
            (bool) preg_match('/complete/i', (string) ($one['status'] ?? '')) => null,
            default => new Info(Info::MOVING, why: $says),
        };
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('changeNameServers', ['domain' => $name] + self::ns($hosts));
    }

    public function lock(string $name, bool $on): void
    {
        $this->send($on ? 'domainLock' : 'domainUnlock', ['domain' => $name]);
    }

    /** They send it by mail to the owner. */
    public function code(string $name): ?string
    {
        $this->send('retrieveAuthCode', ['domain' => $name]);

        return null;
    }

    private function belongs(string $name, string $who): void
    {
        $this->send('contactDomainAssociate', ['domain' => $name, 'registrant' => $who, 'administrative' => $who, 'billing' => $who, 'technical' => $who]);
    }

    public function stop(string $name): void
    {
        $this->catchUp($name, fn (string $who) => $this->belongs($name, $who));
        $this->send('removeAutoRenewal', ['domain' => $name]);
    }

    public function owner(string $name, array $owner): void
    {
        $this->belongs($name, $this->person($owner));
    }

    public function all(): Generator
    {
        for ($page = 1; $page < 1000; $page++) {
            $said = $this->send('listDomains', ['page' => $page, 'pageSize' => 100]);
            foreach (self::many($said['domains'] ?? null) as $one) {
                yield strtolower((string) (is_array($one) ? $one['domain'] ?? '' : $one));
            }
            if ($page * 100 >= (int) ($said['pager']['total'] ?? 0)) {
                return;
            }
        }
    }

    private static function short(array $one, string $name): array
    {
        $type = strtoupper((string) $one['type']);
        $said = (string) $one['value'];
        // Theirs is 5:25565:host and 0:issue:host, ours the way a zone file has it.
        if (in_array($type, ['SRV', 'CAA'], true) && preg_match('/^(\d+)[: ]([a-z0-9]+)[: ](.+)$/i', $said, $m)) {
            $said = $type === 'SRV' ? "$m[1] $m[2] ".rtrim($m[3], '.') : "$m[1] $m[2] \"".trim($m[3], '"').'"';
        }

        return ['name' => self::less((string) $one['host'], $name), 'type' => $type, 'value' => $type === 'TXT' || $type === 'CAA' ? $said : rtrim($said, '.'), 'ttl' => (int) ($one['ttl'] ?? 3600), 'prio' => in_array($type, ['MX', 'SRV'], true) ? (int) ($one['distance'] ?? 0) : 0];
    }

    private function raw(string $name): array
    {
        return array_filter(self::many($this->send('dnsListRecords', ['domain' => $name])['resource_record'] ?? null), is_array(...));
    }

    public function records(string $name): ?array
    {
        if (! array_filter($this->info($name)?->hosts ?? [], fn (string $one): bool => (bool) preg_match('/(^|\.)(namesilo|dnsowl)\.com$/', rtrim($one, '.')))) {
            return null;
        }

        return array_values(array_map(fn (array $one): array => self::short($one, $name), $this->raw($name)));
    }

    public function write(string $name, array $had, array $new): void
    {
        $ids = [];
        foreach ($this->raw($name) as $one) {
            $ids[json_encode(self::short($one, $name))][] = (string) $one['record_id'];
        }
        [$drop, $swap, $come] = self::steps($ids, $had, $new);
        foreach ([...$swap, ...$come] as $one) {
            $one['type'] !== 'NS' || throw new Refused('cannot', 'NameSilo keeps no NS records for parts of a domain.');
        }
        $send = fn (array $one): array => ['domain' => $name, 'rrhost' => $one['name'] === '@' ? '' : $one['name'], 'rrttl' => max(3600, $one['ttl']),
            'rrvalue' => match ($one['type']) {
                'SRV' => str_replace(' ', ':', $one['value']), 'CAA' => str_replace('"', '', preg_replace('/^(\d+) (\w+) /', '$1:$2:', $one['value'])), default => $one['value']
            }] + (in_array($one['type'], ['MX', 'SRV'], true) ? ['rrdistance' => $one['prio']] : []);
        foreach ($drop as $id) {
            $this->send('dnsDeleteRecord', ['domain' => $name, 'rrid' => $id]);
        }
        foreach ($swap as $id => $one) {
            $this->send('dnsUpdateRecord', ['rrid' => $id] + $send($one));
        }
        foreach ($come as $one) {
            $this->send('dnsAddRecord', ['rrtype' => $one['type']] + $send($one));
        }
    }
}
