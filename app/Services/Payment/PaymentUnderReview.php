<?php

declare(strict_types=1);

namespace App\Services\Payment;

use RuntimeException;

/** The gateway took the money, but it could not be applied to the invoice: an admin checks it, and the customer must not pay again. */
class PaymentUnderReview extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('message.payment_under_review_wait'));
    }
}
