<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use Illuminate\Support\Carbon;

/** A domain as the registrar sees it. */
final readonly class Info
{
    public const string LIVE = 'live';

    /** Ordered, and the registry has not said yes yet. */
    public const string WAIT = 'wait';

    /** On its way here from another registrar. */
    public const string MOVING = 'moving';

    public const string FAILED = 'failed';

    /** @param list<string> $hosts */
    public function __construct(public string $state, public ?Carbon $until = null, public ?Carbon $made = null, public ?bool $locked = null, public array $hosts = [], public string $why = '') {}
}
