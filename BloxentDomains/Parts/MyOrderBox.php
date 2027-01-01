<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Handle;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use Paymenter\Extensions\Servers\BloxentDomains\Word;

/** LogicBoxes, ResellerClub, NetEarthOne, Resell.biz: one interface under many names. All domains lie under one customer of yours. */
class MyOrderBox extends Registrar
{
    use Json;

    /** Here the registry wants a contact of its own kind. */
    private const array ASKS = ['us', 'ca', 'eu', 'fr', 'de', 'es', 'com.es', 'nom.es', 'org.es', 'uk', 'co.uk', 'org.uk', 'me.uk', 'nl', 'ru', 'com.ru', 'net.ru', 'org.ru', 'cn', 'com.cn', 'net.cn', 'org.cn', 'br', 'com.br', 'cl', 'co', 'com.co', 'net.co', 'nom.co', 'mx', 'com.mx', 'lat', 'nyc', 'au', 'com.au', 'net.au', 'nz', 'co.nz', 'net.nz', 'org.nz', 'asia', 'berlin', 'london', 'scot', 'tel', 'pro'];

    /** A list is said by repeating its name. */
    private static function form(array $with): string
    {
        $out = [];
        foreach ($with as $key => $value) {
            foreach ((array) $value as $one) {
                $out[] = rawurlencode($key).'='.rawurlencode(is_bool($one) ? ($one ? 'true' : 'false') : (string) $one);
            }
        }

        return implode('&', $out);
    }

    private function send(string $method, string $what, array $with = []): mixed
    {
        $base = config('bxdomains.base') ?? ($this->test() ? 'https://test.httpapi.com/api' : 'https://httpapi.com/api');
        $form = self::form(['auth-userid' => $this->is('user'), 'api-key' => $this->is('secret')] + $with);
        $answer = $this->ask('The registrar', fn ($http) => $method === 'GET' ? $http->get("$base/$what.json?$form") : $http->withBody($form, 'application/x-www-form-urlencoded')->post("$base/$what.json"));
        $said = json_decode(trim($answer->body()), true);
        if ($said === null || ! is_array($said) && ! $answer->successful()) {
            throw $answer->status() === 403 ? new Refused('setup', 'The registrar does not let this shop in. Allow its address there.') : new Unsure("The registrar answered with {$answer->status()}.");
        }
        if (is_array($said)) {
            $state = strtolower((string) ($said['status'] ?? ''));
            $text = (string) ($said['message'] ?? $said['error'] ?? $said['actionstatusdesc'] ?? '');
            if (in_array($state, ['error', 'failed'], true) || strtolower((string) ($said['actionstatus'] ?? '')) === 'failed') {
                throw new Refused(preg_match("/website doesn'?t exist|no entity found/i", $text) ? 'gone' : self::means($text), "The registrar said: $text");
            }
            // An error without a word in it is no answer.
            $answer->successful() || throw new Unsure("The registrar answered with {$answer->status()}.");
        }

        return $said;
    }

    public function can(string $what): bool
    {
        return ! in_array($what, ['records', 'prices', 'all'], true);
    }

    private function customer(): string
    {
        return ctype_digit($one = $this->is('customer')) ? $one : throw new Refused('setup', 'Write the number of the customer there under which the domains shall lie.');
    }

    public function hello(): string
    {
        $this->send('GET', 'domains/available', ['domain-name' => 'example', 'tlds' => 'com']);

        return count($this->hers()) >= 2 ? 'The registrar lets us in.' : throw new Refused('setup', 'The registrar lets us in, but this customer has no name servers there. Write two in the settings.');
    }

    public function asks(string $ending): bool
    {
        return in_array($ending, self::ASKS, true);
    }

    /** Names with signs of other alphabets need the language with them, which nobody asked for: they are not sold. */
    public function check(array $names): array
    {
        $by = $out = [];
        foreach ($names as $name) {
            [$first, $ending] = explode('.', $name, 2);
            str_starts_with($first, 'xn--') || $by[$first][] = $ending;
        }
        foreach ($by as $first => $endings) {
            foreach ((array) $this->send('GET', 'domains/available', ['domain-name' => (string) $first, 'tlds' => $endings]) as $name => $one) {
                if (in_array($is = $one['status'] ?? '', ['available', 'regthroughus', 'regthroughothers'], true)) {
                    $out[strtolower((string) $name)] = ['free' => $is === 'available', 'dear' => ! empty($one['costHash']), 'cost' => null, 'money' => null];
                }
            }
        }

        return $out;
    }

    private function person(array $owner): string
    {
        $who = $this->customer();

        return Handle::for($this->account, Owner::hash($owner + ['at' => "myorderbox $who ".$this->is('user')]), function () use ($owner, $who): string {
            [$code, $phone] = self::phone($owner['phone']);
            $id = $this->send('POST', 'contacts/add', ['customer-id' => $who, 'type' => 'Contact', 'name' => "{$owner['first']} {$owner['last']}", 'company' => $owner['company'] !== '' ? $owner['company'] : 'Not Applicable', 'email' => $owner['mail'],
                'address-line-1' => mb_substr("{$owner['street']} {$owner['number']}", 0, 64), 'city' => $owner['city'], 'country' => $owner['country'], 'zipcode' => $owner['zip'], 'phone-cc' => $code, 'phone' => substr($phone, 0, 12)] + ($owner['state'] !== '' ? ['state' => $owner['state']] : []));

            return is_scalar($id) && ctype_digit((string) $id) ? (string) $id : throw new Unsure('The registrar named no contact.');
        });
    }

    /** The name servers this customer has there from the start. */
    private function hers(): array
    {
        if ($this->home()) {
            return $this->home();
        }
        $out = [];
        $said = (array) $this->send('GET', 'domains/customer-default-ns', ['customer-id' => $this->customer()]);
        array_walk_recursive($said, function ($one) use (&$out): void {
            is_string($one) && str_contains($one, '.') && Word::host(strtolower($one)) && $out[] = strtolower($one);
        });

        return array_values(array_unique($out));
    }

    private function order(string $name, array $owner): array
    {
        str_starts_with($name, 'xn--') && throw new Refused('cannot', 'Names with signs of other alphabets are bought at the registrar itself.');
        $who = $this->person($owner);

        return ['domain-name' => $name, 'customer-id' => $this->customer(), 'reg-contact-id' => $who, 'admin-contact-id' => $who, 'tech-contact-id' => $who, 'billing-contact-id' => $who, 'invoice-option' => 'NoInvoice', 'auto-renew' => false, 'protect-privacy' => false];
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        $hosts = $hosts ?: $this->hers();
        count($hosts) >= 2 || throw new Refused('setup', 'Write two name servers in the settings.');
        $this->send('POST', 'domains/register', $this->order($name, $owner) + ['years' => $years, 'ns' => $hosts]);
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        $this->send('POST', 'domains/transfer', $this->order($name, $owner) + ['auth-code' => $code] + ($hosts ? ['ns' => $hosts] : []));
    }

    private function id(string $name): string
    {
        $id = $this->send('GET', 'domains/orderid', ['domain-name' => $name]);

        return is_scalar($id) && ctype_digit((string) $id) ? (string) $id : throw new Unsure('The registrar named no order.');
    }

    /** The end as they know it has to come along: a second payment for the same year is refused. */
    public function renew(string $name, int $years, Carbon $until): void
    {
        $this->send('POST', 'domains/renew', ['order-id' => $this->id($name), 'years' => $years, 'exp-date' => $until->timestamp, 'auto-renew' => false, 'invoice-option' => 'NoInvoice']);
    }

    private function raw(string $name): array
    {
        return (array) $this->send('GET', 'domains/details-by-name', ['domain-name' => $name, 'options' => ['OrderDetails', 'NsDetails']]);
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
        $day = fn (string $key): ?Carbon => ctype_digit((string) ($one[$key] ?? '')) ? Carbon::createFromTimestampUTC((int) $one[$key]) : null;
        $state = match (strtolower((string) ($one['currentstatus'] ?? ''))) {
            'deleted', 'archived' => null,
            'active', 'suspended', 'pending delete restorable' => Info::LIVE,
            'inactive' => Info::WAIT,
            default => throw new Unsure('The registrar named no state.'),
        };
        $hosts = [];
        for ($at = 1; isset($one["ns$at"]); $at++) {
            $hosts[] = strtolower((string) $one["ns$at"]);
        }

        return $state ? new Info($state, $day('endtime'), $day('creationtime'), str_contains(json_encode($one['orderstatus'] ?? ''), 'transferlock'), $hosts) : null;
    }

    public function hosts(string $name, array $hosts): void
    {
        $this->send('POST', 'domains/modify-ns', ['order-id' => $this->id($name), 'ns' => $hosts]);
    }

    public function lock(string $name, bool $on): void
    {
        $this->send('POST', $on ? 'domains/enable-theft-protection' : 'domains/disable-theft-protection', ['order-id' => $this->id($name)]);
    }

    public function code(string $name): ?string
    {
        return (string) ($this->raw($name)['domsecret'] ?? '') ?: throw new Refused('cannot', 'The registrar shows no code for this domain.');
    }

    /** It was bought without renewing itself. */
    public function stop(string $name): void
    {
        $this->info($name);
    }

    public function owner(string $name, array $owner): void
    {
        $who = $this->person($owner);
        $this->send('POST', 'domains/modify-contact', ['order-id' => $this->id($name), 'reg-contact-id' => $who, 'admin-contact-id' => $who, 'tech-contact-id' => $who, 'billing-contact-id' => $who]);
    }
}
