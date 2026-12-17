<?php

namespace Tests\Unit\Backend\Services\Payment;

use App\Http\Controllers\Order\InvoiceController;
use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Mailjob\Condition;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Payment;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\PaymentReceipt;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Tests\DBTestCase;

/** The customer emails about money: receipt, new invoice, unpaid reminder, credit. */
class MoneyEmailsTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
    }

    /** @return list<array{to: string, subject: string, replace: array<string, mixed>}> */
    private function mails(): array
    {
        return Bus::dispatched(SendEmail::class)->map(fn (SendEmail $job): array => (fn () => [
            'to' => $this->to, 'subject' => $this->subject, 'replace' => $this->replace,
        ])->call($job))->values()->all();
    }

    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->create(['grand_total' => 100, 'currency' => 'USD', 'status' => 'pending', ...$attributes]);
    }

    public function test_a_receipt_lists_what_was_paid_and_what_is_still_due(): void
    {
        $invoice = $this->invoice();
        $payment = Payment::create(['user_id' => $invoice->user_id, 'amount' => 40, 'currency' => 'USD', 'payment_method' => 'bank transfer', 'payment_status' => 'success', 'invoice_id' => 0, 'parent_id' => 0]);
        $payment->invoices()->attach($invoice->id, ['amount' => 40]);

        PaymentReceipt::send($payment);

        [$mail] = $this->mails();
        $this->assertSame($invoice->user->email, $mail['to']);
        $this->assertStringStartsWith('Payment receipt for ', $mail['subject']);
        $this->assertStringContainsString('Invoice '.$invoice->number, $mail['replace']['details']);
        $this->assertStringContainsString('Still due on '.$invoice->number, $mail['replace']['details']);
        $this->assertSame(url('my-invoice/'.$invoice->id), $mail['replace']['url']);
    }

    public function test_an_admin_made_invoice_is_emailed_with_its_lines(): void
    {
        $invoice = $this->invoice();
        InvoiceItem::create(['invoice_id' => $invoice->id, 'product_name' => 'Help & Desk', 'subtotal' => 100]);

        resolve(InvoiceController::class)->sendMail($invoice->user_id, $invoice->id);

        [$mail] = $this->mails();
        $this->assertSame('Invoice '.$invoice->number.' is ready', $mail['subject']);
        $this->assertStringContainsString('Help &amp; Desk', $mail['replace']['content']);
    }

    public function test_unpaid_invoices_are_reminded_on_the_set_days_only(): void
    {
        Condition::updateOrCreate(['job' => 'invoiceReminder'], ['command' => 'invoice:reminders', 'value' => 'daily', 'active' => true, 'days' => [3]]);
        $due = $this->invoice(['date' => now()->subDays(3)->toDateString()]);
        $this->invoice(['date' => now()->subDays(2)->toDateString()]);
        $this->invoice(['date' => now()->subDays(3)->toDateString(), 'status' => 'success']);
        $this->invoice(['date' => now()->subDays(3)->toDateString(), 'billing_reason' => 'renewal']); // the billing engine sends its own overdue emails

        Artisan::call('invoice:reminders');

        $this->assertSame([$due->user->email], array_column($this->mails(), 'to'));
        $this->assertSame('Invoice reminder for '.$due->number, $this->mails()[0]['subject']);
    }

    public function test_credit_added_tells_the_customer_the_new_balance(): void
    {
        $user = User::factory()->create();
        $credits = resolve(CreditBalanceService::class);
        $credits->grant($user->id, 'USD', 25, 'overpayment');

        $credits->tellCustomer($user->id, 'USD', 25, 'The order changed.');

        [$mail] = $this->mails();
        $this->assertStringEndsWith('was added to your account credit', $mail['subject']);
        $this->assertSame('The order changed.', $mail['replace']['reason']);
    }
}
