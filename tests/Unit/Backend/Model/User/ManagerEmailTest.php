<?php

namespace Tests\Unit\Backend\Model\User;

use App\Jobs\NotifyManagerChange;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\DBTestCase;

class ManagerEmailTest extends DBTestCase
{
    use DatabaseTransactions;

    public function test_a_new_account_gets_no_manager_email(): void
    {
        Queue::fake();
        $manager = User::factory()->create(['role' => 'admin']);

        $client = new User(User::factory()->raw(['role' => 'user']));
        $client->manager = $manager->id;
        $client->account_manager = $manager->id;
        $client->save();

        Queue::assertNotPushed(NotifyManagerChange::class);
    }

    public function test_changing_the_manager_sends_the_email(): void
    {
        Queue::fake();
        $manager = User::factory()->create(['role' => 'admin']);
        $client = User::factory()->create(['role' => 'user']);

        $fresh = User::find($client->id);
        $fresh->manager = $manager->id;
        $fresh->save();

        Queue::assertPushed(NotifyManagerChange::class, 1);
    }
}
