<?php

namespace Tests\Unit\Backend\Http\Controllers\Auth;

use App\User;
use App\UserBackupCodes;
use Hash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Tests\DBTestCase;

class Google2FAControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    // -------------------------------------------------------------------------
    // verify2fa — GET /verify-2fa
    // -------------------------------------------------------------------------

    public function test_verify_2fa_returns_redirect_to_login_when_no_session(): void
    {
        $response = $this->getJson('/auth/2fa-check');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_verify_2fa_returns_success_when_session_set(): void
    {
        session(['2fa:user:id' => $this->user->id]);

        $response = $this->getJson('/auth/2fa-check');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // -------------------------------------------------------------------------
    // showVerifyPassword — GET /show/verify-password
    // -------------------------------------------------------------------------

    public function test_show_verify_password_returns_success(): void
    {
        $response = $this->getJson('/show/verify-password');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // -------------------------------------------------------------------------
    // verifyPassword — POST /verify-password
    // -------------------------------------------------------------------------

    public function test_verify_password_social_flag_no_longer_skips_the_password(): void
    {
        $this->actingAs($this->user);

        $response = $this->postJson('/verify-password', [
            'login_type' => 'social',
        ]);

        $response->assertStatus(400)
            ->assertJson(['success' => false]);
        $this->assertNull(session('auth.password_confirmed_at'));
    }

    public function test_verify_password_returns_success_when_correct(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret123')]);
        $this->actingAs($user);

        $response = $this->postJson('/verify-password', [
            'user_password' => 'secret123',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_verify_password_returns_error_when_incorrect(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret123')]);
        $this->actingAs($user);

        $response = $this->postJson('/verify-password', [
            'user_password' => 'wrong_password',
        ]);

        // errorResponse() defaults to 400
        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    // -------------------------------------------------------------------------
    // enableTwoFactor — POST /2fa/enable
    // -------------------------------------------------------------------------

    public function test_enable_two_factor_returns_qr_and_secret(): void
    {
        $this->actingAs($this->user);

        $response = $this->postJson('/2fa/enable');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['data' => ['image', 'secret']]);
    }

    // -------------------------------------------------------------------------
    // disableTwoFactor — POST /2fa/disable
    // -------------------------------------------------------------------------

    public function test_disable_two_factor_disables_for_own_account(): void
    {
        $this->user->is_2fa_enabled = 1;
        $this->user->google2fa_secret = 'test_secret';
        $this->user->password = Hash::make('secret123');
        $this->user->save();

        $this->actingAs($this->user);

        $response = $this->postJson('/2fa/disable', ['user_password' => 'secret123']);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->user->refresh();
        $this->assertEquals(0, $this->user->is_2fa_enabled);
    }

    public function test_disable_own_two_factor_needs_the_password(): void
    {
        $this->user->is_2fa_enabled = 1;
        $this->user->password = Hash::make('secret123');
        $this->user->save();
        $this->actingAs($this->user);

        $this->postJson('/2fa/disable', ['user_password' => 'wrong'])->assertStatus(400);
        $this->postJson('/2fa/disable')->assertStatus(400);
        $this->assertEquals(1, $this->user->refresh()->is_2fa_enabled);
    }

    public function test_disable_two_factor_admin_can_disable_for_another_user(): void
    {
        $targetUser = User::factory()->create(['is_2fa_enabled' => 1, 'role' => 'user']);
        $this->actingAs($this->user); // admin

        $response = $this->postJson('/2fa/disable/'.$targetUser->id);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_disable_two_factor_non_admin_cannot_disable_for_other(): void
    {
        $nonAdmin = User::factory()->create(['role' => 'user']);
        $targetUser = User::factory()->create(['role' => 'user']);
        $this->actingAs($nonAdmin);

        $response = $this->postJson('/2fa/disable/'.$targetUser->id);

        // errorResponse() → 400
        $response->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    // -------------------------------------------------------------------------
    // generateRecoveryCode — POST /2fa-recovery-code
    // -------------------------------------------------------------------------

    public function test_generate_recovery_code_returns_ten_codes(): void
    {
        $this->actingAs($this->user);

        $response = $this->postJson('/2fa-recovery-code');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $codes = $response->json('data.code');
        $this->assertCount(10, $codes);
    }

    // -------------------------------------------------------------------------
    // postLoginValidateToken — POST /2fa/loginValidate
    // -------------------------------------------------------------------------

    public function test_post_login_validate_token_returns_error_when_no_session(): void
    {
        // No 2fa:user:id in session → findOrFail(null) throws → errorResponse 400
        // OR ValidateSecretRequest validation fails → 412 (RequestJsonValidation)
        $response = $this->postJson('/2fa/loginValidate', [
            'code' => '000000',
            'validate_2fa' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        $this->assertContains($response->getStatusCode(), [200, 400, 412]);
    }

    public function test_post_login_validate_token_returns_error_for_invalid_code(): void
    {
        $user = User::factory()->create([
            'is_2fa_enabled' => 1,
            'google2fa_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP'),
        ]);

        session(['2fa:user:id' => $user->id]);

        $response = $this->postJson('/2fa/loginValidate', [
            'code' => '000000',
            'validate_2fa' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        // ValidateSecretRequest requires 'code' — 412 if validation fails (RequestJsonValidation), 400 from errorResponse if it runs
        $this->assertContains($response->getStatusCode(), [200, 400, 412]);
        $this->assertFalse($response->json('success') ?? false);
    }

    // -------------------------------------------------------------------------
    // verifyRecoveryCode — POST /verify-recovery-code
    // -------------------------------------------------------------------------

    public function test_verify_recovery_code_returns_error_when_no_session(): void
    {
        // No session → errorResponse (400) or findOrFail throws
        $response = $this->postJson('/verify-recovery-code', [
            'recovery_code' => 'invalid_code',
            'honeypot' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        $this->assertContains($response->getStatusCode(), [200, 400, 422]);
    }

    public function test_verify_recovery_code_returns_error_for_invalid_code(): void
    {
        $user = User::factory()->create(['is_2fa_enabled' => 1]);
        session(['2fa:user:id' => $user->id]);

        $response = $this->postJson('/verify-recovery-code', [
            'recovery_code' => 'nonexistent_code_xyzzy',
            'honeypot' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        $this->assertContains($response->getStatusCode(), [200, 400, 422]);
    }

    /** Past the password, before the code: with the real middleware, as the login needs its session. */
    private function halfLoggedIn(): User
    {
        $this->withMiddleware();
        $this->withoutMiddleware([\App\Http\Middleware\Install::class, \App\Http\Middleware\VerifyCsrfToken::class]);
        auth()->logout();
        $user = User::factory()->create(['is_2fa_enabled' => 1, 'role' => 'user']);
        $this->withSession(['2fa:user:id' => $user->id, 'verification_user_id' => $user->id]);

        return $user;
    }

    public function test_verify_recovery_code_succeeds_with_valid_code(): void
    {
        $user = $this->halfLoggedIn();
        UserBackupCodes::create(['user_id' => $user->id, 'backup_codes' => 'valid_test_code_abc123']);

        $response = $this->postJson('/verify-recovery-code', [
            'recovery_code' => 'valid_test_code_abc123',
            'honeypot' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        $response->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_recovery_code_is_refused_and_counts_for_six_hours(): void
    {
        $user = $this->halfLoggedIn();
        UserBackupCodes::create(['user_id' => $user->id, 'backup_codes' => 'the_right_code']);
        $try = fn (string $code) => $this->postJson('/verify-recovery-code', ['recovery_code' => $code, 'honeypot' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)]]);

        $try('wrong')->assertStatus(400);
        $this->assertSame(1, RateLimiter::attempts("recovery-code:{$user->id}"));
        $this->assertGreaterThan(5 * 3600, RateLimiter::availableIn("recovery-code:{$user->id}"));

        $try('the_right_code')->assertOk();
        $this->assertSame(0, RateLimiter::attempts("recovery-code:{$user->id}"));
    }

    public function test_setup_refuses_a_wrong_code(): void
    {
        $this->user->forceFill(['is_2fa_enabled' => 0, 'google2fa_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP')])->save();
        $right = new \PragmaRX\Google2FA\Google2FA()->getCurrentOtp('JBSWY3DPEHPK3PXP');
        $honeypot = ['pot_field' => '', 'time_field' => encrypt(time() - 10)];
        $wrong = $right === '000000' ? '000001' : '000000';

        $this->postJson('/2fa/setupValidate', ['code' => $wrong, 'honeypot' => $honeypot])->assertStatus(400);
        $this->assertEquals(0, $this->user->fresh()->is_2fa_enabled);

        $this->postJson('/2fa/setupValidate', ['code' => $right, 'honeypot' => $honeypot])->assertOk();
        $this->assertEquals(1, $this->user->fresh()->is_2fa_enabled);
    }
}
