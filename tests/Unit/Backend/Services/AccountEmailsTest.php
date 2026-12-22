<?php

namespace Tests\Unit\Backend\Services;

use App\Events\UserRegisteredEvent;
use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Tests\DBTestCase;

class AccountEmailsTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local']);
    }

    /** @return list<array{to: string, subject: string}> */
    private function mails(): array
    {
        return Bus::dispatched(SendEmail::class)->map(fn (SendEmail $job): array => (fn () => ['to' => $this->to, 'subject' => $this->subject])->call($job))->values()->all();
    }

    public function test_password_email_and_two_step_changes_each_send_one_email(): void
    {
        $user = User::factory()->create(['email' => 'old_'.uniqid().'@test.local']);
        $old = $user->email;
        Bus::fake();

        $user->update(['password' => Hash::make('Another#Pass1')]);
        $user->update(['email' => 'new_'.uniqid().'@test.local']);
        $user->update(['is_2fa_enabled' => 1]);
        $user->update(['first_name' => 'Renamed']); // nothing to tell

        $this->assertSame([
            ['to' => $old, 'subject' => 'Your password was changed'],
            ['to' => $old, 'subject' => 'Your email address was changed'],
            ['to' => $user->email, 'subject' => 'Two-step verification was turned on'],
        ], $this->mails());
    }

    public function test_a_new_account_sends_no_change_emails(): void
    {
        Bus::fake();

        User::factory()->create();

        $this->assertSame([], $this->mails());
    }

    public function test_sign_up_tells_the_admin_and_welcomes_a_customer_who_needs_no_verification(): void
    {
        StatusSetting::query()->update(['emailverification_status' => 0, 'mobileverification_status' => 0, 'msg91_status' => 0]);
        $user = User::factory()->create();
        Bus::fake();
        \App\Model\Notify\NotifyTemplateDraft::where('template', 'new_signup')->update(['active' => true]);

        UserRegisteredEvent::dispatchSafely($user, 'register');

        $this->assertSame([
            ['to' => 'admin@test.local', 'subject' => 'New registration for '.Setting::find(1)->title],
            ['to' => $user->email, 'subject' => 'Welcome to '.Setting::find(1)->title],
        ], $this->mails());
    }

    public function test_a_customer_who_must_verify_is_welcomed_only_after_verifying(): void
    {
        StatusSetting::query()->update(['emailverification_status' => 1]);
        $user = User::factory()->create(['email_verified' => 0]);
        Bus::fake();

        UserRegisteredEvent::dispatchSafely($user, 'register');
        $this->assertNotContains($user->email, array_column($this->mails(), 'to'));

        UserRegisteredEvent::dispatchSafely($user, 'verify');
        $this->assertContains(['to' => $user->email, 'subject' => 'Welcome to '.Setting::find(1)->title], $this->mails());
    }
}
