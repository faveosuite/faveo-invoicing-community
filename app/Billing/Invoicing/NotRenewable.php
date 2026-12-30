<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

use RuntimeException;

/** The subscription has no billing period or its plan does not renew on a calendar interval. */
class NotRenewable extends RuntimeException
{
}
