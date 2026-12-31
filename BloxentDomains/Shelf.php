<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use App\Models\Category;
use App\Models\Product;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Ending;

/** Fills the shop: one product for every ending, with prices out of what the registrar asks. */
final class Shelf
{
    /** @return list<string> */
    public static function read(string $typed): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $one): ?string => ($one = ltrim(trim($one), '.')) === '' ? null : Word::ascii($one), preg_split('/[\s,;]+/u', $typed)))));
    }

    /**
     * @param  list<string>  $endings
     * @param  float  $rate  how much one unit of the money of the registrar is in the money of the shop
     * @return array{made: int, without: list<string>, more: list<string>}
     */
    public static function fill(Server $server, array $endings, Category $category, string $money, float $percent, float $plus, float $rate): array
    {
        $registrar = Registrar::of($server);
        $costs = $registrar->prices($endings);
        $made = 0;
        $without = $more = [];
        foreach (array_values($endings) as $at => $ending) {
            $cost = $costs[$ending] ?? null;
            // The dearer of the two: a cheap first year is not what every later year costs.
            $dearest = max((float) ($cost['register'] ?? 0), (float) ($cost['renew'] ?? 0));
            if ($dearest <= 0) {
                $without[] = $ending;
            } elseif ($registrar->asks($ending)) {
                // Its registry wants more of the owner than this extension asks.
                $more[] = $ending;
                $dearest = 0;
            }
            DB::transaction(function () use ($server, $at, $ending, $category, $money, $percent, $plus, $rate, $cost, $dearest, &$made): void {
                $one = Ending::firstOrNew(['ending' => $ending]);
                $one->fill(['server_id' => $server->id, 'costs' => $cost ?? $one->costs, 'seen_at' => $cost ? now() : $one->seen_at]);
                $one->exists || $one->sort = min(999, $at + 1);
                if (! $one->product_id) {
                    $product = new Product;
                    $product->forceFill(['name' => '.'.Word::shown($ending), 'slug' => 'domain-'.Str::slug(str_replace('.', '-', $ending)), 'category_id' => $category->id, 'server_id' => $server->id, 'allow_quantity' => 'disabled', 'hidden' => $dearest <= 0])->save();
                    $plan = $product->plans()->create(['name' => '1 year', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'year']);
                    $plan->prices()->create(['currency_code' => $money, 'price' => self::price($dearest * $rate, $percent, $plus), 'setup_fee' => 0]);
                    $one->product_id = $product->id;
                    $made++;
                }
                $one->save();
            });
        }

        return ['made' => $made, 'without' => $without, 'more' => $more];
    }

    public static function price(float $cost, float $percent, float $plus): float
    {
        return $cost <= 0 ? 0.0 : ceil(round($cost * (1 + $percent / 100) + $plus, 4)) - .01;
    }

    /** The prices of the registrar, once a day. */
    public static function look(): void
    {
        foreach (Ending::with('server.settings')->whereNotNull('server_id')->get()->groupBy('server_id') as $ones) {
            try {
                $costs = $ones->first()->registrar()->prices($ones->pluck('ending')->all());
            } catch (Refused|Unsure $e) {
                report($e);

                continue;
            }
            foreach ($ones as $one) {
                isset($costs[$one->ending]) && $one->update(['costs' => $costs[$one->ending], 'seen_at' => now()]);
            }
        }
    }

    /** What is left of a year, or null when nobody knows. */
    public static function left(Ending $one): ?array
    {
        $cost = $one->costs['renew'] ?? $one->costs['register'] ?? null;
        $plan = $one->product?->plans->first(fn ($plan) => $plan->type === 'recurring' && $plan->billing_unit === 'year');
        $price = $plan?->prices->firstWhere('currency_code', $one->costs['money'] ?? '');

        return $cost === null || ! $price ? null : ['left' => round((float) $price->price - $cost * $plan->billing_period, 2), 'money' => $one->costs['money']];
    }
}
