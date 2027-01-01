<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** Their interface of the second version, where every question is signed. */
class Dynadot extends Registrar
{
    use Json;

    private const array ASKS = ['us', 'ca', 'eu', 'fr', 'it', 'de', 'es', 'uk', 'co.uk', 'org.uk', 'me.uk', 'nl', 'be', 'pt', 'au', 'com.au', 'net.au', 'nz', 'co.nz', 'jp', 'cn', 'com.cn', 'ru', 'se', 'no', 'pl'];

    /** What its DNS takes in a form that we know for sure. */
    private const array KEEPS = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private function send(string $method, string $path, ?array $body = null): array
    {
        $base = config('bxdomains.base') ?? ($this->test() ? 'https://api-sandbox.dynadot.com' : 'https://api.dynadot.com');
        $path = "/restful/v2$path";
        $body = $body === null ? '' : json_encode($body);
        $key = $this->is('secret');
        $answer = $this->ask('Dynadot', fn ($http) => $http->withToken($key)->withHeaders(['X-Signature' => base64_encode(hash_hmac('sha256', "$key\n$path\n\n$body", $this->is('code'), true))])->withBody($body, 'application/json')->send($method, $base.$path));
        $code = (int) ($answer->json('code') ?? $answer->status());
        $text = (string) ($answer->json('error.description') ?? $answer->json('message') ?? '');
        if ($answer->json('code') !== null && $code >= 200 && $code < 300) {
            return (array) $answer->json('data');
        }
        $says = "Dynadot $code: $text";
        throw match (true) {
            $code === 401, $code === 403 => new Refused('setup', $says),
            $code === 429 => new Refused('slow', $says),
            $code < 400 || $code >= 500 => new Unsure($says),
            (bool) preg_match('/can ?not find|not found|no order found|not in your account/i', $text) => new Refused('gone', $says),
            str_contains($text, "isn't supported via the API") => new Refused('cannot', $says),
            default => new Refused(self::means($text), $says),
        };
    }

    private static function at(string $name, string $what = ''): string
    {
        return '/domains/'.rawurlencode($name).($what === '' ? '' : "/$what");
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        $this->send('GET', '/accounts/info');

        return 'Dynadot lets us in.';
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, self::ASKS, true);
    }

    public function check(array $names): array
    {
        $out = [];
        foreach (array_chunk($names, 100) as $some) {
            foreach ($this->send('GET', '/domains/bulk_search?domain_name_list='.implode(',', array_map(rawurlencode(...), $some)).'&show_price=true')['domain_result_list'] ?? [] as $one) {
                if (in_array($is = strtolower((string) ($one['available'] ?? '')), ['yes', 'no'], true)) {
                    $out[strtolower((string) $one['domain_name'])] = ['free' => $is === 'yes', 'dear' => strtolower((string) ($one['premium'] ?? '')) === 'yes', 'cost' => null, 'money' => null];
                }
            }
        }

        return $out;
    }

    /** They name prices only for a whole name, so a name is asked that nobody has. */
    public function prices(array $endings): array
    {
        $out = [];
        foreach ($endings as $ending) {
            try {
                $said = $this->send('GET', self::at('bx'.substr(md5("$ending bloxent"), 0, 16).".$ending", 'search?show_price=true&currency=usd'));
            } catch (Refused $e) {
                if ($e->reason === 'setup' || $e->reason === 'slow' && ! $out) {
                    throw $e;
                }
                if ($e->reason === 'slow') {
                    break;
                }

                continue;
            }
            $one = collect($said['price_list'] ?? [])->first(fn (array $one): bool => (bool) preg_match('/\b1\s*year\b/i', (string) ($one['unit'] ?? '')));
            $of = fn (string $key): ?float => is_numeric($one[$key] ?? null) ? (float) $one[$key] : null;
            if ($one && $of('registration_price') !== null) {
                $out[$ending] = ['register' => $of('registration_price'), 'renew' => $of('renewal_price'), 'transfer' => $of('transfer_price'), 'money' => strtoupper((string) $one['currency'])];
            }
        }

        return $out;
    }

    private function person(array $owner): string
    {
        return Handle::for($this->account, Owner::hash($owner + ['at' => 'dynadot '.$this->is('secret')]), function () use ($owner): string {
            [$code, $phone] = self::phone($owner['phone']);

            return (string) ($this->send('POST', '/contacts', ['contact' => ['name' => "{$owner['first']} {$owner['last']}", 'email' => $owner['mail'], 'phone_cc' => $code, 'phone_number' => $phone, 'address1' => "{$owner['street']} {$owner['number']}", 'city' => $owner['city'], 'zip' => $owner['zip'], 'country' => $owner['country']]
                + ($owner['state'] !== '' ? ['state' => $owner['state']] : []) + ($owner['company'] !== '' ? ['organization' => $owner['company']] : [])])['contact_id'] ?? throw new Unsure('Dynadot named no contact.'));
        });
    }

    /** A purchase there knows neither the owner nor name servers: both follow as soon as the domain is here. */
    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $this->afterwards($name, $this->person($owner));
        $this->send('POST', self::at($name, 'register'), ['domain' => ['duration' => $years, 'privacy' => 'full']]);
        rescue(fn () => $this->settle($name));
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $this->afterwards($name, $this->person($owner));
        $this->send('POST', self::at($name, 'transfer_in'), ['domain' => ['auth_code' => $code, 'duration' => 1, 'privacy' => 'full']]);
    }

    private function settle(string $name, bool $new = true): void
    {
        $this->catchUp($name, function (string $who) use ($name, $new): void {
            $this->belongs($name, $who);
            $new && $this->home() && $this->hosts($name, $this->home());
        });
    }

    private function belongs(string $name, string $who): void
    {
        $this->send('PUT', self::at($name, 'contacts'), array_fill_keys(['registrant_contact_id', 'admin_contact_id', 'technical_contact_id', 'billing_contact_id'], (int) $who));
    }

    /** The year it ends in protects against paying twice. */
    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('POST', self::at($name, 'renew'), ['duration' => $years, 'year' => $until->copy()->utc()->year]);
    }

    private static function day(mixed $said): ?Carbon
    {
        return is_numeric($said) && $said > 0 ? Carbon::createFromTimestampUTC((int) ($said > 1e11 ? $said / 1000 : $said)) : null;
    }

    public function info(string $name): ?Info
    {
        try {
            $one = $this->send('GET', self::at($name))['domain_info'] ?? throw new Unsure('Dynadot told nothing about the domain.');
        } catch (Refused $e) {
            if ($e->reason !== 'gone') {
                throw $e;
            }

            return $this->comes($name);
        }
        $hosts = array_values(array_filter(array_map(fn (array $one): string => strtolower((string) ($one['server_name'] ?? '')), $one['glue_info']['nameserver_list'] ?? [])));
        $until = self::day($one['expiration_date'] ?? null);

        return new Info($until ? Info::LIVE : Info::WAIT, $until, self::day($one['registration_date'] ?? null), isset($one['locked']) ? strcasecmp((string) $one['locked'], 'yes') === 0 : null, $hosts);
    }

    private function comes(string $name): ?Info
    {
        try {
            $all = $this->send('GET', self::at($name, 'transfer_status?transfer_type=transfer_in'))['domain_transfer_status_list'] ?? [];
        } catch (Refused $e) {
            if ($e->reason === 'gone') {
                return null;
            }
            throw $e;
        }
        $one = collect($all)->sortByDesc(fn (array $one): float => (float) ($one['order_created_date'] ?? 0))->first();
        $is = (string) ($one['transfer_status'] ?? '');
        $why = (string) ($one['failed_reason'] ?? '');

        return match (true) {
            ! $one, (bool) preg_match('/complete|transferr?ed|success/i', $is) => null,
            (bool) preg_match('/fail|cancel|reject|refus|den(y|ied)|expire/i', $is) => new Info(Info::FAILED, why: trim("$is: $why", ': ')),
            default => new Info(Info::MOVING),
        };
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('PUT', self::at($name, 'nameservers'), ['nameserver_list' => $hosts]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('PUT', self::at($name, 'domain_lock'), ['lock' => $on]);
    }

    public function code(string $name): ?string
    {
        return (string) ($this->send('GET', self::at($name, 'transfer_auth_code'))['auth_code'] ?? '') ?: throw new Unsure('Dynadot gave no code.');
    }

    public function stop(string $name): void
    {
        $this->settle($name, false);
        $this->send('PUT', self::at($name, 'renew_option'), ['renew_option' => 'reset']);
    }

    public function owner(string $name, array $owner): void
    {
        $this->belongs($name, $this->person($owner));
    }

    public function all(): iterable
    {
        return array_map(fn (array $one): string => strtolower((string) $one['domain_name']), $this->send('GET', '/domains')['domain_info_list'] ?? []);
    }

    /** @return ?array{ttl: int, rows: list<array{raw: array, row: array}>} */
    private function raw(string $name): ?array
    {
        $glue = $this->send('GET', self::at($name, 'records'))['glue_info'] ?? throw new Unsure('Dynadot told nothing about the records.');
        // Their own pages and the plain start can be replaced by records. Other name servers and a redirect are somebody's wish.
        if (preg_match('/NAME_?SERVER|FORWARD/i', (string) ($glue['glue_type'] ?? ''))) {
            return null;
        }
        $ttl = (int) ($glue['ttl'] ?? 0) ?: 300;
        $rows = [];
        foreach ([...($glue['dns_main_list'] ?? []), ...($glue['dns_sub_list'] ?? [])] as $one) {
            $type = strtoupper((string) ($one['record_type'] ?? ''));
            $value = (string) ($one['record_value1'] ?? '');
            $rows[] = ['raw' => $one, 'row' => ['name' => self::less((string) ($one['sub_host'] ?? ''), $name), 'type' => $type, 'value' => in_array($type, ['TXT', 'CAA'], true) ? $value : rtrim($value, '.'), 'ttl' => $ttl, 'prio' => $type === 'MX' ? (int) ($one['record_value2'] ?? 0) : 0]];
        }

        return ['ttl' => $ttl, 'rows' => $rows];
    }

    public function records(string $name): ?array
    {
        $all = $this->raw($name);

        return $all ? array_column($all['rows'], 'row') : null;
    }

    /** They take all records in one piece, with one time to live. What we do not change goes back exactly as it came. */
    public function write(string $name, array $had, array $new): void
    {
        $all = $this->raw($name) ?? throw new Refused('cannot');
        [$gone, $come] = Records::change($had, $new);
        if (! $gone && ! $come) {
            return;
        }
        $left = $all['rows'];
        foreach ($gone as $old) {
            $at = array_key_first(array_filter($left, fn (array $one): bool => $one['row'] === $old)) ?? throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            unset($left[$at]);
        }
        $lists = ['dns_main_list' => [], 'dns_sub_list' => []];
        foreach ($left as $one) {
            $lists[$one['row']['name'] === '@' ? 'dns_main_list' : 'dns_sub_list'][] = $one['raw'];
        }
        foreach ($come as $one) {
            in_array($one['type'], self::KEEPS, true) || throw new Refused('cannot', "Records of the type {$one['type']} are set at Dynadot itself.");
            $lists[$one['name'] === '@' ? 'dns_main_list' : 'dns_sub_list'][] = ['record_type' => strtolower($one['type']), 'record_value1' => $one['value']] + ($one['type'] === 'MX' ? ['record_value2' => (string) $one['prio']] : []) + ($one['name'] === '@' ? [] : ['sub_host' => $one['name']]);
        }
        $this->send('POST', self::at($name, 'records'), ['glue_type' => 'DNS', 'ttl' => (string) min([$all['ttl'], ...array_column($come, 'ttl')])] + $lists);
    }
}
