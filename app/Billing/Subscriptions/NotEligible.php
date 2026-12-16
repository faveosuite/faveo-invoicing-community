<?php

declare(strict_types=1);

namespace App\Billing\Subscriptions;

use RuntimeException;

/** The action is not allowed for this subscription now; the message says why (shown to the customer). */
class NotEligible extends RuntimeException
{
}
