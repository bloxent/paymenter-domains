<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Models;

use App\Models\Product;
use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Paymenter\Extensions\Servers\BloxentDomains\Registrar;

/** One ending, sold with one product. */
class Ending extends Model
{
    protected $table = 'ext_bxdomains_endings';

    protected $guarded = [];

    protected $casts = ['costs' => 'array', 'is_first' => 'boolean', 'is_on' => 'boolean', 'moves' => 'boolean', 'seen_at' => 'datetime'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function registrar(): Registrar
    {
        return Registrar::of($this->server ?? throw new \Paymenter\Extensions\Servers\BloxentDomains\Refused('setup', 'The account of this ending is gone.'));
    }

    /** Can be bought right now. */
    /** `hidden` is also a property of every model, and from inside a model that one would answer. */
    public function open(): bool
    {
        return $this->is_on && $this->server?->enabled && $this->product && ! $this->product->getAttribute('hidden') && $this->product->stock !== 0 && $this->product->plans->contains(fn ($plan) => $plan->type === 'recurring' && $plan->billing_unit === 'year' && $plan->price()->available);
    }
}
