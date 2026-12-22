<?php

namespace App\Http\Controllers\Common;

use App\EmailValidationResults;
use App\FailedWhatsappMessage;
use App\Jobs\SendWhatsappMessage;
use App\Model\Common\MsgDeliveryReports;
use App\Model\Mailjob\Condition;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Payment\Plan;
use App\Model\Product\Subscription;
use App\Plugins\Stripe\Controllers\SettingsController;
use App\Services\FeatureEndReminders;
use App\User;
use Carbon\CarbonImmutable;
use DB;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Date;
use Session;

class CronController extends BaseCronController
{
    protected ?Subscription $subscription = null;

    protected Order $order;

    protected User $user;

    protected Invoice $invoice;

    protected Client $client;

    protected mixed $PostSubscriptionHandle = null;

    public function __construct()
    {
        $subscription = new Subscription;
        $this->sub = $subscription; // @phpstan-ignore property.notFound

        $plan = new Plan;
        $this->plan = $plan; // @phpstan-ignore property.notFound

        $order = new Order;
        $this->order = $order;

        $user = new User;
        $this->user = $user;

        $invoice = new Invoice;
        $this->invoice = $invoice;

        $payment = new Payment;
        $this->payment = $payment; // @phpstan-ignore property.notFound

        $stripeController = new SettingsController;
        $this->stripeController = $stripeController; // @phpstan-ignore property.notFound

        $this->client = new Client;
    }

    public function eachSubscription(): void
    {
        if (Condition::isActive('expiryMail')) {
            $this->remindFeatureEnds('subscription_expiring', Condition::dayList('expiryMail'), 1);
        }
    }

    public function postRenewalNotify(): void
    {
        if (Condition::isActive('postExpirymail')) {
            $this->remindFeatureEnds('subscription_expired', Condition::dayList('postExpirymail'), -1);
        }
    }

    /**
     * One email per order for everything it loses on each chosen day: the subscription or any of
     * its date features (updates, support, or what the admin defined). Before the day: 1, after: -1.
     *
     * @param  list<int>  $days
     */
    private function remindFeatureEnds(string $template, array $days, int $direction): void
    {
        $reminders = new FeatureEndReminders;
        foreach (array_unique($days) as $day) {
            $date = Date::today()->addDays($day * $direction)->toDateString();
            foreach ($reminders->endingOn($date) as $subId => $what) {
                $sub = Subscription::with(['user', 'order'])->find($subId);
                if ($sub?->user instanceof User && $sub->order instanceof Order) {
                    $this->expiryMail($template, $sub->user, $date, (int) $sub->product_id, $sub->order, $subId, $what);
                }
            }
        }
    }

    /**
     * Deletes old invoices based on specified criteria.
     *
     * This function checks if invoices should be deleted, retrieves old invoices,
     * and deletes invoices that meet specific conditions.
     */
    public function invoicesDeletion(): void
    {
        if (! $this->shouldDeleteInvoices()) {
            return;
        }

        $days = Condition::dayCount('invoice');
        $dueInvoices = $this->getOldInvoices($days);

        foreach ($dueInvoices as $invoice) {
            if ($this->canDeleteInvoice($invoice)) {
                $this->deleteInvoice($invoice);
            }
        }
    }

    public function reoonLogsDeletion(): void
    {
        if (! $this->shouldDeleteReooLogs()) {
            return;
        }

        $days = Condition::dayCount('reoon');
        $logs = $this->getOldReoonLogs($days);
        foreach ($logs as $log) {
            $log->delete();
        }
    }

    public function failedMessageDelivery(): void
    {
        Session::forget('NonReachableUrls');
        $messages = FailedWhatsappMessage::get();
        foreach ($messages as $message) {
            $rawBody = $message->message;
            if ($rawBody != '') {
                dispatch(new SendWhatsappMessage($rawBody))->onQueue('whatsapp');
                $message->delete();
            }
        }
    }

    private function shouldDeleteInvoices(): bool
    {
        return Condition::isActive('invoice');
    }

    private function shouldDeleteReooLogs(): bool
    {
        return Condition::isActive('reoon');
    }

    private function getOldInvoices(mixed $days): mixed
    {
        $date = Date::now()->subDays($days)->toDateString();

        return Invoice::where('status', 'pending')
            ->where('date', '<=', Date::parse($date)->endOfDay())
            // Billing's renewal invoices: dunning still works on them (overdue, suspended, ended) and voids them itself.
            ->where(fn ($q) => $q->whereNull('billing_reason')->orWhere('billing_reason', '!=', 'renewal'))
            ->withoutChargeInFlight()
            ->with(['invoiceItem', 'orders'])
            ->get();
    }

    private function getOldReoonLogs(mixed $days): mixed
    {
        $date = Date::now()->subDays($days)->toDateString();

        return EmailValidationResults::where('created_at', '<=', Date::parse($date)->endOfDay())
            ->get();
    }

    private function canDeleteInvoice(mixed $invoice): bool
    {
        $condition1 = $invoice->is_renewed == 0 &&
            ! $invoice->orderRelation()->exists() &&
            $invoice->invoiceItem()->exists();

        // Linked but only adding to the order (renewal, extras): the order doesn't depend on it.
        $condition2 = ($invoice->is_renewed != 0 || $invoice->isExtrasPurchase()) &&
            $invoice->orderRelation()->exists() &&
            $invoice->invoiceItem()->exists();

        return $condition1 || $condition2;
    }

    private function deleteInvoice(mixed $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            // Delete related InvoiceItem records
            $invoice->invoiceItem()->delete();

            if ($invoice->is_renewed != 0 && $invoice->orderRelation()->exists()) {
                // Delete related OrderRelation records
                $invoice->orderRelation()->delete();
            }

            // Delete the Invoice record
            $invoice->delete();
        });
    }

    public function msgDeletions(): void
    {
        if (! Condition::isActive('msg91Reports')) {
            return;
        }

        $days = (int) Condition::dayCount('msg91Reports');

        CarbonImmutable::startOfTime();

        $to = Date::now()->subDays($days)->endOfDay();

        MsgDeliveryReports::where('created_at', '<=', $to)->delete();
    }
}
