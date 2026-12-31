<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Models;

use Illuminate\Database\Eloquent\Model;

/** Under which number a registrar knows a person. */
class Handle extends Model
{
    public $timestamps = false;

    protected $table = 'ext_bxdomains_handles';

    protected $guarded = [];

    /** @param callable(): string $make */
    public static function for(int $account, string $hash, callable $make): string
    {
        return self::where(['server_id' => $account, 'hash' => $hash])->value('handle') ?? tap($make(), fn (string $handle) => self::insertOrIgnore(['server_id' => $account, 'hash' => $hash, 'handle' => $handle]));
    }
}
