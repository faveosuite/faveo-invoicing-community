<?php

declare(strict_types=1);

namespace App\Model\Payment;

use Illuminate\Database\Eloquent\Model;

/** A refund the gateway reported. Recorded only: the admin decides what it means for the order. */
class PaymentRefund extends Model
{
    protected $fillable = ['payment_id', 'payment_attempt_id', 'invoice_id', 'gateway', 'gateway_refund_id', 'amount_minor', 'currency', 'reason'];

    protected $casts = ['amount_minor' => 'integer'];
}
