<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Livewire;

use App\Livewire\Component;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\BloxentDomains\Cloudflare;
use Paymenter\Extensions\Servers\BloxentDomains\Keeper;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Owner;
use Paymenter\Extensions\Servers\BloxentDomains\Point;
use Paymenter\Extensions\Servers\BloxentDomains\Records;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;
use Paymenter\Extensions\Servers\BloxentDomains\Set;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use Paymenter\Extensions\Servers\BloxentDomains\Word;

/** One domain, for the person it belongs to. */
class One extends Component
{
    #[Locked]
    public int $of;

    public string $new = '';

    public string $code = '';

    public string $password = '';

    public string $hosts = '';

    /** @var ?list<array> */
    public ?array $rows = null;

    /** The records as they were when they were read: only what changed is written. */
    #[Locked]
    public array $had = [];

    #[Locked]
    public string $dns = '';

    public string $server = '';

    public string $at = 'play';

    #[Locked]
    public string $play = '';

    /** The token of their Cloudflare. It goes in once and never comes back. */
    public string $token = '';

    public string $home = '';

    /** @var array<string, string> the accounts to choose from */
    #[Locked]
    public array $homes = [];

    public function mount(Service $service): void
    {
        abort_unless($service->user_id === Auth::id(), 403);
        $this->of = $service->id;
        $this->hosts = implode("\n", $this->name()->hosts ?? []);
    }

    private function name(): Name
    {
        return once(function (): Name {
            $service = Service::findOrFail($this->of);
            abort_unless($service->user_id === Auth::id(), 403);

            return Name::of($service) ?? abort(404);
        });
    }

    /** Runs one thing at the registrar and says in the language of the customer what came of it. */
    private function does(callable $do, string $said = '', bool $paid = true): bool
    {
        $name = $this->name();
        if ($name->state !== Name::RUNNING || ($paid && $name->service->status !== Service::STATUS_ACTIVE)) {
            $this->notify(__('bxdomains::t.not_now'), 'error');

            return false;
        }
        if (RateLimiter::tooManyAttempts($key = "bxdomains:does:{$name->id}", 30)) {
            $this->notify(__('bxdomains::t.slow'), 'error');

            return false;
        }
        RateLimiter::hit($key, 300);
        try {
            $do($name->registrar(), $name);
            $said === '' || $this->notify(__("bxdomains::t.$said"));

            return true;
        } catch (Refused $e) {
            $known = in_array($e->reason, ['cannot', 'slow', 'locked', 'changed', 'token', 'nozone', 'cloud'], true);
            $known || report($e);
            $this->notify(__('bxdomains::t.'.($known ? "no_{$e->reason}" : 'no')), 'error');
        } catch (Unsure) {
            $this->notify(__('bxdomains::t.silent'), 'error');
        }

        return false;
    }

    /** Somebody was faster: another name for the same money. */
    public function instead(): void
    {
        $this->resetErrorBag();
        $name = $this->name();
        $ending = Ending::where('product_id', $name->service->product_id)->first();
        $word = Word::ascii($this->new);
        if ($word && $ending && ! str_contains($word, '.')) {
            $word .= ".{$ending->ending}";
        }
        if ($name->state !== Name::TAKEN || ! $ending || ! $word || Word::before($word, $ending->ending) === null) {
            $this->addError('new', __('bxdomains::t.wrong', ['ending' => '.'.Word::shown($ending?->ending ?? '')]));

            return;
        }
        if (RateLimiter::tooManyAttempts($key = 'bxdomains:'.request()->ip(), 20)) {
            $this->addError('new', __('bxdomains::t.slow'));

            return;
        }
        RateLimiter::hit($key, 60);
        try {
            $is = $name->registrar()->check([$word])[$word] ?? throw new Unsure;
        } catch (Refused|Unsure) {
            $this->addError('new', __('bxdomains::t.silent'));

            return;
        }
        if (! $is['free'] || $is['dear'] || Name::where('name', $word)->whereNotIn('state', [Name::ENDED, Name::GONE, Name::TAKEN])->exists()) {
            $this->addError('new', __('bxdomains::t.taken_here', ['domain' => Word::shown($word)]));

            return;
        }
        Keeper::instead($name, $word);
        $this->new = '';
    }

    public function move(): void
    {
        $code = trim($this->code);
        $this->code = '';
        if ($this->name()->state !== Name::CODE || $this->name()->service->status !== Service::STATUS_ACTIVE) {
            return;
        }
        if (! preg_match('/^[\x21-\x7e]{4,255}$/', $code)) {
            $this->addError('code', __('bxdomains::t.code_wrong'));

            return;
        }
        Keeper::code($this->name(), $code);
    }

    public function lock(bool $on): void
    {
        $this->does(function (Registrar $at, Name $name) use ($on): void {
            $at->lock($name->name, $on);
            $name->update(['locked' => $on]);
        }, $on ? 'locked_now' : 'open_now', false);
    }

    /** Also for those who have not paid: a domain may always leave. */
    public function leave(): void
    {
        $this->resetErrorBag();
        $user = Auth::user();
        $typed = $this->password;
        $this->password = '';
        if (RateLimiter::tooManyAttempts($key = "bxdomains:leave:{$user->id}", 5)) {
            $this->addError('password', __('bxdomains::t.slow'));

            return;
        }
        RateLimiter::hit($key, 3600);
        if (! $user->password || ! Hash::check($typed, $user->password)) {
            $this->addError('password', __('bxdomains::t.password_wrong'));

            return;
        }
        $this->does(function (Registrar $at, Name $name): void {
            $code = $at->code($name->name);
            // Only for this one answer: it is kept nowhere.
            session()->flash('bxdomains_code', $code ?? '');
        }, '', false);
    }

    public function servers(): void
    {
        $this->resetErrorBag();
        $hosts = array_values(array_unique(array_filter(array_map(fn (string $one): string => strtolower(rtrim(trim($one), '.')), preg_split('/[\s,;]+/', $this->hosts)))));
        if (count($hosts) < 2 || count($hosts) > 8 || array_filter($hosts, fn (string $one): bool => ! Word::host($one) || ! str_contains($one, '.') || filter_var($one, FILTER_VALIDATE_IP))) {
            $this->addError('hosts', __('bxdomains::t.hosts_wrong'));

            return;
        }
        $this->does(function (Registrar $at, Name $name) use ($hosts): void {
            $at->hosts($name->name, $hosts);
            $name->update(['hosts' => $hosts]);
            // Away from Cloudflare: then we do not need the key any longer.
            if (($sky = $name->sky()) && ! array_intersect($sky->hosts, $hosts)) {
                $sky->delete();
            }
        }, 'saved');
        $this->hosts = implode("\n", $this->name()->hosts ?? []);
        $this->reset('rows', 'had', 'dns');
    }

    public function read(): void
    {
        $this->reset('rows', 'had', 'dns', 'play');
        $this->does(function (Registrar $at, Name $name): void {
            if ($sky = $name->sky()) {
                $its = $sky->opens($name->name);
                $sky->update(['state' => $its->state(Cache::add("bxdomains:cloud:{$sky->id}", 1, 3600))]);
                $rows = $its->records();
            } else {
                $rows = $at->records($name->name);
            }
            $this->dns = $rows === null ? 'else' : 'here';
            $this->had = $this->rows = $rows ?? [];
        });
    }

    public function add(): void
    {
        if ($this->dns === 'here' && count($this->rows) < Records::MOST) {
            $this->rows[] = ['name' => '', 'type' => 'A', 'value' => '', 'ttl' => 3600, 'prio' => 0] + ($this->name()->sky() ? ['proxy' => false] : []);
        }
    }

    public function drop(int $at): void
    {
        unset($this->rows[$at]);
        $this->rows = array_values($this->rows ?? []);
    }

    public function write(): void
    {
        $this->resetErrorBag();
        if ($this->dns !== 'here') {
            return;
        }
        $name = $this->name()->name;
        try {
            // What they have already and nobody touched is left alone, even if we would not write it like that.
            $new = [];
            $had = collect($this->had)->keyBy(fn (array $one): string => json_encode($one));
            foreach ($this->rows ?? [] as $row) {
                $row = array_intersect_key((array) $row, array_flip(['name', 'type', 'value', 'ttl', 'prio', 'proxy']));
                $new[] = ['row' => $row, 'old' => $had->first(fn (array $one): bool => $one == $row)];
            }
            $clean = Records::all(array_column($new, 'row'), $name);
            $kept = collect($new)->pluck('old')->filter()->keyBy(fn (array $old): string => Records::key($old));
            $clean = array_map(fn (array $one): array => $kept[Records::key($one)] ?? $one, $clean);
        } catch (Refused $e) {
            $this->addError('rows'.(is_numeric($e->getMessage()) ? ".{$e->getMessage()}" : ''), __("bxdomains::t.r_{$e->reason}"));

            return;
        }
        if ($this->does(fn (Registrar $at, Name $one) => ($one->sky()?->opens($name) ?? $at)->write($name, $this->had, $clean), 'saved')) {
            $this->had = $this->rows = $clean;
        }
    }

    /** A game server under this name. */
    public function point(): void
    {
        $this->resetErrorBag();
        $name = $this->name()->name;
        $server = Point::servers(Auth::user())[(int) $this->server] ?? null;
        $at = strtolower(trim($this->at)) ?: '@';
        if (! $server || ($at !== '@' && ! Word::fine($at))) {
            $this->addError('at', __('bxdomains::t.'.($server ? 'r_name' : 'point_none')));

            return;
        }
        $this->does(function (Registrar $registrar, Name $one) use ($name, $server, $at): void {
            $keeps = $one->sky()?->opens($name) ?? $registrar;
            $had = $keeps->records($name) ?? throw new Refused('cannot');
            [$rows, $this->play] = Point::put($had, $name, $at, $server);
            $keeps->write($name, $had, $rows);
            $this->dns = 'here';
            $this->had = $this->rows = $rows;
        }, 'pointed') || $this->play = '';
    }

    /** Into the customer's own Cloudflare, with everything that is there now. */
    public function sky(): void
    {
        $this->resetErrorBag();
        $token = trim($this->token);
        if (! Set::$is['cloud'] || ! preg_match('/^[A-Za-z0-9_-]{30,200}$/', $token)) {
            $this->addError('token', __('bxdomains::t.cloud_wrong'));

            return;
        }
        $homes = null;
        $done = $this->does(function (Registrar $at, Name $name) use ($token, &$homes): void {
            $at->can('hosts') || throw new Refused('cannot');
            $homes = Cloudflare::bring($name, $token, isset($this->homes[$this->home]) ? $this->home : '');
        });
        if (! $done) {
            $this->reset('token', 'homes', 'home');

            return;
        }
        $this->homes = $homes ?? [];
        if (! $homes) {
            $this->reset('token', 'home', 'rows', 'had', 'dns');
            $this->hosts = implode("\n", $this->name()->refresh()->hosts ?? []);
            $this->notify(__('bxdomains::t.cloud_done'));
        }
    }

    /** Forgets the key. With $back the domain goes to the name servers it had before, too. */
    public function part(bool $back = false): void
    {
        $sky = $this->name()->sky();
        if (! $sky) {
            return;
        }
        if ($back && count($sky->before ?? []) >= 2) {
            $gone = $this->does(function (Registrar $at, Name $name) use ($sky): void {
                $at->hosts($name->name, $sky->before);
                $name->update(['hosts' => $sky->before]);
                $sky->delete();
            }, 'saved');
            if (! $gone) {
                return;
            }
        } else {
            $sky->delete();
        }
        $this->reset('rows', 'had', 'dns', 'play');
        $this->hosts = implode("\n", $this->name()->refresh()->hosts ?? []);
    }

    /** The new data of the owner also for this domain. */
    public function person(): void
    {
        if (! Owner::whole(Auth::user())) {
            $this->redirect(route('bxdomains.mine'), true);

            return;
        }
        $this->does(fn (Registrar $at, Name $name) => $at->owner($name->name, Owner::of(Auth::user())), 'person_sent');
    }

    public function look(): void
    {
        $name = $this->name();
        if (Cache::add("bxdomains:look:{$name->id}", 1, 20)) {
            Keeper::step($name);
        }
    }

    public function render()
    {
        $name = $this->name()->refresh();
        $can = fn (string $what): bool => rescue(fn () => $name->registrar()->can($what), false, false);

        return view('bxdomains::one', ['name' => $name, 'sky' => $sky = $name->sky(), 'clouds' => Set::$is['cloud'] && $can('hosts'), 'paid' => $name->service->status === Service::STATUS_ACTIVE, 'can' => $can, 'mine' => $name->state === Name::RUNNING && ($sky || $can('records')) ? Point::servers(Auth::user()) : [], 'ending' => Ending::where('product_id', $name->service->product_id)->value('ending')]);
    }
}
