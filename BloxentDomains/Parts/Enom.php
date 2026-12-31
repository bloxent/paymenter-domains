<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use SimpleXMLElement;

/** api.enom.com/docs */
class Enom extends Registrar
{
    use Xml;

    private const array TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private function send(string $command, string $name = '', array $with = []): SimpleXMLElement
    {
        $who = $name === '' ? [] : array_combine(['SLD', 'TLD'], self::parts($name));
        $xml = $this->post('Enom', config('bxdomains.base') ?? ($this->test() ? 'https://resellertest.enom.com/interface.asp' : 'https://reseller.enom.com/interface.asp'), ['command' => $command, 'uid' => $this->is('user'), 'pw' => $this->is('secret'), 'responsetype' => 'xml'] + $who + $with);
        if (! isset($xml->ErrCount)) {
            throw new Unsure('Enom gave half an answer.');
        }
        $code = (int) (self::all_of($xml, 'RRPCode')[0] ?? 200);
        if ((int) $xml->ErrCount === 0 && ($code < 400 || $command === 'Check')) {
            return $xml;
        }
        $number = (string) (self::all_of($xml, 'ResponseNumber')[0] ?? '');
        $text = trim((string) ($xml->errors->Err1 ?? $xml->Err1 ?? '')) ?: trim((string) (self::all_of($xml, 'RRPText')[0] ?? ''));
        $says = "Enom $code $number: $text";
        throw match (true) {
            $code === 546 || str_starts_with($number, '5') || self::money($text) => new Refused('credit', $says),
            $code === 554 || $code === 540 => new Refused('taken', $says),
            // Twice in a day is most of all a repetition: look at the date first.
            $code === 555, in_array($code, [421, 549], true), str_starts_with($number, '6') => new Unsure($says),
            str_starts_with($number, '4') || (bool) preg_match('/not permitted from this ip|invalid client ip|bad user name/i', $text) => new Refused('setup', $says),
            (bool) preg_match('/domain name not found|not found in (your|the) account/i', $text) => new Refused('gone', $says),
            $code === 552 => new Refused('locked', $says),
            str_starts_with($number, '3') => new Refused('data', $says),
            default => new Refused('no', $says),
        };
    }

    public function can(string $what): bool
    {
        return true;
    }

    public function hello(): string
    {
        return 'Enom lets us in. Your balance: '.(self::all_of($this->send('GetBalance'), 'AvailableBalance')[0] ?? '?').'.';
    }

    public function asks(string $ending): bool
    {
        foreach (self::all_of($this->send('GetExtAttributes', '', ['TLD' => $ending]), 'Attribute') as $one) {
            if ((string) $one->Required === '1') {
                return true;
            }
        }

        return false;
    }

    public function check(array $names): array
    {
        $out = [];
        foreach (array_slice($names, 0, 30) as $name) {
            $xml = $this->send('Check', $name, ['version' => 2, 'includeprice' => 1, 'includeproperties' => 1, 'includeeap' => 1]);
            $one = self::all_of($xml, 'Domain')[0] ?? null;
            $code = (int) ($one?->RRPCode ?? 0);
            if (in_array($code, [210, 211], true)) {
                $out[$name] = ['free' => $code === 210, 'dear' => self::yes($one->IsPremium) || self::yes($one->IsEAP), 'cost' => null, 'money' => null];
            }
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $out = [];
        foreach ($endings as $ending) {
            $its = ['register' => null, 'renew' => null, 'transfer' => null, 'money' => 'USD'];
            foreach (['register' => 10, 'renew' => 16, 'transfer' => 19] as $what => $type) {
                try {
                    $xml = $this->send('PE_GetResellerPrice', '', ['ProductType' => $type, 'TLD' => $ending, 'Years' => 1]);
                } catch (Refused $e) {
                    if (in_array($e->reason, ['setup', 'slow'], true)) {
                        throw $e;
                    }

                    continue;
                }
                $price = trim((string) (self::all_of($xml, 'price')[0] ?? ''));
                $its[$what] = is_numeric($price) && self::yes(self::all_of($xml, 'productenabled')[0] ?? 'true') ? (float) $price : null;
            }
            $its['register'] === null || $out[$ending] = $its;
        }

        return $out;
    }

    private static function person(array $owner): array
    {
        return ['RegistrantFirstName' => $owner['first'], 'RegistrantLastName' => $owner['last'], 'RegistrantAddress1' => "{$owner['street']} {$owner['number']}", 'RegistrantCity' => $owner['city'], 'RegistrantStateProvince' => $owner['state'], 'RegistrantStateProvinceChoice' => $owner['country'] === 'US' ? 'S' : 'P', 'RegistrantPostalCode' => $owner['zip'], 'RegistrantCountry' => $owner['country'], 'RegistrantEmailAddress' => $owner['mail'], 'RegistrantPhone' => $owner['phone']]
            + ($owner['company'] !== '' ? ['RegistrantOrganizationName' => $owner['company'], 'RegistrantJobTitle' => 'Owner'] : []);
    }

    private static function numbered(array $hosts): array
    {
        $out = [];
        foreach (array_values($hosts) as $at => $host) {
            $out['NS'.($at + 1)] = $host;
        }

        return $out;
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $this->send('Purchase', $name, ['NumYears' => $years, 'RenewName' => 0, 'UnLockRegistrar' => 0, 'AllowQueuing' => 0] + self::person($owner) + ($hosts ? self::numbered($hosts) : ['UseDNS' => 'default']));
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        [$first, $rest] = self::parts($name);
        $this->send('TP_CreateOrder', '', ['OrderType' => 'Autoverification', 'DomainCount' => 1, 'SLD1' => $first, 'TLD1' => $rest, 'AuthInfo1' => $code, 'Lock' => 1, 'Renew' => 0] + self::person($owner));
    }

    /** Within a day they refuse a second one by themselves, as long as nobody sends their word for "again". */
    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('Extend', $name, ['NumYears' => $years]);
    }

    public function info(string $name): ?Info
    {
        try {
            $xml = $this->send('GetDomainInfo', $name);
        } catch (Refused $e) {
            if ($e->reason === 'gone') {
                return $this->moving($name);
            }
            throw $e;
        }
        $until = trim((string) (self::all_of($xml, 'expiration')[0] ?? ''));
        if ($until === '') {
            return $this->moving($name);
        }
        $lock = self::all_of($this->send('GetRegLock', $name), 'reg-lock')[0] ?? null;
        $hosts = array_map(fn ($one): string => strtolower(trim((string) $one)), $xml->xpath("//*[local-name()='entry'][@name='dnsserver']//*[local-name()='dns']") ?: []);

        return new Info(Info::LIVE, Carbon::parse($until, 'UTC'), null, $lock === null ? null : self::yes($lock), $hosts);
    }

    private function moving(string $name): ?Info
    {
        try {
            $xml = $this->send('TP_GetOrdersByDomain', $name);
        } catch (Refused $e) {
            if (in_array($e->reason, ['setup', 'slow'], true)) {
                throw $e;
            }

            return null;
        }
        $last = null;
        foreach (self::all_of($xml, 'transferorderdetailid') as $one) {
            $last = max((int) $last, (int) $one);
        }
        if (! $last) {
            return null;
        }
        $state = (int) (self::all_of($this->send('TP_GetOrderDetail', '', ['TransferOrderDetailID' => $last]), 'statusid')[0] ?? -1);

        return match (true) {
            $state === 5 => null,
            in_array($state, [0, 3, 6, 7, 9, 10, 11, 12, 13, 14, 28, 29, 35, 100], true) => new Info(Info::MOVING),
            in_array($state, [2, 4, 8, ...range(15, 27), ...range(30, 34), 36, 37, 45, 101], true) => new Info(Info::FAILED, null, null, null, [], "Enom, state $state"),
            default => throw new Unsure("Enom has a state $state that nobody explained."),
        };
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('ModifyNS', $name, self::numbered($hosts));
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('SetRegLock', $name, ['UnlockRegistrar' => $on ? 0 : 1]);
    }

    public function code(string $name): ?string
    {
        $this->send('SynchAuthInfo', $name, ['EmailEPP' => 'True', 'RunSynchAutoInfo' => 'True']);

        return null;
    }

    public function stop(string $name): void
    {
        $this->send('SetRenew', $name, ['RenewFlag' => 0]);
    }

    public function owner(string $name, array $owner): void
    {
        $this->send('Contacts', $name, ['ContactType' => 'REGISTRANT'] + self::person($owner));
    }

    /** @return list<array> */
    private function rows(string $name): array
    {
        $rows = [];
        foreach (self::all_of($this->send('GetHosts', $name), 'host') as $one) {
            if (! isset($one->type)) {
                continue;
            }
            $type = strtoupper((string) $one->type);
            $rows[] = ['name' => strtolower((string) $one->name) ?: '@', 'type' => $type, 'value' => $type === 'TXT' ? (string) $one->address : rtrim((string) $one->address, '.'), 'ttl' => 3600, 'prio' => $type === 'MX' ? (int) $one->mxpref : 0];
        }

        return $rows;
    }

    public function records(string $name): ?array
    {
        return array_filter($this->info($name)?->hosts ?? [], fn (string $one): bool => str_ends_with(rtrim($one, '.'), '.name-services.com')) ? $this->rows($name) : null;
    }

    public function write(string $name, array $had, array $new): void
    {
        [$gone, $come] = Records::change($had, $new);
        if (! $gone && ! $come) {
            return;
        }
        if (array_filter($come, fn (array $one): bool => ! in_array($one['type'], self::TYPES, true))) {
            throw new Refused('cannot', 'Enom takes no records of this kind through this command.');
        }
        $rows = $this->rows($name);
        foreach ($gone as $one) {
            $at = array_search($one, $rows, true);
            $at !== false || throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            array_splice($rows, $at, 1);
        }
        $rows = [...$rows, ...$come];
        count($rows) <= 50 || throw new Refused('cannot', 'Enom takes 50 records.');
        $send = [];
        foreach ($rows as $at => $one) {
            $at++;
            $send += ["HostName$at" => $one['name'], "RecordType$at" => $one['type'], "Address$at" => in_array($one['type'], ['CNAME', 'MX'], true) ? "{$one['value']}." : $one['value']] + ($one['type'] === 'MX' ? ["MXPref$at" => $one['prio']] : []);
        }
        $this->send('SetHosts', $name, $send);
    }
}
