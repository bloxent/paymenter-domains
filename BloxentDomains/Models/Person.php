<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Models;

use Illuminate\Database\Eloquent\Model;

class Person extends Model
{
    protected $table = 'ext_bxdomains_people';

    protected $guarded = [];

    protected $hidden = ['data'];

    protected $casts = ['data' => 'encrypted:array'];
}
