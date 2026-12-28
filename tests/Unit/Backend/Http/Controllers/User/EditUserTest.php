<?php

namespace Tests\Unit\Backend\Http\Controllers\User;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EditUserTest extends TestCase
{
    use DatabaseTransactions;

    #[Group('clientController')]
    public function test_client_controller_when_user_updates_details(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware();
        $this->call('PATCH', 'clients/'.$user->id, ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'user_name' => $user->user_name, 'company' => $user->company, 'bussiness' => $user->bussiness, 'active' => $user->active, 'mobile_verified' => $user->mobile_verified, 'role' => $user->role, 'position' => '', 'company_type' => $user->company_type, 'company_size' => $user->company_size, 'address' => $user->address, 'town' => $user->town, 'country' => 'IN', 'state' => $user->state, 'zip' => $user->zip, 'currency' => 'USD', 'mobile_code' => '91', 'mobile' => $user->mobile, 'skype' => '',
            'manager' => 'Ashutosh', 'timezone_id' => $user->timezone_id, ]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_the_teams_id_is_saved_beside_the_skype_id(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $user = User::factory()->create(['skype' => 'old.skype']);
        $details = [
            'first_name' => 'A', 'last_name' => 'B', 'email' => $user->email, 'user_name' => $user->user_name, 'company' => 'C',
            'address' => 'D', 'mobile' => '9876543210', 'mobile_code' => '91', 'mobile_country_iso' => 'IN', 'country' => 'IN',
            'timezone_id' => $user->timezone_id, 'zip' => '560038', 'role' => 'user', 'skype' => 'old.skype',
        ];

        $this->patchJson('/user/'.$user->id, [...$details, 'microsoft_teams_id' => 'a@teams.test'])->assertOk();

        $this->getJson('/user/'.$user->id)->assertOk()
            ->assertJsonPath('data.skype', 'old.skype')
            ->assertJsonPath('data.microsoft_teams_id', 'a@teams.test');

        $this->patchJson('/user/'.$user->id, [...$details, 'microsoft_teams_id' => str_repeat('x', 256)])->assertStatus(412)->assertJsonStructure(['message' => ['microsoft_teams_id']]);
    }

    public function test_the_admin_sees_where_the_user_came_from(): void
    {
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $user = User::factory()->create(['referrer' => 'google.com', 'signup_source' => ['utm_campaign' => 'diwali']]);
        $older = User::factory()->create(['referrer' => 'www.example.com']);

        $this->getJson('/user/'.$user->id)->assertOk()
            ->assertJsonPath('data.signup_source', ['name' => 'google.com', 'utm_campaign' => 'diwali']);
        $this->getJson('/user/'.$older->id)->assertOk()->assertJsonPath('data.signup_source', null);
    }
}
