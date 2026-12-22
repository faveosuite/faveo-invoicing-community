<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Security;

use App\User;
use App\UserBackupCodes;
use Illuminate\Support\Facades\Crypt;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\InteractsWithV3Api;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

/**
 * Second-factor secrets and credentials must never leave the server in a serialised user.
 */
class UserSecretsSerialisationTest extends DBTestCase
{
    use InteractsWithV3Api;
    use WithInstalledApplication;

    private const SECRET_KEYS = ['password', 'remember_token', 'google2fa_secret', 'backup_code'];

    private function userWithSecrets(string $role = 'user'): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->forceFill([
            'google2fa_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP'),
            'backup_code' => 'BACKUP-123456',
            'is_2fa_enabled' => 1,
        ])->save();

        return $user->fresh();
    }

    public function test_to_array_and_json_never_carry_secrets(): void
    {
        $user = $this->userWithSecrets();

        foreach (self::SECRET_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $user->toArray());
        }
        $this->assertStringNotContainsString('BACKUP-123456', $user->toJson());
        // the attribute is still readable server side (2FA verification needs it)
        $this->assertSame('BACKUP-123456', $user->backup_code);
    }

    public function test_v3_api_user_does_not_return_second_factor_secrets(): void
    {
        $this->registerV3Routes();
        $user = $this->userWithSecrets();

        $response = $this->withHeaders($this->bearer($this->issueToken($user)))->getJson('/v3/api/user');

        $response->assertOk();
        foreach (self::SECRET_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }
        $this->assertSame($user->email, $response->json('data.email'));
    }

    public function test_admin_user_detail_does_not_return_second_factor_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $client = $this->userWithSecrets();
        $this->actingAs($admin);

        $body = (string) $this->getJson('/user/'.$client->id)->getContent();

        $this->assertStringNotContainsString('google2fa_secret', $body);
        $this->assertStringNotContainsString('BACKUP-123456', $body);
    }

    public function test_activity_log_does_not_record_the_backup_code(): void
    {
        $user = $this->userWithSecrets();
        $user->update(['backup_code' => 'BACKUP-ROTATED']);

        $logged = Activity::where('subject_type', User::class)
            ->where('subject_id', $user->id)->get()->toJson();

        $this->assertStringNotContainsString('BACKUP-ROTATED', $logged);
    }

    public function test_backup_codes_model_hides_codes(): void
    {
        $user = User::factory()->create();
        $code = UserBackupCodes::create(['user_id' => $user->id, 'backup_codes' => 'ABCDEF']);

        $this->assertArrayNotHasKey('backup_codes', $code->toArray());
    }
}
