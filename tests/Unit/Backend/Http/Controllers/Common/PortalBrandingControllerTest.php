<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Facades\Attach;
use App\Http\Controllers\Common\PortalBrandingController;
use App\Model\Common\CommonSettings;
use App\Model\Common\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\DBTestCase;

class PortalBrandingControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
        CommonSettings::whereIn('option_name', ['auth_brand', 'home_page'])->delete();
    }

    public function test_defaults_when_nothing_is_saved(): void
    {
        // Empty text + null image = the client uses the translated defaults and built-in illustration.
        $this->assertSame(
            ['show' => true, 'form_position' => 'left', 'title' => '', 'description' => '', 'tagline' => '', 'image' => null],
            PortalBrandingController::settings('login')
        );
        $this->getJson('/portal-branding/login')->assertOk()->assertJsonPath('data.show', true);
    }

    public function test_update_saves_text_and_visibility(): void
    {
        $this->post('/portal-branding/login', [
            'show' => 0, 'title' => '  Hello  ', 'description' => 'Desc', 'tagline' => '', 'use_default_image' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $settings = PortalBrandingController::settings('login');
        $this->assertFalse($settings['show']);
        $this->assertSame('Hello', $settings['title']); // trimmed
        $this->assertSame('Desc', $settings['description']);
        $this->assertSame('', $settings['tagline']);
        $this->assertNull($settings['image']);
    }

    public function test_form_position_is_saved_and_kept_when_not_sent(): void
    {
        $this->post('/portal-branding/login', ['show' => 1, 'form_position' => 'right'])->assertOk();
        $this->assertSame('right', PortalBrandingController::settings('login')['form_position']);

        // An update without the field (older admin form) leaves it alone.
        $this->post('/portal-branding/login', ['show' => 1])->assertOk();
        $this->assertSame('right', PortalBrandingController::settings('login')['form_position']);

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/portal-branding/login', ['show' => 1, 'form_position' => 'top'])
            ->assertStatus(412);
    }

    public function test_uploaded_image_is_stored_and_resolved_to_a_url(): void
    {
        Attach::shouldReceive('put')->once()->andReturn('images/brand-abc.png');
        Attach::shouldReceive('getUrlPath')->with('images/brand-abc.png')->andReturn('https://cdn.test/brand-abc.png');

        $this->post('/portal-branding/login', ['show' => 1, 'image' => UploadedFile::fake()->image('brand.png')])->assertOk();

        $this->assertSame('https://cdn.test/brand-abc.png', PortalBrandingController::settings('login')['image']);
    }

    public function test_use_default_image_clears_a_saved_image(): void
    {
        CommonSettings::upsert([['option_name' => 'auth_brand', 'optional_field' => 'image', 'option_value' => 'old.png', 'status' => '']], ['option_name', 'optional_field'], ['option_value']);

        $this->post('/portal-branding/login', ['show' => 1, 'use_default_image' => 1])->assertOk();

        $this->assertNull(PortalBrandingController::settings('login')['image']);
    }

    public function test_svg_upload_is_rejected(): void
    {
        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/portal-branding/login', ['show' => 1, 'image' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')])
            ->assertStatus(412); // this app reports validation failures as 412
    }

    public function test_non_admin_cannot_read_or_update(): void
    {
        $this->withMiddleware();
        $this->getLoggedInUser('user');

        $this->assertNotSame(200, $this->getJson('/portal-branding/login')->status());
        $this->assertNotSame(200, $this->postJson('/portal-branding/login', ['show' => 0])->status());
    }

    public function test_home_page_saves_its_own_text_and_visibility(): void
    {
        $home = PortalBrandingController::settings('home');
        $this->assertTrue($home['show'] && $home['plans_show'] && $home['quote_show'] && $home['account_show']); // all on by default
        $this->assertSame('', $home['plans_title']);

        $this->post('/portal-branding/home', ['show' => 0, 'title' => ' Welcome ', 'subtitle' => 'Plans for teams', 'description' => 'ignored',
            'quote_show' => 0, 'plans_title' => 'Our plans', 'account_text' => 'Sign in here'])->assertOk();

        $home = PortalBrandingController::settings('home');
        $this->assertFalse($home['show']);
        $this->assertSame(['Welcome', 'Plans for teams', 'Our plans', 'Sign in here'], [$home['title'], $home['subtitle'], $home['plans_title'], $home['account_text']]);
        $this->assertFalse($home['quote_show']);
        $this->assertTrue($home['plans_show']);
        $this->assertArrayNotHasKey('description', $home);
        $this->assertSame('', PortalBrandingController::settings('login')['title']); // sections don't mix
    }

    public function test_unknown_section_is_refused(): void
    {
        // Only login and home exist: anything else never reaches the controller (the GET falls through to the SPA page)
        $this->assertContains($this->postJson('/portal-branding/checkout', ['show' => 1])->status(), [404, 405]);
    }

    public function test_hidden_home_page_sends_guests_to_the_store(): void
    {
        auth()->logout();
        $this->post('/portal-branding/home', ['show' => 0]);
        $this->get('/')->assertRedirect('store');
    }

    public function test_brand_saves_title_colour_and_logos(): void
    {
        Attach::shouldReceive('put')->andReturnUsing(fn ($path, $file): string => $path.'/'.$file->hashName());
        Attach::shouldReceive('getUrlPath')->andReturnUsing(fn ($path): string => 'https://cdn.test/'.$path);

        $this->post('/portal-branding/brand', [
            'title' => 'ABC Billing', 'client_brand_color' => '#123abc', 'company' => 'not saved here',
            'logo' => UploadedFile::fake()->image('brand-logo.png'),
            'admin-logo' => UploadedFile::fake()->image('panel-logo.png'),
            'fav-icon' => UploadedFile::fake()->image('favicon.png'),
        ])->assertOk();

        $setting = Setting::find(1);
        $this->assertSame('ABC Billing', $setting->title);
        $this->assertSame('#123abc', $setting->client_brand_color);
        $this->assertNotSame('not saved here', $setting->company);
        $this->assertNotEmpty($setting->getRawOriginal('logo'));
        $this->assertNotEmpty($setting->getRawOriginal('admin_logo'));
        $this->assertNotEmpty($setting->getRawOriginal('fav_icon'));
        $this->getJson('/portal-branding/brand')->assertOk()->assertJsonPath('data.title', 'ABC Billing');
    }

    public function test_brand_use_default_clears_a_logo_and_bad_colour_is_refused(): void
    {
        Setting::where('id', 1)->update(['logo' => 'old.png']);
        $this->post('/portal-branding/brand', ['defaultclientlogo' => 1])->assertOk();
        $this->assertEmpty(Setting::find(1)->getRawOriginal('logo'));

        $this->postJson('/portal-branding/brand', ['client_brand_color' => 'red;}body{'])
            ->assertStatus(412)->assertJsonValidationErrors(['client_brand_color'], 'message');
    }

    public function test_home_card_links_and_icons_are_checked(): void
    {
        $this->post('/portal-branding/home', ['show' => 1, 'plans_url' => '/store/2', 'quote_url' => 'https://demo.example.com/book', 'account_icon' => 'fas fa-key'])->assertOk();
        $home = PortalBrandingController::settings('home');
        $this->assertSame(['/store/2', 'https://demo.example.com/book', 'fas fa-key'], [$home['plans_url'], $home['quote_url'], $home['account_icon']]);

        foreach (['javascript:alert(1)', '//evil.test', 'data:text/html,x', 'store'] as $bad) {
            $this->postJson('/portal-branding/home', ['show' => 1, 'plans_url' => $bad])->assertStatus(412);
        }
        $this->postJson('/portal-branding/home', ['show' => 1, 'plans_icon' => 'fas fa-x" onclick="x'])->assertStatus(412);
    }
}
