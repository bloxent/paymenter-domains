<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Parts;

use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\BloxentDomains\Info;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;

/** No program at all: the owner of the shop is asked to do it, and says when it is done. */
class ByHand extends Registrar
{
    public function can(string $what): bool
    {
        return false;
    }

    public function hello(): string
    {
        return 'You do everything by hand.';
    }

    /** The name server of the ending knows whether somebody has the name. It does not know of names without one. */
    public function check(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $out[$name] = ['free' => ! checkdnsrr("$name.", 'NS') && ! checkdnsrr("$name.", 'SOA') && ! checkdnsrr("$name.", 'A'), 'dear' => false, 'cost' => null, 'money' => null];
        }

        return $out;
    }

    public function register(string $name, int $years, array $owner, array $hosts): void
    {
        throw new Refused('hand', "Register it for $years years in the name of the customer.");
    }

    public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void
    {
        throw new Refused('hand', 'Move it here. Press Done to see the code.');
    }

    public function renew(string $name, int $years, Carbon $until): void
    {
        throw new Refused('hand', "Renew it for $years years. It ends on ".$until->toDateString().'.');
    }

    /** What was written down here is all that is known. */
    public function info(string $name): ?Info
    {
        $kept = Name::where('name', $name)->whereNotNull('seen_until')->latest('id')->first();

        return $kept ? new Info(Info::LIVE, $kept->seen_until) : null;
    }

    public function hosts(string $name, array $hosts): void
    {
        throw new Refused('cannot');
    }

    public function lock(string $name, bool $on): void
    {
        throw new Refused('cannot');
    }

    public function code(string $name): ?string
    {
        throw new Refused('cannot');
    }

    public function stop(string $name): void {}
}
