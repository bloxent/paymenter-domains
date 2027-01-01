<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Models;

use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Servers\BloxentDomains\Cloudflare;

/** A domain that is kept in the Cloudflare account of the customer, with the key they gave us for it. */
class Cloud extends Model
{
    protected $table = 'ext_bxdomains_clouds';

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $casts = ['token' => 'encrypted', 'hosts' => 'array', 'before' => 'array'];

    public function opens(string $domain): Cloudflare
    {
        return new Cloudflare($this->token, $domain, $this->zone);
    }
}
