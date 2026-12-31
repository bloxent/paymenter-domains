<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Helpers\NotificationHelper;
use App\Models\Service;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Throwable;

/**
 * Everything that costs money. Before an order is sent it is written down that it is sent. After a silence nobody pays again:
 * first it is looked up what happened. And no domain is ever deleted, whatever happens in the shop.
 */
final class Keeper
{
    private const int DAY = 86400;

    /** How long a silence lasts before something may be sent once more. */
    private const int SILENCE = 900;

    /** A shorter gap than this between shop and registry is no year that somebody paid. */
    private const int YEAR_BEGINS = 200;

    public static function order(Service $service, array $properties): Name
    {
        if ((int) $service->quantity > 1) {
            throw new Exception('One service is one domain. Turn off "allow quantity" for this product.');
        }
        $kept = Name::of($service);
        if ($kept && $kept->state !== Name::ENDED) {
            $kept->state === Name::RUNNING || self::step($kept);

            return $kept->refresh();
        }
        if ($kept) {
            // Active again after its end: the domain may still be there.
            $kept->update(['state' => Name::RUNNING, 'note' => null]);
            $kept->later();

            return $kept;
        }
        $ending = Ending::where('product_id', $service->product_id)->first() ?? throw new Exception('This product sells no ending. Choose one under Domains, Endings.');
        $name = Word::ascii($properties['domain'] ?? null);
        if (! $name || Word::before($name, $ending->ending) === null) {
            throw new Exception("This product sells .{$ending->ending}, and “".($properties['domain'] ?? '')."” is not one.");
        }
        if (Name::where('name', $name)->whereNotIn('state', [Name::ENDED, Name::GONE, Name::TAKEN])->exists()) {
            $state = Name::TAKEN;
        }
        $moves = ($properties['way'] ?? '') === 'move';
        $one = Name::create(['service_id' => $service->id, 'server_id' => $ending->server_id, 'name' => $name, 'way' => $moves ? 'move' : 'new', 'years' => self::years($service), 'state' => $state ?? ($moves ? Name::CODE : Name::ORDERING)]);
        $service->label !== $service->baseLabel || $service->forceFill(['label' => $one->shown()])->saveQuietly();
        self::step($one);

        return $one->refresh();
    }

    private static function years(Service $service): int
    {
        if ($service->plan?->type !== 'recurring' || $service->plan->billing_unit !== 'year') {
            throw new Exception('Domains are rented by the year. This product needs a price that repeats every one or more years.');
        }

        return min(10, max(1, (int) $service->plan->billing_period));
    }

    /** Does the next thing for a domain, whatever that is. Safe at any time and as often as you like. */
    public static function step(Name $name): void
    {
        $lock = Cache::lock("bxdomains:{$name->id}", 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $name->refresh();
            $service = $name->service;
            if (! $service) {
                return;
            }
            match ($name->state) {
                Name::ORDERING, Name::DATA => $service->status === Service::STATUS_CANCELLED ? $name->update(['state' => Name::ENDED]) : self::buy($name, $service),
                Name::CODE => self::tell($name, 'code'),
                Name::TAKEN => self::tell($name, 'taken'),
                Name::MOVING => self::move($name, $service),
                Name::RUNNING => self::keep($name, $service),
                default => null,
            };
        } catch (Refused $e) {
            $name->update(['note' => $e->reason, 'said' => mb_substr($e->getMessage(), 0, 300)]);
            in_array($e->reason, ['slow', 'cannot'], true) || report($e);
        } catch (Unsure $e) {
            $name->update(['note' => 'silence', 'said' => mb_substr($e->getMessage(), 0, 300)]);
        } finally {
            $lock->release();
        }
    }

    private static function owner(Name $name, Service $service): ?array
    {
        if (! Owner::whole($service->user)) {
            $name->update(['state' => Name::DATA, 'note' => null]);
            self::tell($name, 'data');

            return null;
        }

        return Owner::of($service->user);
    }

    private static function buy(Name $name, Service $service): void
    {
        if (! $owner = self::owner($name, $service)) {
            return;
        }
        $registrar = $name->registrar();
        if ($name->sent_at) {
            // It was sent before and nobody said yes or no. Is it there?
            $info = $registrar->info($name->name);
            if ($info?->state === Info::LIVE) {
                self::ours($name, $service, $info);

                return;
            }
            if ($info?->state === Info::WAIT) {
                $name->update(['note' => 'wait', 'state' => Name::ORDERING]);

                return;
            }
            if ($name->sent_at->timestamp > now()->timestamp - self::SILENCE) {
                return;
            }
            if ($name->tries >= 3) {
                self::stuck($name, 'silence');

                return;
            }
        }
        $seen = $registrar->check([$name->name])[$name->name] ?? throw new Unsure('Nobody knows whether this name is free.');
        if (! $seen['free']) {
            $name->update(['state' => Name::TAKEN, 'sent_at' => null, 'note' => null]);
            self::tell($name, 'taken');

            return;
        }
        if (! $name->anyway && ($why = self::loss($name, $service, $seen, 'register'))) {
            self::stuck($name, $why);

            return;
        }
        $name->update(['state' => Name::ORDERING, 'sent_at' => now(), 'tries' => $name->tries + 1, 'note' => null, 'said' => null]);
        try {
            $registrar->register($name->name, $name->years, $owner, $registrar->home());
        } catch (Refused $e) {
            $name->update(['sent_at' => null]);
            if ($e->reason === 'taken') {
                $name->update(['state' => Name::TAKEN]);
                self::tell($name, 'taken');
            } elseif ($e->reason === 'hand') {
                self::stuck($name, 'hand');
            } elseif ($e->reason !== 'slow') {
                self::stuck($name, $e->reason, $e->getMessage());
            } else {
                throw $e;
            }

            return;
        }
        $info = rescue(fn () => $registrar->info($name->name), null, false);
        if ($info?->state === Info::LIVE) {
            self::ours($name, $service, $info);
        } else {
            $name->update(['note' => 'wait']);
        }
    }

    /** What would be lost: a price of the registrar above ours, or a name with a price of its own. */
    private static function loss(Name $name, Service $service, array $seen, string $what): ?string
    {
        if ($seen['dear'] ?? false) {
            return 'dear';
        }
        if (! Set::$is['loss']) {
            return null;
        }
        $ending = Ending::where('product_id', $service->product_id)->first();
        $cost = $seen['cost'] ?? null;
        $money = $seen['money'] ?? null;
        if ($cost === null) {
            $cost = ($ending?->costs[$what] ?? null) === null ? null : (float) $ending->costs[$what] * $name->years;
            $money = $ending?->costs['money'] ?? null;
        }

        return $cost !== null && $money === $service->currency_code && (float) $service->price > 0 && $cost > (float) $service->price ? 'loss' : null;
    }

    /** The code the customer typed. */
    public static function code(Name $name, #[\SensitiveParameter] string $code): void
    {
        $name->update(['code' => $code, 'state' => Name::MOVING, 'sent_at' => null, 'tries' => 0, 'note' => null, 'said' => null]);
        self::step($name);
    }

    private static function move(Name $name, Service $service): void
    {
        if ($service->status === Service::STATUS_CANCELLED) {
            $name->update(['state' => Name::ENDED, 'code' => null]);

            return;
        }
        $registrar = $name->registrar();
        if ($name->sent_at) {
            $info = $registrar->info($name->name);
            if ($info?->state === Info::LIVE) {
                self::ours($name, $service, $info);
            } elseif ($info?->state === Info::FAILED) {
                self::back($name, $info->why);
            } elseif ($info || $name->sent_at->timestamp > now()->timestamp - self::SILENCE || ! $name->code) {
                $name->update(['note' => $info ? 'moving' : $name->note]);
            } elseif ($name->tries >= 3) {
                self::stuck($name, 'silence');
            } else {
                $name->update(['sent_at' => null]);
                self::move($name, $service);
            }

            return;
        }
        if (! $owner = Owner::whole($service->user) ? Owner::of($service->user) : null) {
            self::tell($name, 'data');
            $name->update(['note' => 'data']);

            return;
        }
        if (! $name->code) {
            self::back($name, '');

            return;
        }
        if (! $name->anyway && ($why = self::loss($name, $service, [], 'transfer'))) {
            self::stuck($name, $why);

            return;
        }
        $name->update(['sent_at' => now(), 'tries' => $name->tries + 1]);
        try {
            $registrar->transfer($name->name, $name->code, $owner, []);
            // Nobody needs it any longer.
            $name->update(['code' => null, 'note' => 'moving', 'said' => null]);
        } catch (Refused $e) {
            $name->update(['sent_at' => null]);
            match ($e->reason) {
                'slow' => throw $e,
                'code', 'locked', 'young' => self::back($name, $e->getMessage(), $e->reason),
                default => self::stuck($name, $e->reason, $e->getMessage()),
            };
        }
    }

    /** The customer has to give the code once more. */
    private static function back(Name $name, string $why, string $note = 'code'): void
    {
        $name->update(['state' => Name::CODE, 'code' => null, 'sent_at' => null, 'told_at' => null, 'note' => $note, 'said' => mb_substr($why, 0, 300)]);
        self::tell($name, 'code');
    }

    private static function ours(Name $name, Service $service, Info $info): void
    {
        $name->update(['state' => Name::RUNNING, 'sent_at' => null, 'sent_until' => null, 'tries' => 0, 'note' => null, 'said' => null, 'code' => null, 'anyway' => false, 'told_at' => null] + self::seen($info));
        // Whoever moves here keeps the time that is left: the next bill comes when the domain really ends.
        if ($info->until && $service->expires_at && $service->status === Service::STATUS_ACTIVE && $info->until->copy()->startOfDay()->gt($service->expires_at->copy()->addDays(3))) {
            $service->update(['expires_at' => $info->until->copy()->startOfDay()]);
        }
        try {
            $name->registrar()->stop($name->name);
        } catch (Refused|Unsure $e) {
            $e instanceof Refused && $e->reason === 'cannot' ?: $name->update(['note' => 'stop']);
        }
        self::tell($name, 'ready');
    }

    private static function seen(Info $info): array
    {
        return array_filter(['seen_until' => $info->until, 'locked' => $info->locked, 'hosts' => $info->hosts ?: null, 'seen_at' => now()], fn ($one) => $one !== null);
    }

    /** Makes a domain last as long as it is paid for in the shop, and no longer. */
    private static function keep(Name $name, Service $service): void
    {
        $registrar = $name->registrar();
        $info = $registrar->info($name->name);
        if (! $info || $info->state === Info::FAILED) {
            $name->update(['state' => Name::GONE, 'note' => 'gone']);
            report(new Exception("The domain {$name->name} is not in the account of the registrar any longer."));

            return;
        }
        if ($name->note === 'stop') {
            $registrar->stop($name->name);
        }
        $name->update(self::seen($info));
        $seen = $info->until;
        if (! $seen) {
            return;
        }
        if ($name->sent_until) {
            // A renewal whose answer never came. The date tells what happened.
            $went = $seen->timestamp > $name->sent_until->timestamp + 180 * self::DAY;
            if (! $went && $name->sent_at?->timestamp > now()->timestamp - self::SILENCE) {
                return;
            }
            if (! $went && $name->tries >= 3) {
                self::stuck($name, 'silence');

                return;
            }
            $name->update(['sent_until' => null, 'sent_at' => null, 'tries' => $went ? 0 : $name->tries]);
        }
        if ($service->status !== Service::STATUS_ACTIVE || ! $service->expires_at) {
            $name->update(['note' => null]);

            return;
        }
        $gap = ($service->expires_at->copy()->endOfDay()->timestamp - $seen->timestamp) / self::DAY;
        if ($gap < self::YEAR_BEGINS) {
            // Days that were given in the shop end after the domain does. Nobody paid a year for them: the owner decides.
            $name->update(['note' => $gap > 5 && $seen->timestamp < now()->timestamp + 14 * self::DAY ? 'short' : null, 'tries' => 0]);

            return;
        }
        $years = max(1, (int) round($gap / 365));
        if (! $name->anyway && ($why = self::loss($name, $service, [], 'renew'))) {
            self::stuck($name, $why);

            return;
        }
        // One at a time: every step can be checked at the date.
        $name->update(['sent_until' => $seen, 'sent_at' => now(), 'tries' => $name->tries + 1, 'note' => null, 'said' => null]);
        try {
            $registrar->renew($name->name, min($years, 9), $seen);
        } catch (Refused $e) {
            $name->update(['sent_until' => null, 'sent_at' => null]);
            if ($e->reason === 'slow') {
                throw $e;
            }
            self::stuck($name, $e->reason, $e->getMessage());

            return;
        }
        $now = rescue(fn () => $registrar->info($name->name), null, false);
        if ($now?->until && $now->until->timestamp > $seen->timestamp + 180 * self::DAY) {
            $name->update(['sent_until' => null, 'sent_at' => null, 'tries' => 0, 'anyway' => false] + self::seen($now));
        }
    }

    private static function stuck(Name $name, string $why, string $said = ''): void
    {
        $name->update(['state' => Name::STUCK, 'was' => $name->state, 'note' => $why, 'said' => mb_substr($said, 0, 300) ?: null]);
        report(new Exception("The domain {$name->name} waits for you in the admin area: ".($said ?: $why)));
    }

    /** The owner has looked at it. $anyway: also when it costs more than it brings. */
    public static function again(Name $name, bool $anyway = false): void
    {
        $name->update(['state' => $name->was ?: ($name->seen_until ? Name::RUNNING : Name::ORDERING), 'was' => null, 'tries' => 0, 'note' => null, 'said' => null, 'anyway' => $anyway]);
        self::step($name);
    }

    /** Done by hand at the registrar, up to this day. */
    public static function done(Name $name, Carbon $until): void
    {
        $name->update(['was' => null]);
        self::ours($name, $name->service, new Info(Info::LIVE, $until->copy()->startOfDay()));
    }

    /** Somebody was faster: another name with the same ending, for what is paid already. */
    public static function instead(Name $name, string $new): void
    {
        DB::transaction(function () use ($name, $new): void {
            $one = Name::whereKey($name->id)->lockForUpdate()->first();
            if ($one->state !== Name::TAKEN) {
                throw new Refused('cannot');
            }
            $one->update(['name' => $new, 'state' => Name::ORDERING, 'way' => 'new', 'sent_at' => null, 'tries' => 0, 'note' => null, 'told_at' => null]);
            $service = $one->service;
            $service->properties()->updateOrCreate(['key' => 'domain'], ['value' => $new]);
            $service->forceFill(['label' => $one->shown()])->saveQuietly();
        });
        self::step($name->refresh());
    }

    /** Once for every reason. */
    private static function tell(Name $name, string $what): void
    {
        if ($name->told === $what && $name->told_at) {
            return;
        }
        $name->update(['told' => $what, 'told_at' => now()]);
        try {
            NotificationHelper::sendNotification("bxdomains_$what", ['domain' => $name->shown(), 'why' => (string) $name->said, 'url' => route('services.show', $name->service_id)], $name->service->user);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** What the clock does. */
    public static function sweep(): void
    {
        $soon = Name::whereIn('state', [Name::ORDERING, Name::MOVING])->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', now()->subMinutes(20)))->oldest('seen_at')->limit(20)->get();
        $day = Name::where('state', Name::RUNNING)->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', now()->subHours(22))->orWhereNotNull('sent_until')->orWhere('note', 'slow'))
            ->whereHas('service', fn ($q) => $q->whereIn('status', [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED]))->orderBy('seen_until')->limit(40)->get();
        $ends = microtime(true) + 240;
        foreach ($soon->concat($day) as $one) {
            if (microtime(true) > $ends) {
                return;
            }
            $one->forceFill(['seen_at' => now()])->saveQuietly();
            self::step($one);
        }
    }
}
