<?php

namespace App\Console;

use App\BillingLog\Console\Commands\DeleteLogs;
use App\Console\Commands\BillingDispatchEvents;
use App\Console\Commands\BillingMoveLegacy;
use App\Console\Commands\BillingNotCharged;
use App\Console\Commands\BillingReconcile;
use App\Console\Commands\BillingRun;
use App\Console\Commands\CleanupActivityLogs;
use App\Console\Commands\CleanupReleaseFiles;
use App\Console\Commands\CleanupMsg91Reports;
use App\Console\Commands\DropTables;
use App\Console\Commands\ExpiryCron;
use App\Console\Commands\FailedMessageDelivery;
use App\Console\Commands\GenerateSeoFiles;
use App\Console\Commands\HelpdeskPrune;
use App\Console\Commands\HelpdeskSubscriptionExpiryEvents;
use App\Console\Commands\HelpdeskWebhooksDeliver;
use App\Console\Commands\Inspire;
use App\Console\Commands\Install;
use App\Console\Commands\InstallDB;
use App\Console\Commands\invoiceDeletion;
use App\Console\Commands\InvoiceReminders;
use App\Console\Commands\moveImages;
use App\Console\Commands\PaymentsHealthSummary;
use App\Console\Commands\RefreshOrderFeatures;
use App\Console\Commands\PostExpiryCron;
use App\Console\Commands\ReconcilePayments;
use App\Console\Commands\ReoonLogsDeletion;
use App\Console\Commands\ReplayGatewayEvents;
use App\Console\Commands\SendCloudEvents;
use App\Console\Commands\SetupTestEnv;
use App\Console\Commands\SuggestOrganizations;
use App\Console\Commands\SyncDatabaseToLatestVersion;
use App\Jobs\DeleteExpiredCloudInstances;
use App\Console\Commands\UpdateGeoDatabase;
use App\Model\Mailjob\Condition;
use File;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Schema;
use Override;

class Kernel extends ConsoleKernel
{
    /** @var array<mixed> */
    protected $commands = [
        UpdateGeoDatabase::class,
        Inspire::class,
        ReplayGatewayEvents::class,
        ReconcilePayments::class,
        BillingDispatchEvents::class,
        BillingReconcile::class,
        BillingRun::class,
        BillingNotCharged::class,
        BillingMoveLegacy::class,
        PaymentsHealthSummary::class,
        RefreshOrderFeatures::class,
        InvoiceReminders::class,
        Install::class,
        DropTables::class,
        InstallDB::class,
        ExpiryCron::class,
        SetupTestEnv::class,
        SyncDatabaseToLatestVersion::class,
        PostExpiryCron::class,
        moveImages::class,
        invoiceDeletion::class,
        CleanupMsg91Reports::class,
        DeleteLogs::class,
        ReoonLogsDeletion::class,
        FailedMessageDelivery::class,
        GenerateSeoFiles::class,
        CleanupActivityLogs::class,
        SuggestOrganizations::class,
        HelpdeskWebhooksDeliver::class,
        HelpdeskSubscriptionExpiryEvents::class,
        HelpdeskPrune::class,
        CleanupReleaseFiles::class,
        SendCloudEvents::class,
    ];

    #[Override]
    protected function schedule(Schedule $schedule): void
    {
        // Checkout payments left unfinished (closed tab, missed webhook) are re-checked with the gateway.
        $schedule->command('payments:reconcile')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('payments:health')->dailyAt('06:00')->onOneServer();
        // Billing outbox: deliver recorded events (emails, license sync, alerts) each minute.
        $schedule->command('billing:dispatch-events')->everyMinute()->withoutOverlapping(10)->onOneServer();
        $schedule->command('billing:reconcile')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
        // Hourly so a gateway's lead time (Razorpay debits after a 36 h notice) is never missed by a day; repeats do nothing new.
        $schedule->command('billing:run')->hourly()->withoutOverlapping(55)->onOneServer();
        $schedule->command('payments:replay --failed')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();
        $schedule->command('app:failed-message-delivery')->hourly();
        $schedule->command('seo:generate-files')->hourly();
        // A no-op until a MaxMind key is saved (Settings → Third-Party Integrations → Geolocation)
        $schedule->command('geo:update-database')->weekly()->onOneServer();

        // Faveo Cloud outbox: send what's due each minute; once a day resend every cloud license.
        $schedule->command('cloud:events')->everyMinute()->withoutOverlapping(10)->onOneServer()->runInBackground();
        $schedule->command('cloud:events --reconcile')->dailyAt('02:30')->onOneServer();
        // The order list's feature filter: catches what changes with time alone (an admin change running out).
        $schedule->command('orders:refresh-features')->dailyAt('03:00')->withoutOverlapping(120)->onOneServer();

        // Helpdesk integration: webhook retries, expiry events, housekeeping.
        $schedule->command('helpdesk:webhooks-deliver')->everyMinute()->withoutOverlapping(10)->onOneServer();
        $schedule->command('helpdesk:subscription-expiry-events')->dailyAt('06:00')->onOneServer();
        $schedule->command('helpdesk:prune')->dailyAt('03:30')->onOneServer();

        $this->scheduleConfigurableTasks($schedule);
    }

    public function scheduleConfigurableTasks(Schedule $schedule): void
    {
        // schedule() also runs when `migrate` boots, before these columns exist.
        if (! $this->isInstalled() || ! Schema::hasColumn('conditions', 'active')) {
            return;
        }

        foreach (Condition::where('active', true)->orderBy('id')->get() as $task) {
            $event = match (true) {
                $task->job === 'cloud' => $schedule->job(new DeleteExpiredCloudInstances), // a queued job, not a command
                $task->command !== null => $schedule->command($task->command),
                default => null,
            };
            if ($event === null) {
                continue;
            }

            // Billing tasks (reminders, deleting what ended) look for what falls on one exact day: always daily.
            $this->getCondition($event, in_array($task->job, Condition::BILLING_JOBS, true) ? ['condition' => 'daily', 'at' => ''] : $task->frequency());

            if ($task->is_background) {
                $event->runInBackground();
            }
        }
    }

    /**
     * @param  array<mixed>  $command
     */
    public function getCondition(mixed $schedule, array $command): mixed
    {
        return match ($command['condition']) {
            'everyFiveMinutes' => $schedule->everyFiveMinutes(),
            'everyTenMinutes' => $schedule->everyTenMinutes(),
            'everyThirtyMinutes' => $schedule->everyThirtyMinutes(),
            'hourly' => $schedule->hourly(),
            'daily' => $schedule->daily(),
            'dailyAt' => $schedule->dailyAt($command['at']),
            'weekly' => $schedule->weekly(),
            'monthly' => $schedule->monthly(),
            'yearly' => $schedule->yearly(),
            default => $schedule->everyMinute(),
        };
    }

    #[Override]
    protected function commands(): void
    {
        require base_path('routes/console.php');
    }

    private function isInstalled(): bool
    {
        // The env file actually loaded: .env in production, .env.testing under APP_ENV=testing (CI).
        return File::exists(app()->environmentFilePath()) && config('custom.db_install') == 1;
    }
}
