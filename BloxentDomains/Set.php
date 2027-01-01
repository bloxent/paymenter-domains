<?php

namespace Paymenter\Extensions\Servers\BloxentDomains;

/** What counts for all accounts, from the settings of the first one. */
final class Set
{
    /** @var array{page: bool, loss: bool, ideas: bool, cloud: bool} */
    public static array $is = ['page' => true, 'loss' => true, 'ideas' => true, 'cloud' => true];
}
