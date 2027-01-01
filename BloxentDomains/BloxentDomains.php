<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Events\Service\Updated;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Livewire\Cart;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentDomains\Livewire\Find;
use Paymenter\Extensions\Servers\BloxentDomains\Livewire\Mine;
use Paymenter\Extensions\Servers\BloxentDomains\Livewire\One;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Person;

use function Livewire\on;

#[ExtensionMeta(
    name: 'Domains',
    description: 'Sell domains from nine registrars, move them here, point them at a game server, or into the Cloudflare of the customer.',
    version: '1.1.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-domains',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48bWFzayBpZD0iYyI+PHJlY3Qgd2lkdGg9IjEyOCIgaGVpZ2h0PSIxMjgiIGZpbGw9IiNmZmYiLz48cGF0aCBkPSJNODIgNjBMMTE4IDk1TDk5IDk4TDg5IDExNFoiIGZpbGw9IiMwMDAiIHN0cm9rZT0iIzAwMCIgc3Ryb2tlLXdpZHRoPSIxOSIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIvPjwvbWFzaz48ZyBtYXNrPSJ1cmwoI2MpIj48cmVjdCB4PSI4IiB5PSIxOCIgd2lkdGg9IjExMiIgaGVpZ2h0PSI3OCIgcng9IjE3IiBmaWxsPSIjNTc1MTk5Ii8+PHBhdGggZD0iTTggNDJWMzVhMTcgMTcgMCAwIDEgMTctMTdIMTAzYTE3IDE3IDAgMCAxIDE3IDE3VjQyWiIgZmlsbD0iIzhFODdFMCIvPjxjaXJjbGUgY3g9IjI0IiBjeT0iMzAiIHI9IjQiIGZpbGw9IiNFQUU2RkMiLz48Y2lyY2xlIGN4PSIzNyIgY3k9IjMwIiByPSI0IiBmaWxsPSIjRUFFNkZDIi8+PGNpcmNsZSBjeD0iNTAiIGN5PSIzMCIgcj0iNCIgZmlsbD0iI0VBRTZGQyIvPjxwYXRoIGQ9Ik0xOCA2MUwyMy41IDc2TDI5IDYzTDM0LjUgNzZMNDAgNjEiIHN0cm9rZT0iI0VBRTZGQyIgc3Ryb2tlLXdpZHRoPSI1LjUiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjxwYXRoIGQ9Ik01MSA2MUw1Ni41IDc2TDYyIDYzTDY3LjUgNzZMNzMgNjEiIHN0cm9rZT0iI0VBRTZGQyIgc3Ryb2tlLXdpZHRoPSI1LjUiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjwvZz48cGF0aCBkPSJNODEgNjJMMTE3IDk2TDk5IDk4TDkwIDExNFoiIGZpbGw9IiNGMkFCNjIiIHN0cm9rZT0iI0YyQUI2MiIgc3Ryb2tlLXdpZHRoPSI3IiBzdHJva2UtbGluZWpvaW49InJvdW5kIi8+PC9zdmc+',
)]
class BloxentDomains extends Server
{
    private const string PATH = 'extensions/Servers/BloxentDomains/database/migrations';

    /** Only the cart asks who a domain belongs to. */
    private bool $buys = false;

    public function getConfig($values = []): array
    {
        $link = fn (string $to, string $say): HtmlString => new HtmlString('<a class="text-primary-600" href="'.$to.'" target="_blank" rel="noopener">'.$say.'</a>');

        return [
            ['name' => 'kind', 'type' => 'select', 'label' => 'Registrar', 'options' => array_map(fn (array $one): string => $one[0], Registrar::KINDS), 'required' => true, 'description' => 'You buy there with your own account and pay from your credit there.'],
            ['name' => 'user', 'type' => 'text', 'label' => 'Name or number of your account', 'required' => false, 'description' => 'Openprovider, INWX, Namecheap and Enom: the name you sign in with. Domain Name API: the long number of the reseller. MyOrderBox: the number of the reseller. NameSilo, Dynadot and Internet.bs: leave it empty.'],
            ['name' => 'secret', 'type' => 'password', 'label' => 'Password or API key', 'required' => false, 'encrypted' => true, 'description' => 'Openprovider and INWX: the password. All others: the API key or token. It can spend your credit: give it to nobody. Most registrars only answer when you have allowed the address of this shop there.'],
            ['name' => 'code', 'type' => 'password', 'label' => 'Second secret', 'required' => false, 'encrypted' => true, 'description' => 'INWX: the secret of the app, when your account asks for a code. Dynadot: the API secret. Internet.bs: the password of the API. All others: leave it empty.'],
            ['name' => 'customer', 'type' => 'text', 'label' => 'Number of the customer there', 'required' => false, 'validation' => 'nullable|digits_between:1,20', 'description' => 'Only MyOrderBox: the customer of yours under whom all domains shall lie. Make one for this shop there.'],
            ['name' => 'ip', 'type' => 'text', 'label' => 'Address of this shop', 'required' => false, 'validation' => 'nullable|ipv4', 'description' => 'Only Namecheap: the IPv4 address of this shop, the same that you allow there.'],
            ['name' => 'test', 'type' => 'checkbox', 'label' => 'Use the test system of the registrar', 'default' => false, 'required' => false, 'description' => 'Nothing is bought there. It needs an account of its own.'],
            ['name' => 'hosts', 'type' => 'text', 'label' => 'Name servers for new domains', 'required' => false, 'description' => 'Two or more with commas. Empty takes those of the registrar, and your customers can change records here.'],
            ['name' => 'page', 'type' => 'checkbox', 'label' => 'A page to look for domains, in the menu', 'default' => true, 'required' => false],
            ['name' => 'ideas', 'type' => 'checkbox', 'label' => 'Suggest names for game servers', 'default' => true, 'required' => false],
            ['name' => 'cloud', 'type' => 'checkbox', 'label' => 'Customers may connect their own Cloudflare', 'default' => true, 'required' => false, 'description' => 'They type in a token of their own account. The domain is set up there, its records come along, and are still changed here.'],
            ['name' => 'loss', 'type' => 'checkbox', 'label' => 'Stop when a domain costs more than it was sold for', 'default' => true, 'required' => false, 'description' => 'It then waits for you in the admin area. Names with a price of their own always wait.'],
            ['name' => 'by', 'type' => 'placeholder', 'label' => new HtmlString('Bloxent by Zrzur. What was tried and what not stands in the '.$link('https://github.com/bloxent/paymenter-domains', 'description').'.')],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $class = Registrar::KINDS[$this->config('kind')][1] ?? null;
            (Registrar::$pretend ?? ($class ? new $class($this->config) : throw new Refused('setup', 'Choose a registrar.')))->hello();

            return true;
        } catch (Refused|Unsure $e) {
            return $e->getMessage();
        }
    }

    public function boot(): void
    {
        View::addNamespace('bxdomains', __DIR__.'/resources/views');
        Lang::addNamespace('bxdomains', __DIR__.'/lang');
        foreach (['find' => Find::class, 'mine' => Mine::class, 'one' => One::class] as $name => $class) {
            Livewire::component("bxdomains.$name", $class);
        }
        Gate::policy(Name::class, Policy::class);
        Gate::policy(Ending::class, Policy::class);
        $on = fn (string $key): bool => (bool) ($this->config($key) ?? true);
        Set::$is = ['page' => $on('page'), 'loss' => $on('loss'), 'ideas' => $on('ideas'), 'cloud' => $on('cloud')];

        Route::middleware('web')->group(function (): void {
            if (Set::$is['page']) {
                Route::get('/domains', Find::class)->name('bxdomains.find');
            }
            Route::get('/account/domains', Mine::class)->name('bxdomains.mine')->middleware('auth');
        });
        Event::listen('navigation', fn (): array => Set::$is['page'] && Ending::where('is_on', true)->exists() ? [['name' => __('bxdomains::t.menu'), 'url' => route('bxdomains.find'), 'icon' => 'ri-global', 'priority' => 35]] : []);
        Event::listen('navigation.account', fn (): array => ['name' => __('bxdomains::t.mine'), 'url' => route('bxdomains.mine'), 'icon' => 'ri-global', 'params' => [], 'priority' => 14]);

        // A payment only moves a date in Paymenter. Here it reaches the registry.
        Event::listen(Updated::class, function (Updated $event): void {
            if ($event->service->wasChanged(['expires_at', 'status'])) {
                Name::of($event->service)?->later();
            }
        });
        on('call', function ($component, $method): void {
            if ($component instanceof Cart) {
                $this->buys = $method === 'checkout';
            }
        });
        Event::listen('eloquent.creating: '.Order::class, function (Order $order): void {
            if ($this->buys) {
                self::allow(\App\Classes\Cart::items(), $order->user ?? Auth::user());
            }
        });
        // The bill names the domain.
        Event::listen('eloquent.creating: '.InvoiceItem::class, function (InvoiceItem $item): void {
            if ($item->reference_type === Service::class && ($name = self::named((int) $item->reference_id)) && ! str_contains((string) $item->description, $name)) {
                $item->description = trim("$name, {$item->description}", ', ');
            }
        });
        on('render', fn ($component) => $component instanceof Cart ? function (string $html, callable $replace): void {
            $ours = self::inCart(\App\Classes\Cart::items());
            if ($ours->isNotEmpty() && ($at = strrpos($html, '</')) !== false) {
                $replace(substr($html, 0, $at).view('bxdomains::in-cart', ['names' => $ours, 'whole' => ! Auth::check() || Owner::whole(Auth::user())])->render().substr($html, $at));
            }
        } : null);

        Event::listen('bxguard.data', fn (User $user): array => ['domains' => ['owner' => Person::where('user_id', $user->id)->first()?->data, 'names' => Name::whereIn('service_id', $user->services()->pluck('id'))->pluck('name')->all()]]);
        Event::listen('bxguard.forget', function (User $user): void {
            Person::where('user_id', $user->id)->delete();
        });
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Shelf::look())->name('bxdomains-prices')->dailyAt('04:20')->withoutOverlapping(60)->onOneServer();
            Schedule::call(fn () => Keeper::sweep())->name('bxdomains-keeper')->everyTenMinutes()->withoutOverlapping(20)->onOneServer();
        }
    }

    private static function named(int $service): ?string
    {
        $name = Name::where('service_id', $service)->latest('id')->value('name');
        if (! $name) {
            $service = Service::find($service);
            $name = $service && Ending::where('product_id', $service->product_id)->exists() ? Word::ascii($service->properties()->where('key', 'domain')->value('value')) : null;
        }

        return $name ? Word::shown($name) : null;
    }

    /** @return \Illuminate\Support\Collection<int, array{name: ?string, ending: Ending, way: string}> */
    private static function inCart(mixed $items): \Illuminate\Support\Collection
    {
        $endings = Ending::whereIn('product_id', collect($items)->pluck('product_id'))->get()->keyBy('product_id');

        return collect($items)->filter(fn ($item): bool => $endings->has($item->product_id))->map(fn ($item): array => ['name' => Word::ascii($item->checkout_config['domain'] ?? null), 'ending' => $endings[$item->product_id], 'way' => (string) ($item->checkout_config['way'] ?? ''), 'quantity' => (int) $item->quantity])->values();
    }

    /** Nobody pays for a domain that cannot become theirs. */
    public static function allow(mixed $items, ?User $user): void
    {
        $seen = [];
        foreach (self::inCart($items) as $one) {
            $name = $one['name'];
            if (! $name || Word::before($name, $one['ending']->ending) === null || $one['quantity'] > 1) {
                throw new DisplayException(__('bxdomains::t.wrong', ['ending' => '.'.$one['ending']->ending]));
            }
            if (isset($seen[$name]) || Name::where('name', $name)->whereNotIn('state', [Name::ENDED, Name::GONE, Name::TAKEN])->exists()) {
                throw new DisplayException(__('bxdomains::t.taken_here', ['domain' => Word::shown($name)]));
            }
            $seen[$name] = true;
        }
        if ($seen && $user && ! Owner::whole($user)) {
            throw new DisplayException(__('bxdomains::t.owner_first'));
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function getProductConfig($values = []): array
    {
        return [['name' => 'about', 'type' => 'placeholder', 'label' => new HtmlString('Which ending this product sells is chosen under <b>Domains, Endings</b>. There you can also make the products for many endings at once.')]];
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        $ending = Ending::where('product_id', $product->id)->first();
        if (! $ending) {
            return [];
        }

        return [
            ['name' => 'domain', 'type' => 'text', 'label' => __('bxdomains::t.domain'), 'required' => true, 'placeholder' => 'example.'.Word::shown($ending->ending), 'validation' => [function (string $field, mixed $value, callable $fail) use ($ending): void {
                $name = Word::ascii(is_string($value) ? $value : null);
                $name && Word::before($name, $ending->ending) !== null || $fail(__('bxdomains::t.wrong', ['ending' => '.'.Word::shown($ending->ending)]));
            }]],
            ['name' => 'way', 'type' => 'select', 'label' => __('bxdomains::t.way'), 'required' => true, 'default' => 'new', 'options' => ['new' => __('bxdomains::t.way_new')] + ($ending->moves ? ['move' => __('bxdomains::t.way_move')] : [])],
        ];
    }

    public function createServer(Service $service, $settings, $properties): array
    {
        $name = Keeper::order($service, $properties);
        if ($name->state === Name::STUCK) {
            throw new Refused((string) $name->note, "{$name->name}: ".($name->said ?: $name->note));
        }

        return ['domain' => $name->shown()];
    }

    /** Not paid: it is not renewed. Nothing is switched off, the domain belongs to the customer until its end. */
    public function suspendServer(Service $service, $settings, $properties): bool
    {
        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties): bool
    {
        Name::of($service)?->later();

        return true;
    }

    /** Never deletes a domain. It runs to its end, and is not paid for any longer. */
    public function terminateServer(Service $service, $settings, $properties): bool
    {
        $name = Name::of($service);
        if ($name?->state === Name::RUNNING || $name?->state === Name::STUCK && $name->seen_until) {
            try {
                $name->registrar()->stop($name->name);
            } catch (Refused $e) {
                if ($e->reason !== 'cannot') {
                    throw $e;
                }
            }
        }
        $name?->cloud()->delete();
        $name?->update(['state' => Name::ENDED, 'was' => null, 'note' => null, 'code' => null]);

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        return Name::of($service) ? [['type' => 'view', 'name' => 'domain', 'label' => __('bxdomains::t.domain')]] : [];
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        return view('bxdomains::on-service', ['service' => $service]);
    }
}
