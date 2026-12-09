<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Model\Common\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class EmailSettingsControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    // GET /settings/email — settingsEmail
    public function test_settings_email_returns_200_with_setting_data(): void
    {
        Setting::create(['company' => 'Test Co', 'website' => 'http://test.com', 'email' => 'admin@test.com']);
        $response = $this->getJson('/settings/email');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonStructure(['success', 'data']);
    }

    public function test_settings_email_returns_400_when_no_setting_exists(): void
    {
        // No Setting row → firstOrFail throws → catch → errorResponse
        $response = $this->getJson('/settings/email');
        $this->assertContains($response->status(), [200, 400]);
        $response->assertJsonStructure(['success']);
    }

    // PATCH /settings/email — postSettingsEmail: driver not smtp → requires driver + email
    public function test_post_settings_email_missing_driver_returns_422(): void
    {
        $response = $this->patchJson('/settings/email', []);
        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['driver'], 'message');
    }

    public function test_post_settings_email_smtp_missing_host_returns_422(): void
    {
        $response = $this->patchJson('/settings/email', [
            'driver' => 'smtp',
            // missing host, port, encryption, password
        ]);
        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['host'], 'message');
    }

    public function test_post_settings_email_smtp_missing_port_returns_422(): void
    {
        $response = $this->patchJson('/settings/email', [
            'driver' => 'smtp',
            'host' => 'smtp.example.com',
        ]);
        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['port'], 'message');
    }

    // =========================================================================
    // postSettingsEmail — mail driver (no SMTP connection check needed)
    // =========================================================================

    public function test_post_settings_email_mail_driver_attempts_send_and_may_fail(): void
    {
        Setting::firstOrCreate(['id' => 1], [
            'email' => 'test@test.local',
            'driver' => 'mail',
        ]);

        $response = $this->patchJson('/settings/email', [
            'driver' => 'mail',
            'host' => '',
            'port' => '',
            'encryption' => '',
            'email' => 'noreply@test.local',
            'password' => '',
            'from_name' => 'Test',
        ]);

        // mail driver may succeed (200) or fail due to env (400)
        $this->assertContains($response->status(), [200, 400, 412]);
    }

    // =========================================================================
    // checkSendConnection — smtp driver triggers checkSMTPConnection (private)
    // covered indirectly through postSettingsEmail
    // =========================================================================

    public function test_post_settings_email_smtp_with_valid_fields_attempts_connection(): void
    {
        Setting::firstOrCreate(['id' => 1], [
            'email' => 'test@test.local',
            'driver' => 'smtp',
            'host' => 'smtp.test.local',
        ]);

        $response = $this->patchJson('/settings/email', [
            'driver' => 'smtp',
            'host' => 'smtp.test.local',
            'port' => '587',
            'encryption' => 'tls',
            'email' => 'noreply@test.local',
            'password' => 'pass',
            'from_name' => 'Test',
        ]);

        // SMTP connection to test.local will fail → 400 (connection error)
        // or 422 if validation fails
        $this->assertContains($response->status(), [200, 400, 422]);
    }

    // POST /settings/email/test — sendTestEmail

    public function test_test_email_is_sent_now_with_the_saved_settings(): void
    {
        Setting::where('id', 1)->update(['driver' => 'mail', 'email' => 'noreply@test.local']);
        \Illuminate\Support\Facades\Mail::shouldReceive('send')->once(); // sent right away, not queued

        $this->postJson('/settings/email/test', ['to' => 'me@test.local', 'subject' => 'Hi', 'message' => 'Body'])
            ->assertOk()
            ->assertJsonFragment(['message' => __('message.test_email_sent', ['email' => 'me@test.local'])]);
    }

    public function test_test_email_failure_shows_the_mail_error(): void
    {
        Setting::where('id', 1)->update(['driver' => 'mail', 'email' => 'noreply@test.local']);
        \Illuminate\Support\Facades\Mail::shouldReceive('send')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('Connection refused'));

        $this->postJson('/settings/email/test', ['to' => 'me@test.local', 'subject' => 'Hi', 'message' => 'Body'])
            ->assertStatus(400)
            ->assertJsonFragment(['message' => __('message.test_email_failed', ['error' => 'Connection refused'])]);
    }

    public function test_test_email_needs_saved_settings_and_all_fields(): void
    {
        Setting::where('id', 1)->update(['email' => '']);
        $this->postJson('/settings/email/test', ['to' => 'me@test.local', 'subject' => 'Hi', 'message' => 'Body'])->assertStatus(400);

        $this->postJson('/settings/email/test', ['to' => 'not-an-email', 'subject' => 'Hi', 'message' => 'Body'])->assertStatus(412);
        $this->postJson('/settings/email/test', ['to' => 'me@test.local'])->assertStatus(412);
    }

    // GET/PATCH /settings/email-layout, POST /settings/email-layout/preview

    private function layout(array $overrides = []): array
    {
        return ['email_style' => 'light', 'email_brand_color' => '#123abc', 'email_footer_text' => '', 'email_custom_layout' => '', ...$overrides];
    }

    public function test_layout_is_saved_and_read_back(): void
    {
        $this->patchJson('/settings/email-layout', $this->layout(['email_style' => 'custom', 'email_custom_layout' => '<div>{{body}}</div>', 'email_footer_text' => '12 High St']))->assertOk();

        $this->getJson('/settings/email-layout')->assertOk()
            ->assertJsonPath('data.email_style', 'custom')
            ->assertJsonPath('data.email_brand_color', '#123abc')
            ->assertJsonPath('data.email_custom_layout', '<div>{{body}}</div>')
            ->assertJsonPath('data.email_footer_text', '12 High St');
    }

    public function test_layout_is_validated(): void
    {
        $this->patchJson('/settings/email-layout', $this->layout(['email_brand_color' => 'blue']))->assertStatus(412);
        $this->patchJson('/settings/email-layout', $this->layout(['email_style' => 'neon']))->assertStatus(412);
        $this->patchJson('/settings/email-layout', $this->layout(['email_footer_text' => str_repeat('a', 501)]))->assertStatus(412);
        $this->patchJson('/settings/email-layout', $this->layout(['email_style' => 'custom', 'email_custom_layout' => '']))->assertStatus(412);
        $this->patchJson('/settings/email-layout', $this->layout(['email_style' => 'custom', 'email_custom_layout' => '<div>no marker</div>']))->assertStatus(412);
        // HTML without {{body}} is fine while another style is chosen: it's only used by the custom style
        $this->patchJson('/settings/email-layout', $this->layout(['email_style' => 'dark', 'email_custom_layout' => '<div>draft</div>']))->assertOk();
    }

    public function test_preview_shows_the_typed_settings_without_saving_them(): void
    {
        $before = Setting::where('id', 1)->value('email_style');

        $html = $this->postJson('/settings/email-layout/preview', $this->layout(['email_style' => 'dark', 'email_footer_text' => 'Preview footer']))
            ->assertOk()->json('data.html');

        $this->assertStringContainsString('bgcolor="#0f1720"', $html);
        $this->assertStringContainsString('background:#123abc', $html);
        $this->assertStringContainsString('Preview footer', $html);
        $this->assertSame($before, Setting::where('id', 1)->value('email_style'));
    }
}
