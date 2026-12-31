<div class="bx bx-page">
    @include('bxdomains::kit')
    <h1 class="bx-title">{{ __('bxdomains::t.mine') }}</h1>
    <div class="bx-two" style="--bx-side: 26rem">
        <section class="bx-box bx-stack">
            <h2 class="bx-head">{{ __('bxdomains::t.your_domains') }}</h2>
            @forelse ($names as $one)
                <a class="bx-in bx-row is-apart" href="{{ route('services.show', $one->service_id) }}" wire:navigate wire:key="n{{ $one->id }}">
                    <b style="font-weight: 600; overflow-wrap: anywhere"><bdi dir="ltr">{{ $one->shown() }}</bdi></b>
                    <span class="bx-state {{ $one->state === 'running' ? 'is-good' : 'is-wait' }}">{{ $one->state === 'running' && $one->seen_until ? __('bxdomains::t.until', ['day' => $one->seen_until->isoFormat('LL')]) : __("bxdomains::t.st_{$one->state}") }}</span></a>
            @empty <p>{{ __('bxdomains::t.mine_none') }}</p> @endforelse
            @if (Route::has('bxdomains.find')) <p><a class="bx-link" href="{{ route('bxdomains.find') }}" wire:navigate>{{ __('bxdomains::t.look_new') }}</a></p> @endif
        </section>
        <form wire:submit="save" class="bx-box bx-stack">
            <div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.owner') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.owner_about') }}</p></div>
            <div class="bx-grid" style="--bx-min: 10rem">
                @foreach (['first' => 'given-name', 'last' => 'family-name'] as $f => $auto) <x-form.input name="owner.{{ $f }}" :label="__('bxdomains::t.f_'.$f)" wire:model="owner.{{ $f }}" :autocomplete="$auto" required /> @endforeach
            </div>
            <x-form.input name="owner.company" :label="__('bxdomains::t.f_company')" wire:model="owner.company" autocomplete="organization" />
            <div class="bx-grid" style="--bx-min: 10rem">
                <x-form.input name="owner.street" :label="__('bxdomains::t.f_street')" wire:model="owner.street" required /><x-form.input name="owner.number" :label="__('bxdomains::t.f_number')" wire:model="owner.number" required />
                <x-form.input name="owner.zip" :label="__('bxdomains::t.f_zip')" wire:model="owner.zip" autocomplete="postal-code" required /><x-form.input name="owner.city" :label="__('bxdomains::t.f_city')" wire:model="owner.city" autocomplete="address-level2" required />
                <x-form.input name="owner.state" :label="__('bxdomains::t.f_state')" wire:model="owner.state" autocomplete="address-level1" />
                <x-form.select name="owner.country" :label="__('bxdomains::t.f_country')" wire:model="owner.country" required><option value=""></option>@foreach ($countries as $code => $said) <option value="{{ $code }}">{{ $said }}</option> @endforeach</x-form.select>
            </div>
            <x-form.input name="owner.phone" type="tel" :label="__('bxdomains::t.f_phone')" wire:model="owner.phone" autocomplete="tel" placeholder="+43 660 1234567" required />
            <x-form.input name="owner.mail" type="email" :label="__('bxdomains::t.f_mail')" wire:model="owner.mail" autocomplete="email" required />
            <div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.save') }}</x-button.primary></div>
        </form>
    </div>
</div>
