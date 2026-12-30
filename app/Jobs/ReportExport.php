<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Http\Controllers\Report\ConcreteExportHandleController;
use App\Services\Notifier;
use App\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReportExport implements ShouldQueue
{
    use Queueable;

    protected ConcreteExportHandleController $exportHandleController;

    public int $tries = 5;

    private const array NAMES = ['users' => 'user', 'invoices' => 'invoice', 'orders' => 'order', 'tenats' => 'tenant'];

    public int $timeout = 300;

    /**
     * Create a new job instance.
     */
    public function __construct(protected mixed $reportType, protected mixed $selectedColumns, protected mixed $searchParams, protected mixed $email)
    {
        $exportHandleController = new ConcreteExportHandleController($this->reportType, $this->selectedColumns, $this->searchParams, $this->email);
        $this->exportHandleController = $exportHandleController;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Runs on a queue worker with no session: act as the admin who asked for it, so its
        // date filters and exported dates use their timezone (userTimezone()), as on screen.
        $requester = User::where('email', $this->email)->first();
        if ($requester) {
            Auth::setUser($requester);
        }

        try {
            $response = $this->export();
            if ($response instanceof JsonResponse && $response->status() >= 400) {
                $this->mailFailure($requester, (string) ($response->getData(true)['message'] ?? ''));
            }
        } catch (Throwable $exception) {
            // most often "no data to export": retrying won't change that, so tell the admin instead
            Log::warning('Report export failed', ['report' => $this->reportType, 'exception' => $exception]);
            $this->mailFailure($requester, $exception->getMessage());
        } finally {
            resolve('auth')->forgetGuards(); // the worker is long-lived; don't leak this user into the next job
        }
    }

    private function export(): ?JsonResponse
    {
        if ($this->reportType === 'tenats') {
            $this->exportHandleController->tenantExports($this->selectedColumns, $this->searchParams, $this->email); // throws on failure

            return null;
        }

        return match ($this->reportType) {
            'users' => $this->exportHandleController->userExports($this->selectedColumns, $this->searchParams, $this->email),
            'invoices' => $this->exportHandleController->invoiceExports($this->selectedColumns, $this->searchParams, $this->email),
            'orders' => $this->exportHandleController->orderExports($this->selectedColumns, $this->searchParams, $this->email),
            default => null,
        };
    }

    private function mailFailure(?User $requester, string $reason): void
    {
        if ($requester) {
            Notifier::send('report_failed', $requester, ['report' => self::NAMES[$this->reportType] ?? (string) $this->reportType, 'reason' => e($reason)]);
        }
    }
}
