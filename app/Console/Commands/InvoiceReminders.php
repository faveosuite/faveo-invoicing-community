<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Mailjob\Condition;
use App\Model\Order\Invoice;
use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;

/** Reminds customers of an unpaid invoice the set number of days after it was made (3 and 7 by default). */
class InvoiceReminders extends Command
{
    protected $signature = 'invoice:reminders';

    protected $description = 'Email customers about invoices that are still unpaid';

    public function handle(): int
    {
        foreach (Condition::dayList('invoiceReminder') as $days) {
            Invoice::with('user')
                ->whereIn('status', ['pending', 'partially paid'])
                ->where('grand_total', '>', 0)
                ->whereDate('date', Date::today()->subDays($days))
                ->each(function (Invoice $invoice): void {
                    $outstanding = $invoice->outstanding();
                    if ($invoice->user && $outstanding > 0) {
                        Notifier::send('invoice_overdue', $invoice->user, [
                            'number' => $invoice->number,
                            'total' => currencyFormat($outstanding, (string) $invoice->currency),
                            'date' => Date::parse($invoice->date)->format('M d, Y'),
                            'invoiceurl' => url('my-invoice/'.$invoice->id),
                        ]);
                    }
                });
        }

        return self::SUCCESS;
    }
}
