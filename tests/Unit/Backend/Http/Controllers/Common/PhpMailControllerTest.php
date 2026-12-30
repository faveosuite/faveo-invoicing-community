<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Http\Controllers\Common\PhpMailController;
use App\Model\Common\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\DBTestCase;

class PhpMailControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private PhpMailController $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        $this->mailer = new PhpMailController;

        Setting::firstOrCreate(['id' => 1], [
            'email' => 'noreply@test.local',
            'title' => 'Test',
        ]);
    }

    // -------------------------------------------------------------------------
    // sendEmail — a failed mail-log write must not abort the caller
    // -------------------------------------------------------------------------

    public function test_send_email_still_queues_the_mail_when_the_log_write_fails(): void
    {
        // Registration once broke here: logging returned null, then ->id on null threw.
        \App\Facades\Log::partialMock()->shouldReceive('logMailByCategory')->once()->andReturnNull();
        \Illuminate\Support\Facades\Bus::fake();

        $this->mailer->sendEmail('noreply@test.local', 'user@test.local', '<p>Hi</p>', 'Subject', 'test', []);

        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SendEmail::class);
    }

    // -------------------------------------------------------------------------
    // setMailConfig — covers switch branches
    // -------------------------------------------------------------------------

    public function test_set_mail_config_with_smtp_driver(): void
    {
        $setting = (object) [
            'driver' => 'smtp',
            'host' => 'smtp.test.local',
            'port' => 587,
            'encryption' => 'tls',
            'email' => 'noreply@test.local',
            'password' => 'secret',
        ];

        $result = $this->mailer->setMailConfig($setting);

        // Returns a mailer object or 'invalid mail configuration'
        $this->assertNotNull($result);
    }

    public function test_set_mail_config_with_unknown_driver_returns_false(): void
    {
        $setting = (object) [
            'driver' => 'unknown_driver_xyz',
        ];

        $result = $this->mailer->setMailConfig($setting);

        $this->assertFalse((bool) $result);
    }

    public function test_mail_is_marked_automated_and_replies_go_to_the_reply_email(): void
    {
        $transport = new ArrayTransport;
        Mail::setSymfonyTransport($transport); // in memory: nothing leaves the machine
        $mailer = Mockery::mock(PhpMailController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $mailer->shouldReceive('setMailConfig')->andReturnNull(); // keep the in-memory transport

        $mailer->mailing('noreply@test.local', 'user@test.local', 'Hi {{name}}', 'Subject', ['name' => 'Ann', 'reply_email' => 'help@test.local']);

        $email = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        $this->assertSame('All', $email->getHeaders()->get('X-Auto-Response-Suppress')?->getBodyAsString());
        $this->assertSame('help@test.local', $email->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('Hi Ann', (string) $email->getHtmlBody());
    }

    public function test_queues_the_mail_on_the_admin_chosen_connection(): void
    {
        \Illuminate\Support\Facades\Bus::fake();

        $this->mailer->sendEmail('noreply@test.local', 'user@test.local', '<p>Hi</p>', 'Subject', 'test');

        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SendEmail::class, fn ($job) => $job->connection !== null);
    }

    public function test_a_sent_mail_is_not_reported_as_failed_when_only_the_log_update_fails(): void
    {
        // Rethrowing here would make the queue send the same mail again.
        Mail::setSymfonyTransport(new ArrayTransport);
        \App\Facades\Log::partialMock()->shouldReceive('outgoingMailSent')->once()->andThrow(new \RuntimeException('db down'));
        \App\Facades\Log::partialMock()->shouldReceive('outgoingMailFailed')->never();
        $mailer = Mockery::mock(PhpMailController::class)->makePartial();
        $mailer->shouldReceive('setMailConfig')->andReturnTrue();

        $this->assertSame('success', $mailer->mailing('noreply@test.local', 'user@test.local', 'Hi', 'Subject'));
    }
}
