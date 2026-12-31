<?php

namespace Paymenter\Extensions\Servers\BloxentDomains\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Paymenter\Extensions\Servers\BloxentDomains\Keeper;
use Paymenter\Extensions\Servers\BloxentDomains\Models\Name;

class Keep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        if ($name = Name::find($this->id)) {
            Keeper::step($name);
        }
    }
}
