<?php

namespace Tests\Unit\Backend\Services;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Services\JobFailedAlert;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\DBTestCase;

class JobFailedAlertTest extends DBTestCase
{
    use DatabaseTransactions;

    private function failed(string $name): JobFailed
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn($name);
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('getRawBody')->andReturn('{"url":"secret-reset-link"}');
        $job->shouldReceive('getJobId')->andReturn('42');

        return new JobFailed('database', $job, new RuntimeException('boom'));
    }

    public function test_alerts_the_admin_once_an_hour_per_job_and_never_for_emails(): void
    {
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
        Cache::forget('job_failed_alert:App\Jobs\ReportExport');
        Bus::fake();
        $alert = new JobFailedAlert;

        $alert->handle($this->failed('App\Jobs\ReportExport'));
        $alert->handle($this->failed('App\Jobs\ReportExport')); // same hour: quiet
        $alert->handle($this->failed(SendEmail::class)); // a failed email doesn't email

        Bus::assertDispatchedTimes(SendEmail::class, 1);
        Bus::assertDispatched(SendEmail::class, fn (SendEmail $job): bool => (fn (): bool => $this->to === 'admin@test.local'
            && str_contains((string) ($this->replace['message'] ?? ''), 'RuntimeException')
            && str_contains((string) ($this->replace['message'] ?? ''), 'boom')
            && ! str_contains((string) ($this->replace['message'] ?? ''), 'secret-reset-link'))->call($job));
    }
}
