<?php

namespace Tests\Unit\Backend\Http\Controllers\Notify;

use App\Model\Notify\NotifyShortcode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class NotifyTemplateControllerTest extends DBTestCase
{
    use DatabaseTransactions;
    use NotifyTestData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    public function test_list_groups_the_sets_templates_by_category(): void
    {
        $set = $this->makeSet('de');
        $template = $this->makeTemplate($this->makeDraft('test_list_key', 'payments'), $set);

        $categories = collect($this->getJson('/notify/templates?set_id='.$set->id)->assertOk()->json('data'));

        $this->assertSame(['payments'], $categories->pluck('category')->all());
        $this->assertSame($template->id, $categories->first()['templates'][0]['id']);
        $this->assertSame('test_list_key', $categories->first()['templates'][0]['template']);
    }

    public function test_list_requires_a_set(): void
    {
        $this->getJson('/notify/templates')->assertStatus(412);
    }

    public function test_details_include_shortcodes_set_and_default_text(): void
    {
        $draft = $this->makeDraft();
        $draft->shortcodes()->attach(NotifyShortcode::firstOrCreate(['key_name' => 'name'], ['shortcode' => '{{name}}', 'desc_lang_key' => 'message.shortcode_name']));
        $template = $this->makeTemplate($draft, $this->defaultSet());

        $this->getJson("/notify/templates/{$template->id}")->assertOk()
            ->assertJsonPath('data.template.template', $draft->template)
            ->assertJsonPath('data.set.id', $this->defaultSet()->id)
            ->assertJsonPath('data.shortcodes.0.shortcode', '{{name}}')
            ->assertJsonPath('data.default.subject', 'Default subject')
            ->assertJsonPath('data.default.content', '<p>Default {{name}}</p>');
    }

    public function test_details_of_unknown_template_returns_400(): void
    {
        $this->getJson('/notify/templates/999999')->assertStatus(400);
    }

    public function test_update_saves_subject_content_and_reply_to_only(): void
    {
        $template = $this->makeTemplate($this->makeDraft(), $this->defaultSet());
        $otherSet = $this->makeSet('de');

        $this->patchJson("/notify/templates/{$template->id}", ['subject' => 'New', 'content' => '<p>New</p>', 'reply_to' => 'a@b.c', 'set_id' => $otherSet->id])
            ->assertOk();

        $fresh = $template->fresh();
        $this->assertSame(['New', '<p>New</p>', 'a@b.c', $this->defaultSet()->id], [$fresh->subject, $fresh->content, $fresh->reply_to, $fresh->set_id]);
    }

    public function test_update_requires_subject_and_content(): void
    {
        $template = $this->makeTemplate($this->makeDraft(), $this->defaultSet());

        $this->patchJson("/notify/templates/{$template->id}", [])->assertStatus(412)
            ->assertJsonValidationErrors(['subject', 'content'], 'message');
    }

    public function test_preview_shows_the_typed_email_in_the_layout_without_saving(): void
    {
        $template = $this->makeTemplate($this->makeDraft('prev_customer'), $this->defaultSet(), 'Saved');

        $data = $this->postJson("/notify/templates/{$template->id}/preview", ['subject' => 'Order {{number}} for {{name}}', 'content' => '<p>Hi {{name}}, order {{number}}</p>'])
            ->assertOk()->json('data');

        $this->assertSame('Order {{number}} for Ann Lee', $data['subject']); // unknown until sent: stays visible
        $this->assertStringContainsString('<p>Hi Ann Lee, order {{number}}</p>', $data['html']);
        $this->assertStringContainsString('<!DOCTYPE html>', $data['html']);
        $this->assertSame('Saved', $template->refresh()->subject);
    }

    public function test_preview_of_an_admin_email_uses_the_admin_layout(): void
    {
        $draft = $this->makeDraft('prev_admin');
        $draft->update(['audience' => 'admin']);
        $template = $this->makeTemplate($draft, $this->defaultSet());

        $html = $this->postJson("/notify/templates/{$template->id}/preview", ['subject' => 'S', 'content' => '<p>x</p>'])->assertOk()->json('data.html');

        $this->assertStringContainsString(__('message.email_admin_notification'), $html);
    }

    public function test_preview_of_unknown_template_returns_400(): void
    {
        $this->postJson('/notify/templates/999999/preview', ['subject' => 'S', 'content' => 'C'])->assertStatus(400);
    }
}
