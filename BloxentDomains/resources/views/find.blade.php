<div class="bx bx-page">
    @include('bxdomains::kit')
    <div class="bx-stack is-close"><h1 class="bx-title">{{ __('bxdomains::t.title') }}</h1><p class="bx-quiet">{{ __('bxdomains::t.about') }}</p></div>
    <form wire:submit="look" class="bx-box bx-stack">
        <div class="bxdomains-find"><x-form.input name="q" :label="__('bxdomains::t.field')" wire:model="q" maxlength="260" required autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="mycraft" />
            <div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.look') }}</x-button.primary></div></div>
        <p class="bx-quiet" wire:loading wire:target="look" role="status">{{ __('bxdomains::t.looking') }}</p>
        @if ($problem) <p role="alert" class="bx-state is-wait">{{ __("bxdomains::t.p_$problem") }}</p> @endif
    </form>
    @if ($rows->isNotEmpty())
        <section class="bx-box bx-stack" aria-live="polite">
            @foreach ([false => null, true => __('bxdomains::t.ideas')] as $idea => $title)
                @if ($title && $rows->where('idea', true)->isNotEmpty()) <h2 class="bx-head">{{ $title }}</h2> @endif
                @foreach ($rows->where('idea', (bool) $idea) as $row)
                    @php $price = $row['about']->product->plans->sortBy('billing_period')->first(fn ($plan) => $plan->type === 'recurring' && $plan->billing_unit === 'year' && $plan->price()->available); @endphp
                    <div class="bx-in bx-row is-apart" wire:key="{{ $row['name'] }}">
                        <div class="bx-stack is-close" style="min-width: 0; flex: 1 1 14rem"><p style="font-weight: 600; overflow-wrap: anywhere"><bdi dir="ltr">{{ $row['shown'] }}</bdi></p>
                            <p class="bx-state {{ ['free' => 'is-good', 'taken' => '', 'dear' => 'is-wait', 'unknown' => ''][$row['state']] }}">{{ __("bxdomains::t.s_{$row['state']}") }}</p></div>
                        @if (in_array($row['name'], $cart, true)) <a class="bx-link" href="{{ route('cart') }}" wire:navigate>{{ __('bxdomains::t.in_cart') }}</a>
                        @elseif ($row['state'] === 'free')
                            <p><b style="font-weight: 600"><bdi>{{ $price?->price() }}</bdi></b> <span class="bx-quiet">{{ $price->billing_period }} {{ trans_choice(__('services.billing_cycles.year'), $price->billing_period) }}</span></p>
                            <div class="bx-fit"><x-button.primary wire:click="take('{{ $row['name'] }}')" wire:loading.attr="disabled">{{ __('bxdomains::t.take') }}</x-button.primary></div>
                        @elseif ($row['state'] === 'taken' && $row['about']->moves && ! $row['idea']) <button type="button" class="bx-link" wire:click="take('{{ $row['name'] }}', 'move')">{{ __('bxdomains::t.move_here') }}</button> @endif
                    </div>
                @endforeach
            @endforeach
        </section>
    @elseif ($all->isNotEmpty())
        <section class="bx-stack"><h2 class="bx-head">{{ __('bxdomains::t.endings') }}</h2>
            <dl class="bx-grid" style="--bx-min: 11rem">@foreach ($all as $one) @php $plan = $one->product->plans->sortBy('billing_period')->first(fn ($plan) => $plan->type === 'recurring' && $plan->billing_unit === 'year' && $plan->price()->available); @endphp
                <div class="bx-box bx-stack is-close"><dt style="font-weight: 700; font-size: 1.15rem"><bdi dir="ltr">.{{ Paymenter\Extensions\Servers\BloxentDomains\Word::shown($one->ending) }}</bdi></dt><dd class="bx-quiet"><bdi>{{ $plan->price() }}</bdi> / {{ $plan->billing_period }} {{ trans_choice(__('services.billing_cycles.year'), $plan->billing_period) }}</dd></div> @endforeach</dl></section>
    @else <p class="bx-box">{{ __('bxdomains::t.none_yet') }}</p> @endif
    <style>.bxdomains-find { display: grid; gap: 1rem; align-items: end } @media (min-width: 40rem) { .bxdomains-find { grid-template-columns: 1fr auto } }</style>
</div>
