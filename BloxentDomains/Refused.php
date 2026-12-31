<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

use Exception;

/** A clear no: nothing happened at the registrar. The reason is one word of ours, the message what they said. */
class Refused extends Exception
{
    public function __construct(public readonly string $reason, string $said = '')
    {
        parent::__construct($said !== '' ? $said : $reason);
    }
}
