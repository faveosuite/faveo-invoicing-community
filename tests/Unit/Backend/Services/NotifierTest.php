<?php

namespace Tests\Unit\Backend\Services;

use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Services\Notifier;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\DBTestCase;
use Tests\Unit\Backend\Http\Controllers\Notify\NotifyTestData;

class NotifierTest extends DBTestCase
{
    use DatabaseTransactions;
    use NotifyTestData;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Setting::where('id', 1)->update(['sending_status' => 1, 'company_email' => 'admin@test.local', 'email' => 'noreply@test.local']);
    }

    private function user(string $language = 'en'): User
    {
        return User::factory()->create(['email' => 'cust_'.uniqid().'@test.local', 'first_name' => 'ann', 'last_name' => 'lee', 'language' => $language]);
    }

    /** The queued mail's constructor values, by name. */
    private function sent(): array
    {
        $jobs = Bus::dispatched(SendEmail::class);
        $this->assertCount(1, $jobs);
        $job = $jobs->first();

        return collect(['to', 'subject', 'replace', 'bcc', 'fromName', 'toName'])
            ->mapWithKeys(fn ($p) => [$p => (fn () => $this->{$p})->call($job)])->all();
    }

    public function test_sends_to_the_customer_with_common_and_own_values_and_a_filled_subject(): void
    {
        $draft = $this->makeDraft('n_customer');
        $this->makeTemplate($draft, $this->defaultSet(), 'Invoice {{number}} for {{name}}');
        $user = $this->user();

        $this->assertTrue(Notifier::send('n_customer', $user, ['number' => 'INV-7', 'name' => 'Override']));

        $mail = $this->sent();
        $this->assertSame($user->email, $mail['to']);
        $this->assertSame('Invoice INV-7 for Override', $mail['subject']);
        $this->assertSame('INV-7', $mail['replace']['number']);
        $this->assertSame('admin@test.local', $mail['replace']['reply_email']);
        $this->assertSame([], $mail['bcc']);
    }

    public function test_nothing_is_sent_when_email_is_off_globally_or_for_this_email(): void
    {
        $draft = $this->makeDraft('n_off');
        $this->makeTemplate($draft, $this->defaultSet());

        Setting::where('id', 1)->update(['sending_status' => 0]);
        $this->assertFalse(Notifier::send('n_off', $this->user()));

        Setting::where('id', 1)->update(['sending_status' => 1]);
        $draft->update(['active' => false]);
        $this->assertFalse(Notifier::send('n_off', $this->user()));

        $this->assertFalse(Notifier::send('no_such_email', $this->user()));
        Bus::assertNotDispatched(SendEmail::class);
    }

    public function test_admin_emails_go_to_the_company_address(): void
    {
        $draft = $this->makeDraft('n_admin');
        $draft->update(['audience' => 'admin']);
        $this->makeTemplate($draft, $this->defaultSet());

        Notifier::send('n_admin', null, ['heading' => 'x']);

        $mail = $this->sent();
        $this->assertSame('admin@test.local', $mail['to']);
        $this->assertSame('Admin', $mail['toName']);
    }

    public function test_a_required_email_goes_out_even_when_sending_and_the_email_are_off(): void
    {
        Setting::where('id', 1)->update(['sending_status' => 0]);
        \App\Model\Notify\NotifyTemplateDraft::where('template', 'password_changed')->update(['active' => false]);
        \App\Model\Notify\NotifyTemplate::for('password_changed') || $this->markTestSkipped('password_changed is not seeded');

        $this->assertTrue(Notifier::send('password_changed', $this->user(), ['date' => 'today']));
        $this->assertSame('Your password was changed', $this->sent()['subject']);
    }

    public function test_an_admin_email_goes_to_the_admin_the_code_names(): void
    {
        $draft = $this->makeDraft('n_admin_named');
        $draft->update(['audience' => 'admin']);
        $this->makeTemplate($draft, $this->defaultSet());
        $admin = $this->user();

        Notifier::send('n_admin_named', $admin);

        $this->assertSame($admin->email, $this->sent()['to']);
    }

    public function test_the_name_is_escaped_in_the_body_but_not_in_the_subject(): void
    {
        $draft = $this->makeDraft('n_escape');
        $this->makeTemplate($draft, $this->defaultSet(), 'Hello {{name}}');
        $user = User::factory()->create(['first_name' => '<b>Tom', 'last_name' => "O'Neil"]);

        Notifier::send('n_escape', $user);

        $mail = $this->sent();
        $this->assertSame('&lt;b&gt;Tom O&#039;Neil', $mail['replace']['name']);
        $this->assertSame("Hello <b>Tom O'Neil", $mail['subject']);
        $this->assertSame("<b>Tom O'Neil", $mail['toName']);
    }

    public function test_an_address_without_an_account_gets_the_given_names(): void
    {
        $draft = $this->makeDraft('n_guest');
        $this->makeTemplate($draft, $this->defaultSet());

        Notifier::send('n_guest', 'guest@test.local', [], ['to_name' => 'Guest', 'from_name' => 'Shop']);

        $mail = $this->sent();
        $this->assertSame('guest@test.local', $mail['to']);
        $this->assertSame('Guest', $mail['toName']);
        $this->assertSame('Shop', $mail['fromName']);
    }

    public function test_uses_the_recipients_language(): void
    {
        $draft = $this->makeDraft('n_lang');
        $this->makeTemplate($draft, $this->defaultSet(), 'English');
        $this->makeTemplate($draft, $this->makeSet('de'), 'Deutsch');

        Notifier::send('n_lang', $this->user('de'));

        $this->assertSame('Deutsch', $this->sent()['subject']);
    }

    public function test_replies_go_to_the_company_email_unless_the_caller_gives_one(): void
    {
        $this->makeTemplate($this->makeDraft('n_reply'), $this->defaultSet());

        Notifier::send('n_reply', $this->user());
        $this->assertSame('admin@test.local', $this->sent()['replace']['reply_email']);

        Bus::fake();
        Notifier::send('n_reply', $this->user(), ['reply_email' => 'visitor@test.local']); // contact forms
        $this->assertSame('visitor@test.local', $this->sent()['replace']['reply_email']);
    }

    public function test_fill_replaces_given_scalar_values_and_keeps_unknown_placeholders(): void
    {
        $this->assertSame(
            'Hi Ann, pay 10 by 2026-12-31. {{unknown}}',
            Notifier::fill('Hi {{name}}, pay {{total}} by {{deadline}}. {{unknown}}', ['name' => 'Ann', 'total' => 10, 'deadline' => '2026-12-31', 'list' => ['x']])
        );
    }
}
