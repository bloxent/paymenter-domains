<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use SimpleXMLElement;

/** github.com/namecheap/go-namecheap-sdk, docs/namecheap-api-v2.md */
class Namecheap extends Registrar
{
    use Xml;

    /** Only these can be moved to them through the interface. */
    private const array MOVES = ['biz', 'ca', 'cc', 'co', 'com', 'com.es', 'com.pe', 'es', 'in', 'info', 'me', 'mobi', 'net', 'net.pe', 'nom.es', 'org', 'org.es', 'org.pe', 'pe', 'tv', 'us'];

    private const array ASKS = ['us', 'eu', 'de', 'co.uk', 'org.uk', 'me.uk', 'fr', 'ca', 'es', 'com.es', 'nom.es', 'org.es'];

    private function send(string $command, array $with = []): SimpleXMLElement
    {
        $xml = $this->post('Namecheap', config('bxdomains.base') ?? ($this->test() ? 'https://api.sandbox.namecheap.com/xml.response' : 'https://api.namecheap.com/xml.response'), [
            'ApiUser' => $this->is('user'), 'ApiKey' => $this->is('secret'), 'UserName' => $this->is('user'), 'ClientIp' => $this->is('ip'), 'Command' => "namecheap.$command",
        ] + $with);
        if (strtoupper((string) $xml['Status']) === 'OK') {
            return $xml;
        }
        $error = self::all_of($xml, 'Error')[0] ?? null;
        $number = (string) ($error['Number'] ?? '');
        $text = trim((string) $error);
        $says = "Namecheap $number: $text";
        throw match (true) {
            in_array($number, ['2019166', '2016166', '3016166'], true) => new Refused('gone', $says),
            self::money($text) => new Refused('credit', $says),
            $number === '4011103' || str_starts_with($number, '1') => new Refused('setup', $says),
            $number === '2011322' => new Refused('data', $says),
            // Somebody behind them failed: it can have happened all the same.
            $number === '' || str_starts_with($number, '3') || str_starts_with($number, '5') => new Unsure($says),
            default => new Refused('no', $says),
        };
    }

    public function can(string $what): bool
    {
        return $what !== 'code';
    }

    public function hello(): string
    {
        return 'Namecheap lets us in. Your balance: '.(self::all_of($this->send('users.getBalances'), 'UserGetBalancesResult')[0]['AvailableBalance'] ?? '?').'.';
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, self::ASKS, true);
    }

    public function check(array $names): array
    {
        $out = [];
        foreach (array_chunk($names, 50) as $some) {
            foreach (self::all_of($this->send('domains.check', ['DomainList' => implode(',', $some)]), 'DomainCheckResult') as $one) {
                if ((string) ($one['ErrorNo'] ?? '0') === '0') {
                    $out[strtolower((string) $one['Domain'])] = ['free' => self::yes($one['Available']), 'dear' => self::yes($one['IsPremiumName']), 'cost' => null, 'money' => null];
                }
            }
        }

        return $out;
    }

    public function prices(array $endings): array
    {
        $out = [];
        $want = array_flip($endings);
        foreach (['register', 'renew', 'transfer'] as $what) {
            $xml = $this->send('users.getPricing', ['ProductType' => 'DOMAIN', 'ActionName' => strtoupper($what)] + (count($endings) === 1 ? ['ProductName' => $endings[0]] : []));
            foreach (self::all_of($xml, 'Product') as $product) {
                $ending = strtolower((string) $product['Name']);
                foreach (isset($want[$ending]) ? $product->children() : [] as $price) {
                    if ((string) $price['Duration'] === '1' && strtoupper((string) $price['DurationType']) === 'YEAR') {
                        $out[$ending] = ($out[$ending] ?? ['register' => null, 'renew' => null, 'transfer' => null]) + ['money' => (string) $price['Currency']];
                        $out[$ending][$what] = round((float) $price['YourPrice'] + (float) ($price['YourAdditonalCost'] ?? $price['AdditionalCost'] ?? 0), 2);
                    }
                }
            }
        }

        return $out;
    }

    private static function person(array $owner): array
    {
        $its = ['FirstName' => $owner['first'], 'LastName' => $owner['last'], 'Address1' => "{$owner['street']} {$owner['number']}", 'City' => $owner['city'], 'StateProvince' => $owner['state'] !== '' ? $owner['state'] : $owner['city'], 'PostalCode' => $owner['zip'], 'Country' => $owner['country'], 'Phone' => $owner['phone'], 'EmailAddress' => $owner['mail']]
            + ($owner['company'] !== '' ? ['OrganizationName' => $owner['company']] : []);
        $all = [];
        foreach (['Registrant', 'Tech', 'Admin', 'AuxBilling'] as $as) {
            foreach ($its as $key => $value) {
                $all[$as.$key] = $value;
            }
        }

        return $all;
    }

    private static function done(SimpleXMLElement $xml, string $where, string $what): SimpleXMLElement
    {
        $one = self::all_of($xml, $where)[0] ?? throw new Unsure("Namecheap gave no $where.");

        return self::yes($one[$what]) ? $one : throw new Refused('no', "Namecheap did not do it ($what is false).");
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        self::done($this->send('domains.create', ['DomainName' => $name, 'Years' => $years, 'AddFreeWhoisguard' => 'yes', 'WGEnabled' => 'yes'] + self::person($owner) + ($hosts ? ['Nameservers' => implode(',', $hosts)] : [])), 'DomainCreateResult', 'Registered');
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        if (! in_array(self::parts($name)[1], self::MOVES, true)) {
            throw new Refused('cannot', 'Namecheap does not take this ending over through its interface.');
        }
        self::done($this->send('domains.transfer.create', ['DomainName' => $name, 'Years' => 1, 'EPPCode' => 'base64:'.base64_encode($code), 'AddFreeWhoisguard' => 'yes', 'WGenable' => 'yes']), 'DomainTransferCreateResult', 'Transfer');
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        self::done($this->send('domains.renew', ['DomainName' => $name, 'Years' => $years]), 'DomainRenewResult', 'Renew');
    }

    private function listed(string $name): ?SimpleXMLElement
    {
        foreach (self::all_of($this->send('domains.getList', ['SearchTerm' => $name, 'PageSize' => 100]), 'Domain') as $one) {
            if (strtolower((string) $one['Name']) === $name) {
                return $one;
            }
        }

        return null;
    }

    public function info(string $name): ?Info
    {
        try {
            $xml = $this->send('domains.getInfo', ['DomainName' => $name]);
        } catch (Refused $e) {
            // It is also written like this while a domain is on its way here.
            if ($e->reason === 'gone' || str_contains($e->getMessage(), ' 2030166:')) {
                return $this->moving($name);
            }
            throw $e;
        }
        $one = self::all_of($xml, 'DomainGetInfoResult')[0] ?? throw new Unsure('Namecheap gave no domain.');
        if (! self::yes($one['IsOwner'])) {
            return null;
        }
        $day = fn (string $key): ?Carbon => preg_match('#^\d\d?/\d\d?/\d{4}$#', $is = trim((string) (self::all_of($xml, $key)[0] ?? ''))) ? Carbon::createFromFormat('!m/d/Y', $is, 'UTC') : null;
        $lock = self::all_of($this->send('domains.getRegistrarLock', ['DomainName' => $name]), 'DomainGetRegistrarLockResult')[0] ?? null;

        return new Info(Info::LIVE, $day('ExpiredDate'), $day('CreatedDate'), $lock ? self::yes($lock['RegistrarLockStatus']) : null, array_map(fn ($host): string => strtolower(trim((string) $host)), self::all_of($xml, 'Nameserver')));
    }

    private function moving(string $name): ?Info
    {
        foreach (['INPROGRESS' => Info::MOVING, 'CANCELLED' => Info::FAILED] as $list => $state) {
            foreach (self::all_of($this->send('domains.transfer.getList', ['ListType' => $list, 'SearchTerm' => $name, 'PageSize' => 100, 'SortBy' => 'TRANSFERDATE_DESC']), 'Transfer') as $one) {
                if (strtolower((string) ($one['Domainname'] ?? $one['DomainName'])) === $name) {
                    return new Info($state, null, null, null, [], $state === Info::FAILED ? (string) $one['Status'] : '');
                }
            }
        }

        return null;
    }

    public function hosts(string $name, array $hosts): void
    {
        [$first, $rest] = self::parts($name);
        self::done($this->send('domains.dns.setCustom', ['SLD' => $first, 'TLD' => $rest, 'Nameservers' => implode(',', $hosts)]), 'DomainDNSSetCustomResult', 'Updated');
    }

    public function lock(string $name, bool $on): void
    {
        self::done($this->send('domains.setRegistrarLock', ['DomainName' => $name, 'LockAction' => $on ? 'LOCK' : 'UNLOCK']), 'DomainSetRegistrarLockResult', 'IsSuccess');
    }

    public function code(string $name): ?string
    {
        throw new Refused('cannot', 'Namecheap gives the code only in its own panel.');
    }

    /** They have no command for it, so it is looked at instead. */
    public function stop(string $name): void
    {
        $one = $this->listed($name);
        if (! $one || self::yes($one['AutoRenew'])) {
            throw new Refused('no', 'Turn off "Auto-renew" for this domain at Namecheap: there is no command for it.');
        }
    }

    public function owner(string $name, array $owner): void
    {
        self::done($this->send('domains.setContacts', ['DomainName' => $name] + self::person($owner)), 'DomainSetContactResult', 'IsSuccess');
    }

    private function zone(string $name): SimpleXMLElement
    {
        [$first, $rest] = self::parts($name);

        return self::all_of($this->send('domains.dns.getHosts', ['SLD' => $first, 'TLD' => $rest]), 'DomainDNSGetHostsResult')[0] ?? throw new Unsure('Namecheap gave no records.');
    }

    /** @return list<array> */
    private static function rows(SimpleXMLElement $zone): array
    {
        $rows = [];
        foreach ($zone->xpath("./*[translate(local-name(),'H','h')='host']") ?: [] as $one) {
            $type = strtoupper((string) $one['Type']);
            $rows[] = ['name' => strtolower((string) $one['Name']), 'type' => $type, 'value' => in_array($type, ['TXT', 'CAA'], true) ? (string) $one['Address'] : rtrim((string) $one['Address'], '.'), 'ttl' => (int) ($one['TTL'] ?? 1800), 'prio' => $type === 'MX' ? (int) $one['MXPref'] : 0];
        }

        return $rows;
    }

    public function records(string $name): ?array
    {
        $zone = $this->zone($name);

        return self::yes($zone['IsUsingOurDNS']) ? self::rows($zone) : null;
    }

    /** They only take all of them at once: so the latest are read, and only what changed is changed in them. */
    public function write(string $name, array $had, array $new): void
    {
        [$gone, $come] = Records::change($had, $new);
        if (! $gone && ! $come) {
            return;
        }
        if (array_filter($come, fn (array $one): bool => $one['type'] === 'SRV')) {
            throw new Refused('cannot', 'Namecheap takes no SRV records through its interface.');
        }
        $zone = $this->zone($name);
        self::yes($zone['IsUsingOurDNS']) || throw new Refused('cannot', 'The records of this domain are kept somewhere else.');
        $rows = self::rows($zone);
        foreach ($gone as $one) {
            $at = array_search($one, $rows, true);
            $at !== false || throw new Refused('changed', 'The records were changed somewhere else meanwhile.');
            array_splice($rows, $at, 1);
        }
        $rows = [...$rows, ...$come];
        [$first, $rest] = self::parts($name);
        $send = ['SLD' => $first, 'TLD' => $rest];
        foreach ($rows as $at => $one) {
            $at++;
            $send += ["HostName$at" => $one['name'], "RecordType$at" => $one['type'], "Address$at" => $one['value'], "TTL$at" => min(60000, max(60, $one['ttl']))] + ($one['type'] === 'MX' ? ["MXPref$at" => $one['prio']] : []);
        }
        // Without this word they drop every MX silently.
        $was = strtoupper((string) $zone['EmailType']);
        $mail = array_filter($rows, fn (array $one): bool => $one['type'] === 'MX') ? 'MX' : ($was === 'MX' ? 'NONE' : $was);
        self::done($this->send('domains.dns.setHosts', $send + ($mail === '' ? [] : ['EmailType' => $mail])), 'DomainDNSSetHostsResult', 'IsSuccess');
    }
}
