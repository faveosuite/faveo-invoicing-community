<?php

namespace Tests\Unit\Backend\Http\Controllers\Common;

use App\Model\Common\ChatScript;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;

class ChatScriptControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getLoggedInUser('admin');

        $this->withoutMiddleware();
    }

    public function test_it_returns_chat_script_list(): void
    {
        ChatScript::create([
            'name' => 'Live Chat',
            'script' => '<script></script>',
            'on_every_page' => 1,
        ]);

        $response = $this->getJson('/chat/list');

        $response->assertStatus(200)
            ->assertJsonFragment([
                'success' => true,
                'message' => __('message.scripts_fetched'),
            ])
            ->assertJsonStructure([
                'data' => [
                    'data' => [
                        '*' => ['id', 'name', 'checkbox', 'action'],
                    ],
                ],
            ]);
    }

    public function test_it_filters_chat_scripts_by_search_query(): void
    {
        ChatScript::create([
            'name' => 'Facebook Chat',
            'script' => 'fb',
        ]);

        ChatScript::create([
            'name' => 'Whatsapp Chat',
            'script' => 'wa',
        ]);

        $response = $this->getJson('/chat/list?search-query=Facebook');

        $response->assertStatus(200)
            ->assertJsonFragment([
                'name' => 'Facebook Chat',
            ])
            ->assertJsonMissing([
                'name' => 'Whatsapp Chat',
            ]);
    }

    public function test_it_creates_chat_script(): void
    {
        $payload = [
            'name' => 'Test Script',
            'script' => '<script>test</script>',
            'google_analytics' => 0,
            'on_registration' => 0,
        ];

        $response = $this->postJson('/chat/create', $payload);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'message' => __('message.saved-successfully'),
            ]);

        $this->assertDatabaseHas('chat_scripts', [
            'name' => 'Test Script',
        ]);
    }

    public function test_it_fails_validation_when_required_fields_missing(): void
    {
        $response = $this->postJson('/chat/create', []);
        $response->assertStatus(412);
    }

    public function test_it_returns_single_chat_script(): void
    {
        $script = ChatScript::create([
            'name' => 'My Script',
            'script' => 'code',
        ]);

        $response = $this->getJson('/chat/show/'.$script->id);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'name' => 'My Script',
            ]);
    }

    public function test_it_returns_error_when_chat_script_not_found(): void
    {
        $response = $this->getJson('/chat/show/999');

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => __('message.no-record'),
            ]);
    }

    public function test_it_updates_chat_script(): void
    {
        $script = ChatScript::create([
            'name' => 'Old Script',
            'script' => 'old',
        ]);

        $payload = [
            'name' => 'Updated Script',
            'script' => 'new',
            'on_registration' => 1,
        ];

        $response = $this->putJson('/chat/update/'.$script->id, $payload);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'message' => __('message.updated-successfully'),
            ]);

        $this->assertDatabaseHas('chat_scripts', [
            'id' => $script->id,
            'name' => 'Updated Script',
        ]);
    }

    public function test_it_returns_error_when_updating_non_existing_script(): void
    {
        $response = $this->putJson('/chat/update/999', [
            'name' => 'test',
            'script' => 'code',
        ]);

        $response->assertStatus(404)
            ->assertJsonFragment([
                'message' => __('message.record_not_found'),
            ]);
    }

    public function test_it_deletes_selected_chat_scripts(): void
    {
        $script1 = ChatScript::create(['name' => 'A', 'script' => 'a']);
        $script2 = ChatScript::create(['name' => 'B', 'script' => 'b']);

        $response = $this->deleteJson('/chat/delete', [
            'select' => [$script1->id, $script2->id],
        ]);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'message' => __('message.deleted-successfully'),
            ]);

        $this->assertDatabaseMissing('chat_scripts', ['id' => $script1->id]);
        $this->assertDatabaseMissing('chat_scripts', ['id' => $script2->id]);
    }

    public function test_it_returns_error_when_no_script_selected_for_delete(): void
    {
        $response = $this->deleteJson('/chat/delete', [
            'select' => [],
        ]);

        $response->assertStatus(400)
            ->assertJsonFragment([
                'message' => __('message.select-a-row'),
            ]);
    }

    public function test_extra_domains_are_saved_as_a_clean_list(): void
    {
        $data = ['name' => 'Hotjar', 'script' => 'x', 'on_registration' => 0];
        $this->postJson('/chat/create', $data + ['allowed_domains' => "*.Hotjar.com, https://ws.hotjar.io/path?x\n*.hotjar.com"])->assertOk();

        $script = ChatScript::where('name', 'Hotjar')->firstOrFail();
        $this->assertSame(['*.hotjar.com', 'ws.hotjar.io'], $script->allowed_domains);

        $this->putJson('/chat/update/'.$script->id, $data + ['allowed_domains' => ''])->assertOk();
        $this->assertSame([], $script->refresh()->allowed_domains);
    }

    #[DataProvider('refusedDomains')]
    public function test_anything_but_a_domain_is_refused(string $domains): void
    {
        $this->postJson('/chat/create', ['name' => 'Bad', 'script' => 'x', 'allowed_domains' => $domains])
            ->assertStatus(412)->assertJsonStructure(['message' => ['allowed_domains']]);
        $this->assertDatabaseMissing('chat_scripts', ['name' => 'Bad']);
    }

    /** @return array<string, array{string}> */
    public static function refusedDomains(): array
    {
        return [
            'everything' => ['*'], 'a whole ending' => ['*.com'], 'a scheme' => ['https:'], 'a keyword' => ["'unsafe-eval'"],
            'another rule' => ['example.com;script-src'], 'one bad among good' => ["example.com\nnope"],
            'too many' => [implode(',', array_map(fn (int $i): string => "a{$i}.example.com", range(1, 16)))],
        ];
    }

    public function test_domains_written_in_the_script_are_found(): void
    {
        $script = new ChatScript(['script' => '<script src="https://cdn.one.com/a.js"></script><script>// note
            s.src="//two.io/x";u="https:\\/\\/three.net\\/y";w="wss://live.four.com:8443/z";</script>', 'allowed_domains' => ['*.five.com', '*']]);

        $this->assertSame(['cdn.one.com', 'two.io', 'three.net', 'live.four.com:8443', '*.five.com'], $script->cspDomains());
    }
}
