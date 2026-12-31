<section class="bx bx-box bx-stack" style="margin-top: 1rem">
    @include('bxdomains::kit')
    <h2 class="bx-head">{{ __('bxdomains::t.your_domains') }}</h2>
    <ul class="bx-stack is-close">@foreach ($names as $one) <li class="bx-row is-apart"><b style="font-weight: 600; overflow-wrap: anywhere"><bdi dir="ltr">{{ $one['name'] ? Paymenter\Extensions\Servers\BloxentDomains\Word::shown($one['name']) : '?' }}</bdi></b><span class="bx-quiet">{{ __('bxdomains::t.way_'.($one['way'] === 'move' ? 'move' : 'new')) }}</span></li> @endforeach</ul>
    @unless ($whole) <p class="bx-state is-wait">{{ __('bxdomains::t.owner_first') }}</p><div class="bx-fit"><a href="{{ route('bxdomains.mine', ['to' => 'cart']) }}" wire:navigate><x-button.primary>{{ __('bxdomains::t.owner_do') }}</x-button.primary></a></div> @endunless
</section>
