<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendEmail;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;

/** Emails the admin when a queued job gives up: at most once an hour per job type. */
final class JobFailedAlert
{
    public function handle(JobFailed $event): void
    {
        $job = $event->job->resolveName();

        // A failed email can't announce itself by email (and would loop on a broken mailer).
        if ($job === SendEmail::class || ! Cache::add('job_failed_alert:'.$job, true, now()->addHour())) {
            return;
        }

        $e = $event->exception;
        Notifier::send('system_alert', null, [
            'heading' => 'Background job failed: '.class_basename($job),
            'message' => EmailLayout::details([
                'Job' => $job,
                'Queue' => $event->connectionName.' / '.$event->job->getQueue(),
                'Job ID' => $event->job->getJobId(),
                'Failed at' => getTimeInLoggedInUserTimeZone(now()->toDateTimeString(), systemDateTimeFormat().' T'),
                'Error' => class_basename($e).': '.$e->getMessage(),
                'Where' => $e->getFile().':'.$e->getLine(),
            ]).'<h2>Stack trace</h2><pre style="white-space:pre-wrap;font-size:12px;">'.e($e->getTraceAsString()).'</pre>'
            // Not the job's data: it can hold a reset link or a code. It stays in the failed_jobs table.
            .'<p>Job data: php artisan queue:failed</p>',
        ]);
    }
}
