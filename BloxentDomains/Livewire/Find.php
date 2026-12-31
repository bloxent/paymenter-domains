<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Livewire;

use App\Classes\Cart;
use App\Exceptions\DisplayException;
use App\Livewire\Component;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Refused;
use Paymenter\Extensions\Servers\BloxentDomains\Set;
use Paymenter\Extensions\Servers\BloxentDomains\Unsure;
use Paymenter\Extensions\Servers\BloxentDomains\Word;

class Find extends Component
{
    private const int AT_ONCE = 12;

    #[Url]
    public string $q = '';

    /** @var list<array{name: string, ending: int, state: string}> */
    #[Locked]
    public array $found = [];

    #[Locked]
    public string $problem = '';

    public function mount(): void
    {
        $this->q !== '' && $this->look();
    }

    /** @return Collection<string, Ending> the longest endings first, so that co.uk wins over uk */
    private function endings(): Collection
    {
        return once(fn () => Ending::with(['product.plans.prices.currency', 'server.settings'])->orderByDesc('is_first')->orderBy('sort')->orderBy('ending')->get()->filter(fn (Ending $one): bool => $one->open())->keyBy('ending'));
    }

    public function look(): void
    {
        $this->reset('found', 'problem');
        $endings = $this->endings();
        $name = Word::ascii(mb_substr($this->q, 0, 260));
        if (! $name || $endings->isEmpty()) {
            $this->problem = 'odd';

            return;
        }
        if (RateLimiter::tooManyAttempts($key = 'bxdomains:'.request()->ip(), 20)) {
            $this->problem = 'slow';

            return;
        }
        RateLimiter::hit($key, 60);
        $own = $endings->keys()->sortByDesc(fn (string $one): int => strlen($one))->first(fn (string $one): bool => Word::before($name, $one) !== null);
        $word = $own ? Word::before($name, $own) : explode('.', $name)[0];
        if (! $own && str_contains($name, '.')) {
            $this->problem = 'ending';
        }
        $list = collect($own ? ["$word.$own" => $endings[$own]] : []);
        foreach ($endings->take(self::AT_ONCE) as $ending => $one) {
            $list["$word.$ending"] ??= $one;
        }
        $list = $list->filter(fn ($_, string $one): bool => Word::fine($one))->take(self::AT_ONCE);
        if (Set::$is['ideas'] && $first = $own ? $endings[$own] : $endings->first()) {
            foreach (array_slice(Word::ideas($word), 0, 4) as $idea) {
                $list["$idea.{$first->ending}"] ??= $first;
            }
        }
        $seen = $this->ask($list);
        foreach ($list as $one => $ending) {
            $idea = ! str_starts_with($one, "$word.");
            if ($idea && ($seen[$one] ?? '') !== 'free') {
                continue;
            }
            $this->found[] = ['name' => $one, 'ending' => $ending->id, 'state' => $seen[$one] ?? 'unknown', 'idea' => $idea];
        }
    }

    /** @return array<string, string> free, taken, dear */
    private function ask(Collection $list): array
    {
        $out = [];
        foreach ($list->groupBy('server_id', true) as $server => $ones) {
            $open = [];
            foreach ($ones->keys() as $one) {
                $kept = Cache::get("bxdomains:free:$one");
                $kept ? $out[$one] = $kept : $open[] = $one;
            }
            if (! $open) {
                continue;
            }
            try {
                foreach ($ones->first()->registrar()->check($open) as $one => $is) {
                    Cache::put("bxdomains:free:$one", $out[$one] = $is['dear'] ? 'dear' : ($is['free'] ? 'free' : 'taken'), 120);
                }
            } catch (Unsure) {
                $this->problem = 'silent';
            } catch (Refused $e) {
                $this->problem = 'silent';
                report($e);
            }
        }
        foreach (Name::whereIn('name', $list->keys())->whereNotIn('state', [Name::ENDED, Name::GONE, Name::TAKEN])->pluck('name') as $ours) {
            $out[$ours] = 'taken';
        }

        return $out;
    }

    /** Into the cart, once. */
    public function take(string $name, string $way = 'new'): void
    {
        $one = collect($this->found)->firstWhere('name', $name);
        $ending = $one ? $this->endings()->firstWhere('id', $one['ending']) : null;
        $moves = $way === 'move';
        if (! $ending || ($moves ? ! $ending->moves || $one['state'] !== 'taken' : $one['state'] !== 'free') || in_array($name, $this->inCart(), true)) {
            return;
        }
        $plan = $ending->product->plans->sortBy('billing_period')->first(fn ($plan) => $plan->type === 'recurring' && $plan->billing_unit === 'year' && $plan->price()->available);
        try {
            Cart::add($ending->product, $plan, [], ['domain' => $name, 'way' => $moves ? 'move' : 'new']);
            $this->dispatch('cartUpdated');
        } catch (DisplayException $e) {
            $this->notify($e->getMessage(), 'error');
        }
    }

    /** @return list<string> */
    private function inCart(): array
    {
        return Cart::items()->map(fn ($item) => $item->checkout_config['domain'] ?? null)->filter()->values()->all();
    }

    public function render()
    {
        $endings = $this->endings();

        return view('bxdomains::find', ['rows' => collect($this->found)->map(fn (array $one): array => $one + ['shown' => Word::shown($one['name']), 'about' => $endings->firstWhere('id', $one['ending'])])->filter(fn (array $one): bool => $one['about'] !== null), 'all' => $endings, 'cart' => $this->inCart()])->layoutData(['title' => __('bxdomains::t.menu')]);
    }
}
