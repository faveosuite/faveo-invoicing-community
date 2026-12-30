<?php

namespace Tests\Unit\Backend\Model\Payment;

use App\Payment_log;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class PaymentLogTest extends DBTestCase
{
    use DatabaseTransactions;

    public function test_record_writes_one_payment_log_row(): void
    {
        Payment_log::record('payer@test.local', 'stripe', 'failed', 'ORD-1', 'card declined', 100, 'Product renew');

        $row = Payment_log::where('order', 'ORD-1')->latest('id')->firstOrFail();
        $this->assertSame(['payer@test.local', 'stripe', 'failed', 'card declined', 'Product renew'],
            [$row->from, $row->payment_method, $row->status, $row->exception, $row->payment_type]);
    }
}
