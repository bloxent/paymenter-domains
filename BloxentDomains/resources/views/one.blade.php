<div class="bx">
    @include('bxdomains::kit')
    @php $s = $name->state; $runs = $s === 'running'; @endphp
    <section class="bx-box bx-stack" @if (in_array($s, ['ordering', 'moving'])) wire:poll.20s="look" @endif>
        <div class="bx-row is-apart"><h2 class="bx-head" style="overflow-wrap: anywhere"><bdi dir="ltr">{{ $name->shown() }}</bdi></h2><p class="bx-state {{ $runs ? 'is-good' : 'is-wait' }}" role="status">{{ __("bxdomains::t.st_$s") }}</p></div>
        @if ($runs)
            <dl class="bx-facts"><div><dt>{{ __('bxdomains::t.ends') }}</dt><dd>{{ $name->seen_until?->isoFormat('LL') ?? '-' }}</dd></div><div><dt>{{ __('bxdomains::t.paid_until') }}</dt><dd>{{ $name->service->expires_at?->isoFormat('LL') ?? '-' }}</dd></div>@if ($name->locked !== null) <div><dt>{{ __('bxdomains::t.lock') }}</dt><dd>{{ __('bxdomains::t.'.($name->locked ? 'lock_on' : 'lock_off')) }}</dd></div> @endif</dl>
            @unless ($paid) <p class="bx-state is-wait">{{ __('bxdomains::t.unpaid') }}</p> @endunless
        @elseif ($s === 'taken')
            <p>{{ __('bxdomains::t.taken_about') }}</p>
            <form wire:submit="instead" class="bx-stack"><x-form.input name="new" :label="__('bxdomains::t.another', ['ending' => '.'.Paymenter\Extensions\Servers\BloxentDomains\Word::shown($ending ?? '')])" wire:model="new" maxlength="260" autocapitalize="none" autocomplete="off" required /><div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.another_do') }}</x-button.primary></div></form>
        @elseif ($s === 'code')
            <p>{{ __('bxdomains::t.code_about') }}</p>
            @if ($name->note) <p class="bx-state is-bad">{{ __('bxdomains::t.'.(in_array($name->note, ['locked', 'young'], true) ? "c_{$name->note}" : 'c_code')) }}</p> @endif
            <form wire:submit="move" class="bx-stack"><x-form.input name="code" type="password" :label="__('bxdomains::t.code')" wire:model="code" maxlength="255" autocomplete="off" required /><div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.move_do') }}</x-button.primary></div></form>
        @elseif ($s === 'data' || $name->note === 'data') <p>{{ __('bxdomains::t.data_about') }}</p><div class="bx-fit"><a href="{{ route('bxdomains.mine') }}" wire:navigate><x-button.primary>{{ __('bxdomains::t.owner_do') }}</x-button.primary></a></div>
        @else <p>{{ __("bxdomains::t.about_$s") }}</p> @endif
    </section>
    @if ($runs && $paid && ($sky || $can('records')))
        @if ($mine)
            <form wire:submit="point" class="bx-box bx-stack">
                <div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.point') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.point_about') }}</p></div>
                <div class="bx-grid" style="--bx-min: 14rem">
                    <x-form.select name="server" :label="__('bxdomains::t.point_server')" wire:model="server" required><option value=""></option>@foreach ($mine as $id => $one) <option value="{{ $id }}">{{ $one['label'] }}</option> @endforeach</x-form.select>
                    <x-form.input name="at" :label="__('bxdomains::t.point_at', ['domain' => $name->shown()])" wire:model="at" maxlength="63" autocapitalize="none" autocomplete="off" placeholder="play" />
                </div>
                <div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.point_do') }}</x-button.primary></div>
                @if ($play) <div class="bx-in bx-stack is-close" role="status"><p class="bx-quiet">{{ __('bxdomains::t.play') }}</p><p style="font-weight: 600; overflow-wrap: anywhere"><bdi dir="ltr">{{ $play }}</bdi></p><p class="bx-quiet">{{ __('bxdomains::t.play_wait') }}</p></div> @endif
            </form>
        @endif
        <section class="bx-box bx-stack">
            <div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.records') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.records_about') }}</p></div>
            @if ($dns === '') <div class="bx-fit"><x-button.secondary wire:click="read" wire:loading.attr="disabled">{{ __('bxdomains::t.records_do') }}</x-button.secondary></div>
            @elseif ($dns === 'else') <p class="bx-state">{{ __('bxdomains::t.records_else') }}</p>
            @else
                <form wire:submit="write" class="bx-stack">
                    @error('rows') <p role="alert" class="bx-state is-bad">{{ $message }}</p> @enderror
                    @foreach ($rows ?? [] as $i => $row)
                        <div class="bx-in bx-stack is-close" wire:key="r{{ $i }}-{{ count($rows) }}">
                            <div class="bxdomains-row">
                                <x-form.input :name="'rows.'.$i.'.name'" :label="__('bxdomains::t.r_field_name')" wire:model="rows.{{ $i }}.name" placeholder="@" dir="ltr" autocapitalize="none" />
                                <x-form.select :name="'rows.'.$i.'.type'" :label="__('bxdomains::t.r_field_type')" wire:model.live="rows.{{ $i }}.type">@foreach (Paymenter\Extensions\Servers\BloxentDomains\Records::TYPES as $type) <option>{{ $type }}</option> @endforeach</x-form.select>
                                <x-form.input :name="'rows.'.$i.'.value'" :label="__('bxdomains::t.r_field_value')" wire:model="rows.{{ $i }}.value" dir="ltr" autocapitalize="none" :placeholder="['A' => '203.0.113.5', 'AAAA' => '2001:db8::5', 'SRV' => '5 25565 play.example.com', 'CAA' => '0 issue letsencrypt.org', 'TXT' => 'v=spf1 -all'][$row['type'] ?? 'A'] ?? 'host.example.com'" />
                                @if (in_array($row['type'] ?? '', ['MX', 'SRV'], true)) <x-form.input type="number" min="0" max="65535" :name="'rows.'.$i.'.prio'" :label="__('bxdomains::t.r_field_prio')" wire:model="rows.{{ $i }}.prio" /> @endif
                                @if ($sky && in_array($row['type'] ?? '', ['A', 'AAAA', 'CNAME'], true)) <label class="bxdomains-pick"><input type="checkbox" wire:model="rows.{{ $i }}.proxy"> <span>{{ __('bxdomains::t.r_field_proxy') }}</span></label> @endif
                            </div>
                            <div class="bx-row is-apart">@error("rows.$i") <p role="alert" class="bx-state is-bad">{{ $message }}</p> @else <span></span> @enderror <button type="button" class="bx-link" wire:click="drop({{ $i }})">{{ __('bxdomains::t.drop') }}</button></div>
                        </div>
                    @endforeach
                    <div class="bx-row"><div class="bx-fit"><x-button.primary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.save') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="add">{{ __('bxdomains::t.add') }}</button><button type="button" class="bx-link" wire:click="read">{{ __('bxdomains::t.undo') }}</button></div>
                </form>
            @endif
        </section>
    @endif
    @if ($runs && $paid && ($sky || $clouds))
        <section class="bx-box bx-stack">
            <div class="bx-row is-apart"><h2 class="bx-head">{{ __('bxdomains::t.cloud') }}</h2>@if ($sky) <p class="bx-state {{ $sky->state === 'active' ? 'is-good' : 'is-wait' }}">{{ __('bxdomains::t.cloud_'.(['active' => 'on', 'moved' => 'moved'][$sky->state] ?? 'wait')) }}</p> @endif</div>
            @if ($sky)
                <p class="bx-quiet">{{ __('bxdomains::t.cloud_is') }}</p>
                @if ($sky->left) <p class="bx-state is-wait">{{ trans_choice('bxdomains::t.cloud_left', $sky->left, ['count' => $sky->left]) }}</p> @endif
                <div class="bx-row">
                    @if (count($sky->before ?? []) >= 2) <div class="bx-fit"><x-button.secondary wire:click="part(true)" wire:loading.attr="disabled" wire:confirm="{{ __('bxdomains::t.cloud_back_sure') }}">{{ __('bxdomains::t.cloud_back') }}</x-button.secondary></div> @endif
                    <button type="button" class="bx-link" wire:click="part" wire:confirm="{{ __('bxdomains::t.cloud_part_sure') }}">{{ __('bxdomains::t.cloud_part') }}</button>
                </div>
            @else
                <p class="bx-quiet">{{ __('bxdomains::t.cloud_about') }}</p>
                @unless ($can('records')) <p class="bx-state is-wait">{{ __('bxdomains::t.cloud_empty') }}</p> @endunless
                <form wire:submit="sky" class="bx-stack">
                    <x-form.input name="token" type="password" :label="__('bxdomains::t.cloud_token')" wire:model="token" maxlength="200" autocomplete="off" required />
                    <p class="bx-quiet">{{ __('bxdomains::t.cloud_how') }}</p>
                    @if ($homes) <x-form.select name="home" :label="__('bxdomains::t.cloud_home')" wire:model="home" required><option value=""></option>@foreach ($homes as $id => $one) <option value="{{ $id }}">{{ $one }}</option> @endforeach</x-form.select> @endif
                    <div class="bx-fit"><x-button.secondary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.cloud_do') }}</x-button.secondary></div>
                </form>
            @endif
        </section>
    @endif
    @if ($runs)
        <div class="bx-grid" style="--bx-min: 20rem; align-items: start">
            @if ($paid && $can('hosts'))
                <form wire:submit="servers" class="bx-box bx-stack"><div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.hosts') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.hosts_about') }}</p></div>
                    <x-form.textarea name="hosts" :label="__('bxdomains::t.hosts_field')" wire:model="hosts" rows="3" dir="ltr" autocapitalize="none" spellcheck="false" /><div class="bx-fit"><x-button.secondary type="submit" wire:loading.attr="disabled" wire:confirm="{{ __('bxdomains::t.hosts_sure') }}">{{ __('bxdomains::t.save') }}</x-button.secondary></div></form>
            @endif
            @if ($can('code') || $can('lock'))
                <section class="bx-box bx-stack"><div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.leave') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.leave_about') }}</p></div>
                    @if ($can('lock')) <button type="button" class="bx-link" wire:click="lock({{ $name->locked ? 'false' : 'true' }})">{{ __('bxdomains::t.'.($name->locked ? 'lock_open' : 'lock_close')) }}</button> @endif
                    @if (session()->has('bxdomains_code')) <div class="bx-in bx-stack is-close" role="status">@if (session('bxdomains_code') !== '') <p class="bx-quiet">{{ __('bxdomains::t.code') }}</p><p style="font-weight: 600; overflow-wrap: anywhere"><bdi dir="ltr">{{ session('bxdomains_code') }}</bdi></p> @else <p>{{ __('bxdomains::t.code_mailed') }}</p> @endif</div>
                    @elseif ($can('code')) <form wire:submit="leave" class="bx-stack"><x-form.input name="password" type="password" :label="__('bxdomains::t.password')" wire:model="password" autocomplete="current-password" required /><div class="bx-fit"><x-button.secondary type="submit" wire:loading.attr="disabled">{{ __('bxdomains::t.code_show') }}</x-button.secondary></div></form>
                    @else <p class="bx-quiet">{{ __('bxdomains::t.code_ask') }}</p> @endif
                </section>
            @endif
            @if ($paid && $can('owner')) <section class="bx-box bx-stack" style="grid-column: 1 / -1"><div class="bx-stack is-close"><h2 class="bx-head">{{ __('bxdomains::t.owner') }}</h2><p class="bx-quiet">{{ __('bxdomains::t.person_about') }}</p></div><div class="bx-row"><a class="bx-link" href="{{ route('bxdomains.mine') }}" wire:navigate>{{ __('bxdomains::t.person_edit') }}</a><button type="button" class="bx-link" wire:click="person" wire:confirm="{{ __('bxdomains::t.person_sure') }}">{{ __('bxdomains::t.person_do') }}</button></div></section> @endif
        </div>
    @endif
    <style>.bxdomains-pick { display: flex; align-items: center; gap: .5rem; min-height: 2.5rem } .bxdomains-row { display: grid; gap: .6rem; align-items: end } @media (min-width: 48rem) { .bxdomains-row { grid-template-columns: 1fr 7rem 2fr; } .bxdomains-row > :nth-child(4) { grid-column: 2 } .bxdomains-row > .bxdomains-pick { grid-column: 2 / -1 } }</style>
</div>
