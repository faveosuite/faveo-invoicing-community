<?php

declare(strict_types=1);

namespace App\Billing\Runner;

/** What one billing run did. */
final class RunReport
{
    /** @var array<string, int> */
    public array $counts = ['reminders' => 0, 'expiring_methods' => 0, 'invoices' => 0, 'charges' => 0, 'retries' => 0, 'cancels' => 0, 'dunning' => 0, 'errors' => 0];

    public function add(string $step): void
    {
        $this->counts[$step]++;
    }
}
