<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Helpers\ExtensionHelper;
use App\Models\Extension;
use Illuminate\Support\Carbon;

/**
 * One registrar. Whatever costs money or changes something throws Refused when it did not happen, and Unsure when nobody knows.
 * It never tries again by itself: only Keeper decides that, after it has looked.
 */
abstract class Registrar
{
    public const array KINDS = [
        'openprovider' => ['Openprovider', Parts\Openprovider::class],
        'inwx' => ['INWX', Parts\Inwx::class],
        'namecheap' => ['Namecheap', Parts\Namecheap::class],
        'enom' => ['Enom', Parts\Enom::class],
        'domainnameapi' => ['Domain Name API', Parts\DomainNameApi::class],
        'namesilo' => ['NameSilo', Parts\NameSilo::class],
        'dynadot' => ['Dynadot', Parts\Dynadot::class],
        'myorderbox' => ['MyOrderBox (LogicBoxes, ResellerClub, NetEarthOne, Resell.biz)', Parts\MyOrderBox::class],
        'internetbs' => ['Internet.bs', Parts\InternetBs::class],
        'hand' => ['Another one, I do it by hand', Parts\ByHand::class],
    ];

    /** Only for tests: a registrar that is pretended. */
    public static ?self $pretend = null;

    /** @param array<string, mixed> $set */
    final public function __construct(protected readonly array $set, public readonly int $account = 0) {}

    public static function of(Extension $server): self
    {
        $set = ExtensionHelper::settingsToArray($server->settings);
        $class = self::KINDS[$set['kind'] ?? ''][1] ?? throw new Refused('setup', 'Choose a registrar in the settings.');

        return self::$pretend ?? new $class($set, (int) $server->id);
    }

    protected function is(string $key): string
    {
        return trim((string) ($this->set[$key] ?? ''));
    }

    protected function test(): bool
    {
        return (bool) ($this->set['test'] ?? false);
    }

    /** The name servers for new domains, or none for those of the registrar. */
    public function home(): array
    {
        return array_values(array_filter(array_map(fn (string $one): string => strtolower(trim($one)), preg_split('/[\s,;]+/', $this->is('hosts'))), Word::host(...)));
    }

    /** What works here: records, code, lock, hosts, prices, all, owner. */
    abstract public function can(string $what): bool;

    /** Does the registry want something of the buyer that this extension does not ask for? Then it is not sold. */
    public function asks(string $ending): bool
    {
        return false;
    }

    /** The name in front of the domain, or @ for the domain itself. */
    public static function less(string $full, string $domain): string
    {
        $full = strtolower(rtrim($full, '.'));

        return in_array($full, ['', '@', $domain], true) ? '@' : (str_ends_with($full, ".$domain") ? substr($full, 0, -strlen($domain) - 1) : $full);
    }

    /** Throws when the account does not open. */
    abstract public function hello(): string;

    /**
     * @param  list<string>  $names
     * @return array<string, array{free: bool, dear: bool, cost: ?float, money: ?string}> a name nobody knows about is missing
     */
    abstract public function check(array $names): array;

    /** @return array<string, array{register: ?float, renew: ?float, transfer: ?float, money: string}> */
    public function prices(array $endings): array
    {
        return [];
    }

    /** @param array<string, string> $owner */
    abstract public function register(string $name, int $years, array $owner, array $hosts): void;

    abstract public function transfer(string $name, #[\SensitiveParameter] string $code, array $owner, array $hosts): void;

    /** One renewal. $until is the end as it is now: a registrar that knows such a guard gets it. */
    abstract public function renew(string $name, int $years, Carbon $until): void;

    /** Null when the domain is not in this account. */
    abstract public function info(string $name): ?Info;

    abstract public function hosts(string $name, array $hosts): void;

    abstract public function lock(string $name, bool $on): void;

    /** The code to move away with. Null: the registrar has sent it to the owner. */
    abstract public function code(string $name): ?string;

    /** It ends at its end, and is not paid for by itself. */
    abstract public function stop(string $name): void;

    public function owner(string $name, array $owner): void
    {
        throw new Refused('cannot');
    }

    /** @return ?list<array{name: string, type: string, value: string, ttl: int, prio: int}> null when the records are kept somewhere else */
    public function records(string $name): ?array
    {
        return null;
    }

    /** @param list<array{name: string, type: string, value: string, ttl: int, prio: int}> $new */
    public function write(string $name, array $had, array $new): void
    {
        throw new Refused('cannot');
    }

    /** @return iterable<string> every domain of the account */
    public function all(): iterable
    {
        return [];
    }
}
