<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Http\Controllers\Common\PhpMailController;
use App\Model\Common\Setting;
use App\Model\Common\TemplateType;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Plugins\Payment\Dto\PaymentResult;
use App\Plugins\Payment\Support\Money;
use App\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Money was taken but can't be applied automatically: hold it for the admin and tell both sides. */
class PaymentReviewNotifier
{
    public function flag(?PaymentAttempt $attempt, Invoice $invoice, PaymentResult $result, string $reason, string $source = 'browser'): void
    {
        // The browser return and the webhook both see the same charge: alert once.
        if ($attempt?->status === PaymentAttempt::NEEDS_REVIEW) {
            return;
        }
        $attempt?->update(['status' => PaymentAttempt::NEEDS_REVIEW, 'status_reason' => $reason, 'gateway_charge_id' => $result->reference]);
        Log::warning('Payment needs review', ['invoice' => $invoice->id, 'reference' => $result->reference, 'reason' => $reason, 'source' => $source]);

        $user = $invoice->user;
        if (! emailSendingStatus() || ! $user instanceof User) {
            return;
        }

        try {
            $captured = $result->raw['amount_received'] ?? $result->raw['amount_paid'] ?? $result->raw['amount_total'] ?? null;
            $currency = strtoupper((string) ($result->raw['currency'] ?? $invoice->currency));
            $amount = $captured !== null ? Money::fromMinor((int) $captured, $currency) : (float) $invoice->grand_total;

            PostPaymentService::sendFailedPaymenttoAdmin($invoice, $amount, "Needs review: {$reason}. Invoice {$invoice->number}, gateway charge {$result->reference}. The invoice was not changed: refund the charge from the gateway dashboard, or apply it to the invoice by hand.", $user);
            $this->mailCustomer($user, $invoice, currencyFormat($amount, $currency));
        } catch (Throwable $e) {
            Log::error('Payment review email failed', ['invoice' => $invoice->id, 'error' => $e->getMessage()]);
        }
    }

    private function mailCustomer(User $user, Invoice $invoice, string $total): void
    {
        $setting = Setting::find(1);
        $template = TemplateType::where('name', 'payment_under_review')->with('templates')->first()?->templates?->first();
        if (! $setting instanceof Setting || ! $template) {
            return;
        }
        $contact = getContactData();

        (new PhpMailController)->SendEmail($setting->email, $user->email, $template->data, $template->name, 'payment_under_review', [
            'name' => ucfirst((string) $user->first_name).' '.ucfirst((string) $user->last_name),
            'number' => $invoice->number,
            'total' => $total,
            'contact' => $contact['contact'],
            'logo' => $contact['logo'],
        ], 'payment_under_review');
    }
}
