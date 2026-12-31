<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** inwx.de/en/help/apidoc, JSON */
class Inwx extends Registrar
{
    private const array REASONS = [2104 => 'credit', 2105 => 'cannot', 2106 => 'locked', 2200 => 'setup', 2201 => 'setup', 2202 => 'code', 2302 => 'taken', 2303 => 'gone', 2304 => 'locked', 2502 => 'slow', 2003 => 'data', 2004 => 'data', 2005 => 'data'];

    private const array HOSTS = ['ns.inwx.de', 'ns2.inwx.de'];

    private ?CookieJar $jar = null;

    private function base(): string
    {
        return config('bxdomains.base') ?? ($this->test() ? 'https://api.ote.domrobot.com/jsonrpc/' : 'https://api.domrobot.com/jsonrpc/');
    }

    private function send(string $method, array $with = []): array
    {
        if (! $this->jar) {
            $this->jar = new CookieJar;
            try {
                $in = $this->ask('account.login', ['user' => $this->is('user'), 'pass' => $this->is('secret'), 'lang' => 'en']);
                if (! in_array($in['tfa'] ?? '0', ['0', 0, '', null, false], true)) {
                    $this->ask('account.unlock', ['tan' => self::tan($this->is('code'))]);
                }
            } catch (Refused $e) {
                $this->jar = null;
                throw new Refused($e->reason === 'slow' ? 'slow' : 'setup', $e->getMessage());
            } catch (Unsure $e) {
                $this->jar = null;
                throw $e;
            }
        }

        return $this->ask($method, $with);
    }

    private function ask(string $method, array $with): array
    {
        try {
            $answer = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(8)->timeout(50)->withOptions(['cookies' => $this->jar])->post($this->base(), ['method' => $method, 'params' => (object) $with]);
        } catch (ConnectionException) {
            throw new Unsure('INWX did not answer.');
        }
        $code = $answer->json('code');
        if (! is_int($code) || in_array($code, [2400, 2500], true)) {
            throw new Unsure('INWX answered with '.($code ?? $answer->status()).'.');
        }
        if ($code >= 2000) {
            throw new Refused(self::REASONS[$code] ?? 'no', trim("INWX $code: ".$answer->json('msg').' '.$answer->json('reason')));
        }

        return (array) $answer->json('resData');
    }

    /** The six digits of an app, out of its secret. */
    public static function tan(string $secret, ?int $time = null): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[^a-z2-7]/i', '', $secret))) as $one) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $one)), 5, '0', STR_PAD_LEFT);
        }
        $key = implode('', array_map(fn (string $byte): string => chr(bindec($byte)), array_filter(str_split($bits, 8), fn (string $byte): bool => strlen($byte) === 8)));
        $hash = hash_hmac('sha1', pack('J', intdiv($time ?? time(), 30)), $key, true);
        $at = ord($hash[19]) & 15;

        return str_pad((string) ((unpack('N', substr($hash, $at, 4))[1] & 0x7FFFFFFF) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        $this->send('account.info');

        return 'INWX lets us in.';
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, ['us', 'es', 'ca', 'com.es', 'nom.es', 'org.es'], true);
    }

    public function check(array $names): array
    {
        $out = [];
        foreach ($this->send('domain.check', ['domain' => array_values($names), 'wide' => 2])['domain'] ?? [] as $one) {
            // Neither free nor taken means that nobody knows.
            if (in_array((int) ($one['avail'] ?? -1), [0, 1], true)) {
                $out[strtolower((string) $one['domain'])] = ['free' => (int) $one['avail'] === 1, 'dear' => ! empty($one['premium']), 'cost' => null, 'money' => null];
            }
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $out = [];
        foreach (array_chunk($endings, 100) as $some) {
            foreach ($this->send('domain.getPrices', ['vat' => false, 'tld' => $some, 'pagelimit' => 200])['price'] ?? [] as $one) {
                $out[strtolower(ltrim((string) $one['tld'], '.'))] = ['register' => (float) $one['createPrice'], 'renew' => (float) $one['renewalPrice'], 'transfer' => (float) ($one['transferPrice'] ?? 0), 'money' => (string) $one['currency']];
            }
        }

        return array_intersect_key($out, array_flip($endings));
    }

    private function person(array $owner): int
    {
        return (int) Handle::for($this->account, Owner::hash($owner + ['at' => $this->base().' '.$this->is('user')]), fn (): string => (string) ($this->send('contact.create', array_filter([
            'type' => $owner['company'] !== '' ? 'ORG' : 'PERSON', 'name' => "{$owner['first']} {$owner['last']}", 'org' => $owner['company'], 'street' => "{$owner['street']} {$owner['number']}", 'city' => $owner['city'],
            'pc' => $owner['zip'], 'sp' => $owner['state'], 'cc' => $owner['country'], 'voice' => $owner['phone'], 'email' => $owner['mail'],
        ], fn (string $one): bool => $one !== ''))['id'] ?? throw new Unsure('INWX named no contact.')));
    }

    private static function ends(string $name): string
    {
        return str_ends_with($name, '.at') ? 'AUTODELETE' : 'AUTOEXPIRE';
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $who = $this->person($owner);
        $hosts || $this->zone($name);
        $this->send('domain.create', ['domain' => $name, 'period' => "{$years}Y", 'registrant' => $who, 'admin' => $who, 'tech' => $who, 'billing' => $who, 'ns' => $hosts ?: self::HOSTS, 'renewalMode' => self::ends($name)]);
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $who = $this->person($owner);
        $this->send('domain.transfer', ['domain' => $name, 'authCode' => $code, 'registrant' => $who, 'admin' => $who, 'tech' => $who, 'billing' => $who, 'renewalMode' => self::ends($name)] + ($hosts ? ['ns' => $hosts] : ['nsTakeover' => true]));
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('domain.renew', ['domain' => $name, 'period' => "{$years}Y", 'expiration' => $until->copy()->utc()->toDateString()]);
    }

    public function info(string $name): ?Info
    {
        try {
            $one = $this->send('domain.info', ['domain' => $name, 'wide' => 1]);
        } catch (Refused $e) {
            if ($e->reason === 'gone') {
                return null;
            }
            throw $e;
        }
        $day = function (string $key) use ($one): ?Carbon {
            $is = $one[$key] ?? null;
            $is = is_array($is) ? ($is['timestamp'] ?? $is['scalar'] ?? null) : $is;

            return $is ? (is_numeric($is) ? Carbon::createFromTimestampUTC((int) $is) : Carbon::parse((string) $is, 'UTC')) : null;
        };
        $says = strtoupper((string) ($one['status'] ?? ''));
        // Theirs means "moved away" with this word.
        if (str_contains($says, 'TRANSFER SUCCESSFUL') || str_contains($says, 'DELETE SUCCESSFUL')) {
            return null;
        }
        $state = match (true) {
            $says === 'OK' => Info::LIVE,
            str_contains($says, 'TRANSFER') && preg_match('/FAILED|CANCEL/', $says) === 1 => Info::FAILED,
            str_contains($says, 'TRANSFER') => Info::MOVING,
            $day('exDate') !== null => Info::LIVE,
            default => Info::WAIT,
        };

        return new Info($state, $day('exDate'), $day('crDate'), isset($one['transferLock']) ? (bool) $one['transferLock'] : null, array_values((array) ($one['ns'] ?? [])), $state === Info::FAILED ? $says : '');
    }

    private function set(string $name, array $what): void
    {
        $this->send('domain.update', ['domain' => $name] + $what);
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->set($name, ['ns' => array_values($hosts)]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->set($name, ['transferLock' => (int) $on]);
    }

    public function code(string $name): ?string
    {
        return ($this->send('domain.info', ['domain' => $name, 'wide' => 1])['authCode'] ?? '') ?: throw new Refused('locked', 'INWX shows no code for this domain.');
    }

    public function stop(string $name): void
    {
        $this->set($name, ['renewalMode' => self::ends($name)]);
    }

    public function owner(string $name, array $owner): void
    {
        $this->set($name, ['registrant' => $this->person($owner)]);
    }

    private function zone(string $name): void
    {
        try {
            $this->send('nameserver.create', ['domain' => $name, 'type' => 'MASTER', 'ns' => self::HOSTS]);
        } catch (Refused $e) {
            $e->reason === 'taken' || throw $e;
        }
    }

    private function raw(string $name): array
    {
        try {
            return $this->send('nameserver.info', ['domain' => $name])['record'] ?? [];
        } catch (Refused $e) {
            if ($e->reason === 'gone') {
                return [];
            }
            throw $e;
        }
    }

    private function short(array $one, string $name): array
    {
        return ['name' => self::less((string) $one['name'], $name), 'type' => (string) $one['type'], 'value' => $one['type'] === 'TXT' ? (string) $one['content'] : rtrim((string) $one['content'], '.'), 'ttl' => (int) ($one['ttl'] ?? 3600), 'prio' => (int) ($one['prio'] ?? 0)];
    }

    private static function shown(array $one, string $name): bool
    {
        return $one['type'] !== 'SOA' && ! ($one['type'] === 'NS' && self::less((string) $one['name'], $name) === '@');
    }

    public function records(string $name): ?array
    {
        if (! array_filter($this->info($name)?->hosts ?? [], fn (string $one): bool => (bool) preg_match('/\.inwx\.(de|com|net|eu)$/i', rtrim($one, '.')))) {
            return null;
        }

        return array_values(array_map(fn (array $one): array => $this->short($one, $name), array_filter($this->raw($name), fn (array $one): bool => self::shown($one, $name))));
    }

    /** Single records only. One that changes keeps its number, so nothing is missing in between. */
    public function write(string $name, array $had, array $new): void
    {
        [$gone, $come] = Records::change($had, $new);
        $ids = [];
        foreach ($this->raw($name) as $one) {
            $ids[json_encode($this->short($one, $name))][] = $one['id'];
        }
        $this->zoneIf($name, ! $ids && $come !== []);
        $send = fn (array $one): array => ['type' => $one['type'], 'content' => $one['value'], 'name' => $one['name'] === '@' ? $name : "{$one['name']}.$name", 'ttl' => $one['ttl'], 'prio' => $one['prio']];
        foreach ($gone as $at => $old) {
            $same = json_encode($old);
            $id = ($ids[$same] ?? []) ? array_shift($ids[$same]) : throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            $pair = array_key_first(array_filter($come, fn (array $one): bool => $one['name'] === $old['name'] && $one['type'] === $old['type']));
            if ($pair !== null) {
                $this->send('nameserver.updateRecord', ['id' => $id] + $send($come[$pair]));
                unset($come[$pair]);
            } else {
                $this->send('nameserver.deleteRecord', ['id' => $id]);
            }
        }
        foreach ($come as $one) {
            $this->send('nameserver.createRecord', ['domain' => $name] + $send($one));
        }
    }

    private function zoneIf(string $name, bool $missing): void
    {
        $missing && $this->zone($name);
    }
}
