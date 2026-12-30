<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use RuntimeException;

/** The invoice is paid, void, or owes nothing: there is nothing to charge. */
class NothingToCollect extends RuntimeException
{
}
