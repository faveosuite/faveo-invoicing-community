<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

use RuntimeException;

/** The plan has no renewal price in the customer's currency. */
class NoRenewalPrice extends RuntimeException
{
}
