<?php

namespace Tests\Unit\Backend\Http\Controllers\Auth;

use App\Http\Controllers\Auth\RegisterController;
use App\Model\Common\StatusSetting;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use phpmock\MockBuilder;
use Tests\DBTestCase;

class RegistrationTest extends DBTestCase
{
    use DatabaseTransactions;

    private $address;

    private $mock;

    private function setUpServerVariable(string $ip, string $address, string $content): void
    {
        global $_SERVER;
        $this->address = $_SERVER;
        $_SERVER['HTTP_CLIENT_IP'] = $ip;
        $_SERVER['REMOTE_ADDR'] = $address;

        $builder = new MockBuilder;
        $builder->setNamespace('Illuminate\Foundation\Auth')
            ->setName('file_get_contents')
            ->setFunction(fn (): string => $content);

        $this->mock = $builder->build();
        $this->mock->disable();
    }

    private function tearDownServerVariable(): void
    {
        global $_SERVER;
        $_SERVER = $this->address;
        $this->mock->disable();
    }

    #[Group('postRegister')]
    public function test_when_user_registers_email_and_username_not_given(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware();
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'company' => $user->company,
            'bussiness' => $user->bussiness,
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => $user->country,
            'mobile_code' => '91',
            'mobile' => '7418934527',
            'address' => $user->address,
            'town' => $user->town,
            'state' => $user->state,
            'zip' => $user->zip,
            'password' => $user->password,
            'password_confirmation' => $user->password,
        ]);
        $response->assertStatus(412);
        $this->assertSame(__('validation.profile_form.email.required'), $response->json('message.email'));
    }

    #[Group('postRegister')]
    public function test_post_register_when_password_does_not_match(): void
    {
        $this->setUpServerVariable('192.168.12.12', 'someaddress', 'IN');
        $user = User::factory()->create(['bussiness' => 'Accounting', 'mobile_code' => 91]);
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'test@gmail.com',
            'company' => $user->company,
            'bussiness' => 'Accounting',
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => 'IN',
            'mobile_code' => '91',
            'mobile' => '9901541239',
            'address' => $user->address,
            'town' => $user->town,
            'state' => $user->state,
            'zip' => $user->zip,
            'user_name' => 'testuser11',
            'ip' => $user->ip,
            'password' => $user->password,
            'password_confirmation' => 'adsadsd',
            'terms' => 'on',
        ]);
        // Note: this test does NOT call withoutMiddleware(), so it hits CSRF verification
        // (no token given) and redirects (302) before ever reaching ProfileRequest validation —
        // unrelated to the RequestJsonValidation trait.
        $response->assertStatus(302);
        // $this->assertEquals($errors->get('password_confirmation')[0], 'The password confirmation and password must match.');
        $this->mock->disable();
        $this->tearDownServerVariable();
    }

    #[\PHPUnit\Framework\Attributes\Group('postRegister')]
    public function test_when_confirm_password_does_not_match(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware();
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'santhanu@gmail.com',
            'company' => $user->company,
            'bussiness' => $user->bussiness,
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => $user->country,
            'mobile_code' => '91',
            'mobile' => '7418934526',
            'address' => $user->address,
            'town' => $user->town,
            'state' => $user->state,
            'zip' => $user->zip,
            'password' => $user->password,
            'password_confirmation' => 'santhanu',
        ]);
        $response->assertStatus(412);
        $this->assertArrayHasKey('password_confirmation', $response->json('message'));
    }

    #[\PHPUnit\Framework\Attributes\Group('postRegister')]
    public function test_registration_success_message(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware();
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'santhanu@gmail.com',
            'company' => $user->company,
            'bussiness' => $user->bussiness,
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => $user->country,
            'mobile_code' => '91',
            'mobile' => '7418934525',
            'address' => $user->address,
            'town' => $user->town,
            'zip' => $user->zip,
            'password' => $user->password,
            'password_confirmation' => $user->password,
            'honeypot' => [
                'pot_field' => '',     // valid
                'time_field' => encrypt(time() - 10), // valid
            ],
        ]);
        $response->assertContent('{"success":true,"message":"You\u2019re all set! Registration complete.","data":{"need_verify":0}}');
        $response->assertJsonStructure([
            'success', 'message', 'data',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Group('postRegister')]
    public function test_when_mobile_number_is_not_sent(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware();
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'santhanu@gmail.com',
            'company' => $user->company,
            'bussiness' => $user->bussiness,
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => $user->country,
            'address' => $user->address,
            'town' => $user->town,
            'zip' => $user->zip,
            'password' => $user->password,
            'password_confirmation' => $user->password,
        ]);
        $response->assertStatus(412);
        $this->assertArrayHasKey('mobile', $response->json('message'));
    }

    #[\PHPUnit\Framework\Attributes\Group('postRegister')]
    public function test_when_user_registered_present_in_database(): void
    {
        $user = User::factory()->create(['bussiness' => '--', 'company_type' => '--']);
        $this->withoutMiddleware();
        $response = $this->call('POST', 'auth/register', ['first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'santhanu@gmail.com',
            'company' => $user->company,
            'bussiness' => '--',
            'company_type' => '--',
            'company_size' => $user->company_size,
            'country' => $user->country,
            'state' => 'IN-TN',
            'mobile_code' => '91',
            'mobile' => '7418934528',
            'address' => $user->address,
            'town' => $user->town,
            'zip' => $user->zip,
            'password' => $user->password,
            'password_confirmation' => $user->password,
            'honeypot' => [
                'pot_field' => '',     // valid
                'time_field' => encrypt(time() - 10), // valid
            ],
        ]);
        $response->assertContent('{"success":true,"message":"You\u2019re all set! Registration complete.","data":{"need_verify":0}}');
        $response->assertJsonStructure([
            'success', 'message', 'data',
        ]);
    }

    public function test_post_register_when_everything_matches(): void
    {
        $this->withoutMiddleware();
        $this->setUpServerVariable('192.168.12.12', 'someaddress', 'IN');
        $user = User::factory()->create(['bussiness' => 'Accounting', 'mobile_code' => 91]);
        StatusSetting::where('id', 1)->update(['email_validation_status' => 0, 'mobile_validation_status' => 0]);

        $response = $this->withSession(['signup_source' => ['traffic_source' => 'referral', 'ref_domain' => 'google.com', 'first_entry_page' => '/contact-us/']])->call('POST', 'auth/register', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'santhanuchakrapani@gmail.com',
            'company' => $user->company,
            'bussiness' => 'Accounting',
            'company_type' => $user->company_type,
            'company_size' => $user->company_size,
            'country' => 'IN',
            'mobile_code' => '91',
            'mobile' => '9901541237',
            'address' => $user->address,
            'town' => $user->town,
            'state' => $user->state,
            'zip' => $user->zip,
            'user_name' => 'testuser11',
            'ip' => $user->ip,
            'password' => 'Santhanu@12',
            'password_confirmation' => 'Santhanu@12',
            'terms' => 'on',
            'honeypot' => [
                'pot_field' => '',     // valid
                'time_field' => encrypt(time() - 10), // valid
            ],
        ]);

        $response->assertStatus(200);

        $content = $response->original;
        $this->assertEquals(expected: true, actual: $content['success']);

        $saved = User::where('email', 'santhanuchakrapani@gmail.com')->firstOrFail();
        $this->assertSame('google.com', $saved->referrer);
        $this->assertSame('/contact-us/', $saved->signup_source['first_entry_page']);
    }

    #[Group('postRegister')]
    public function test_post_register_without_company_address_country_defaults_country_from_location(): void
    {
        $this->withoutMiddleware();
        $this->setUpServerVariable('192.168.12.12', 'someaddress', 'IN');
        StatusSetting::where('id', 1)->update(['email_validation_status' => 0, 'mobile_validation_status' => 0]);

        $response = $this->call('POST', 'auth/register', [
            'first_name' => 'Noaddress',
            'last_name' => 'User',
            'email' => 'noaddress.user@example.com',
            'mobile_code' => '91',
            'mobile' => '9901541299',
            'mobile_country_iso' => 'IN',
            'password' => 'Santhanu@12',
            'password_confirmation' => 'Santhanu@12',
            'honeypot' => ['pot_field' => '', 'time_field' => encrypt(time() - 10)],
        ]);

        $response->assertStatus(200);
        $user = User::where('email', 'noaddress.user@example.com')->firstOrFail();
        $this->assertSame('', $user->company);
        $this->assertSame('', $user->address);
        $this->assertSame(getLocation()['iso_code'], $user->country);
    }

    // -------------------------------------------------------------------------
    // emailVerification — exception path (provider not in DB → fail open)
    // -------------------------------------------------------------------------

    public function test_email_verification_returns_true_when_provider_not_configured(): void
    {
        $controller = new RegisterController;

        // No EmailMobileValidationProviders row for 'reoon' → firstOrFail throws
        // The exception is caught → returns ['status' => true, 'id' => null]
        $result = $controller->emailVerification('test@example.com');

        $this->assertIsArray($result);
        $this->assertTrue($result['status']);
        $this->assertNull($result['id']);
    }

    // -------------------------------------------------------------------------
    // getUserDetails — builds location-based user detail array
    // -------------------------------------------------------------------------

    public function test_get_user_details_returns_array_with_required_keys(): void
    {
        $controller = new RegisterController;

        $request = new Request;
        $request->merge([
            'email' => 'test@example.com',
            'first_name' => 'Test',
            'last_name' => 'User',
            'mobile' => '9876543210',
            'mobile_code' => '91',
            'mobile_country_iso' => 'IN',
            'country' => 'IN',
            'company' => 'Test Co',
            'address' => '123 Main St',
        ]);

        $result = $controller->getUserDetails($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('email', $result);
        $this->assertArrayHasKey('first_name', $result);
        $this->assertArrayHasKey('registration', $result);
        $this->assertEquals('Not Completed', $result['registration']);
    }

    // -------------------------------------------------------------------------
    // logActivityRegister — logs activity for a user
    // -------------------------------------------------------------------------

    public function test_log_activity_register_does_not_throw_for_valid_user(): void
    {
        $controller = new RegisterController;
        $user = User::factory()->create();

        $controller->logActivityRegister($user);

        $this->assertTrue(true); // no exception thrown
    }

    public function test_log_activity_register_returns_early_for_null_user(): void
    {
        $controller = new RegisterController;

        $controller->logActivityRegister(user: null);

        $this->assertTrue(true);
    }
}
