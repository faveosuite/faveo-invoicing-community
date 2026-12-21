<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Http\Middleware\Install;
use App\Model\Common\CommonSettings;
use App\Services\GeoLocation;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\DBTestCase;

class GeoLocationSettingsControllerTest extends DBTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Install::class);
        $this->getLoggedInUser('admin');
        CommonSettings::where('option_name', GeoLocation::SETTING)->delete();

        // A database path that doesn't exist: the real storage/ is never touched
        $this->file = sys_get_temp_dir().'/geo-settings-'.uniqid().'.mmdb';
        $this->app->instance(GeoLocation::class, new GeoLocation($this->file));
    }

    public function test_show_without_a_key_reports_no_database(): void
    {
        $this->getJson('/settings/geolocation')->assertOk()
            ->assertJsonPath('data.has_key', false)
            ->assertJsonPath('data.database.exists', false)
            ->assertJsonPath('data.database.fresh', false);
    }

    public function test_a_key_maxmind_rejects_is_not_saved(): void
    {
        Http::fake(['download.maxmind.com/*' => Http::response('Invalid license key', 401)]);

        $this->postJson('/settings/geolocation', ['license_key' => 'bad-key'])
            ->assertStatus(412)->assertJsonPath('message.license_key', __('message.maxmind_key_invalid'));

        $this->assertSame('', GeoLocation::licenseKey());
    }

    public function test_an_accepted_key_is_saved_and_never_sent_back(): void
    {
        Http::fake(['download.maxmind.com/*' => Http::response('', 200)]);

        $this->postJson('/settings/geolocation', ['license_key' => ' good-key-1234 '])->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.key_hint', '••••1234')
            ->assertJsonMissing(['good-key-1234']);

        Http::assertSent(fn ($request): bool => $request->method() === 'HEAD' && str_contains($request->url(), 'license_key=good-key-1234'));
        $this->assertSame('good-key-1234', GeoLocation::licenseKey());
    }

    public function test_remove_forgets_the_key(): void
    {
        GeoLocation::saveSetting('license_key', 'good-key-1234');

        $this->deleteJson('/settings/geolocation')->assertOk()->assertJsonPath('data.has_key', false);
        $this->assertSame('', GeoLocation::licenseKey());
    }

    public function test_update_needs_a_key_and_records_the_result(): void
    {
        $this->postJson('/settings/geolocation/update')->assertStatus(400);

        GeoLocation::saveSetting('license_key', 'good-key-1234');
        $geo = Mockery::mock(GeoLocation::class, [$this->file])->makePartial();
        $geo->shouldReceive('update')->with('good-key-1234')->andReturn('Could not download the database: HTTP 500', '');
        $this->app->instance(GeoLocation::class, $geo);

        $this->postJson('/settings/geolocation/update')->assertStatus(400)
            ->assertJsonPath('data.last_update_error', 'Could not download the database: HTTP 500');

        $this->postJson('/settings/geolocation/update')->assertOk()
            ->assertJsonPath('data.last_update_error', null);
        $this->assertNotNull(commonSettings(GeoLocation::SETTING, 'last_update_at'));
    }

    public function test_only_admins_reach_the_settings(): void
    {
        $this->getLoggedInUser('user');

        $this->assertContains($this->getJson('/settings/geolocation')->status(), [302, 401, 403]);
    }
}
