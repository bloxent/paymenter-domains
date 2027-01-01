<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;

/** Internet.bs, the interface for resellers */
class InternetBs extends Registrar
{
    use Json;

    private const array ASKS = ['asia', 'fr', 're', 'pm', 'tf', 'wf', 'yt', 'it', 'us', 'eu', 'de', 'uk', 'co.uk', 'org.uk', 'me.uk', 'nl', 'es', 'be', 'ca', 'au', 'com.au', 'pt', 'se', 'no', 'pl', 'ru', 'cn', 'jp'];

    private function send(string $what, array $with = []): array
    {
        $base = config('bxdomains.base') ?? ($this->test() ? 'https://testapi.internet.bs' : 'https://api.internet.bs');
        $answer = $this->ask('Internet.bs', fn ($http) => $http->asForm()->post("$base/$what", ['ApiKey' => $this->is('secret'), 'Password' => $this->is('code'), 'ResponseFormat' => 'JSON'] + $with));
        $said = array_change_key_case((array) $answer->json());
        $one = array_change_key_case((array) ($said['product'][0] ?? []));
        $state = strtoupper((string) ($said['status'] ?? $one['status'] ?? ''));
        if ($state === 'FAILURE' || strtoupper((string) ($one['status'] ?? '')) === 'FAILURE') {
            $text = (string) ($one['message'] ?? $said['message'] ?? '');
            throw new Refused(self::means($text), 'Internet.bs '.($one['code'] ?? $said['code'] ?? '').": $text");
        }
        if ($state === '' || ! $answer->successful()) {
            throw new Unsure("Internet.bs answered with {$answer->status()}.");
        }

        return ['status' => $state] + $said;
    }

    public function can(string $what): bool
    {
        return ! in_array($what, ['records', 'prices'], true);
    }

    public function hello(): string
    {
        $this->send('Account/Balance/Get');

        return 'Internet.bs lets us in.';
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, self::ASKS, true);
    }

    /** One question for each name. */
    public function check(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            try {
                $said = $this->send('Domain/Check', ['Domain' => $name]);
            } catch (Refused $e) {
                if (in_array($e->reason, ['slow', 'setup'], true)) {
                    throw $e;
                }

                continue;
            }
            if (in_array($said['status'], ['AVAILABLE', 'UNAVAILABLE'], true)) {
                $dear = (string) json_encode($said['price']['ispremium'] ?? $said['ispremium'] ?? $said['premium'] ?? false);
                $out[$name] = ['free' => $said['status'] === 'AVAILABLE', 'dear' => (bool) preg_match('/true|yes|1/i', $dear), 'cost' => null, 'money' => null];
            }
        }

        return $out;
    }

    private static function person(array $owner): array
    {
        $out = [];
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $as) {
            foreach (['FirstName' => $owner['first'], 'LastName' => $owner['last'], 'Email' => $owner['mail'], 'PhoneNumber' => $owner['phone'], 'Street' => "{$owner['street']} {$owner['number']}", 'City' => $owner['city'], 'PostalCode' => $owner['zip'], 'CountryCode' => $owner['country']] + ($owner['company'] !== '' ? ['Organization' => $owner['company']] : []) as $key => $value) {
                $out["{$as}_$key"] = $value;
            }
        }

        return $out;
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $this->send('Domain/Create', ['Domain' => $name, 'Period' => "{$years}Y"] + self::person($owner) + ($hosts ? ['Ns_list' => implode(',', $hosts)] : []));
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $this->send('Domain/Transfer/Initiate', ['Domain' => $name, 'transferAuthInfo' => $code] + self::person($owner));
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('Domain/Renew', ['Domain' => $name, 'Period' => "{$years}Y"]);
    }

    /** They name no number for "not yours". So a no is only believed when the name is missing in the list of all domains, too. */
    public function info(string $name): ?Info
    {
        try {
            $one = $this->send('Domain/Info', ['Domain' => $name]);
        } catch (Refused $e) {
            if (in_array($e->reason, ['slow', 'setup'], true)) {
                throw $e;
            }
            if (in_array($name, $this->all(), true)) {
                throw new Unsure($e->getMessage());
            }

            return null;
        }
        $day = fn (string $key): ?Carbon => preg_match('#^(\d{4})[/-](\d\d)[/-](\d\d)#', (string) ($one[$key] ?? ''), $m) ? Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, 'UTC') : null;
        $until = $day('expirationdate');
        $is = (string) ($one['domainstatus'] ?? '');
        $state = match (true) {
            (bool) preg_match('/transfer/i', $is) => Info::MOVING,
            ! $until, (bool) preg_match('/pending/i', $is) => Info::WAIT,
            default => Info::LIVE,
        };
        $lock = strtolower((string) ($one['registrarlock'] ?? ''));

        return new Info($state, $until, $day('registrationdate'), $lock === '' ? null : in_array($lock, ['enabled', 'yes', 'on', 'locked'], true), array_values(array_map(fn ($one): string => strtolower((string) $one), array_filter((array) ($one['nameserver'] ?? []), is_scalar(...)))));
    }

    /** @return list<string> */
    public function all(): array
    {
        $said = $this->send('Domain/List', ['CompactList' => 'yes']);
        $all = [];
        $list = (array) ($said['domain'] ?? []);
        array_walk_recursive($list, function ($one) use (&$all): void {
            is_string($one) && str_contains($one, '.') && $all[] = strtolower($one);
        });
        if (isset($said['domaincount']) && (int) $said['domaincount'] > count($all)) {
            throw new Unsure('Internet.bs gave only a part of the list.');
        }

        return $all;
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('Domain/Update', ['Domain' => $name, 'Ns_list' => implode(',', $hosts)]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('Domain/RegistrarLock/'.($on ? 'Enable' : 'Disable'), ['Domain' => $name]);
    }

    public function code(string $name): ?string
    {
        return (string) ($this->send('Domain/Info', ['Domain' => $name])['transferauthinfo'] ?? '') ?: throw new Refused('cannot', 'Internet.bs shows no code for this domain.');
    }

    public function stop(string $name): void
    {
        throw new Refused('cannot', 'Turn off the renewal in your account at Internet.bs.');
    }

    public function owner(string $name, array $owner): void
    {
        $this->send('Domain/Update', ['Domain' => $name] + self::person($owner));
    }
}
