<?php

namespace Tests\Unit\Backend\Http\Controllers\Notify;

use App\Model\Notify\NotifyTemplate;
use App\Model\Notify\NotifyTemplateSet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class NotifyTemplateSetControllerTest extends DBTestCase
{
    use DatabaseTransactions;
    use NotifyTestData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    public function test_list_returns_sets_with_language_name(): void
    {
        $set = $this->makeSet('de', name: 'German set');

        $rows = collect($this->getJson('/notify/template-sets?search-query=German')->assertOk()->json('data.data'));

        $this->assertSame('de', $rows->firstWhere('id', $set->id)['template_language']);
        $this->assertArrayHasKey('language_name', $rows->first());
    }

    public function test_options_list_languages_and_sets(): void
    {
        $data = $this->getJson('/notify/template-sets/options')->assertOk()->json('data');

        $this->assertNotEmpty($data['languages']);
        $this->assertContains($this->defaultSet()->id, array_column($data['sets'], 'id'));
    }

    public function test_create_copies_the_parent_set_and_starts_active_for_a_new_language(): void
    {
        $parent = $this->defaultSet();

        $id = $this->postJson('/notify/template-sets', ['name' => 'German', 'template_language' => 'de', 'parent_template_set' => $parent->id])
            ->assertOk()->json('data.id');

        $this->assertTrue(NotifyTemplateSet::find($id)->active);
        $this->assertSame($parent->templatesOfSet()->count(), NotifyTemplate::where('set_id', $id)->count());
    }

    public function test_create_starts_inactive_when_the_language_already_has_an_active_set(): void
    {
        $this->makeSet('de');

        $id = $this->postJson('/notify/template-sets', ['name' => 'German 2', 'template_language' => 'de', 'parent_template_set' => $this->defaultSet()->id])
            ->assertOk()->json('data.id');

        $this->assertFalse(NotifyTemplateSet::find($id)->active);
    }

    public function test_create_validates_input(): void
    {
        $this->postJson('/notify/template-sets', ['name' => '', 'template_language' => 'xx-unknown', 'parent_template_set' => 999999])
            ->assertStatus(412);
    }

    public function test_activating_turns_off_other_sets_of_the_language(): void
    {
        $old = $this->makeSet('de');
        $new = $this->makeSet('de', active: false);
        $other = $this->makeSet('fr');

        $this->patchJson("/notify/template-sets/{$new->id}/change-status")->assertOk();

        $this->assertTrue($new->fresh()->active);
        $this->assertFalse($old->fresh()->active);
        $this->assertTrue($other->fresh()->active);
    }

    public function test_deactivating_the_last_active_set_turns_the_default_back_on(): void
    {
        $default = $this->defaultSet();
        NotifyTemplateSet::where('id', '<>', $default->id)->update(['active' => false]);

        $this->patchJson("/notify/template-sets/{$default->id}/change-status")->assertOk();

        $this->assertTrue($default->fresh()->active);
    }

    public function test_default_and_active_sets_cannot_be_deleted(): void
    {
        $this->deleteJson("/notify/template-sets/{$this->defaultSet()->id}")->assertStatus(400);
        $this->deleteJson("/notify/template-sets/{$this->makeSet('de')->id}")->assertStatus(400);
    }

    public function test_deleting_an_inactive_set_deletes_its_templates(): void
    {
        $set = $this->makeSet('de', active: false);
        $template = $this->makeTemplate($this->makeDraft(), $set);

        $this->deleteJson("/notify/template-sets/{$set->id}")->assertOk();

        $this->assertNull(NotifyTemplateSet::find($set->id));
        $this->assertNull(NotifyTemplate::find($template->id));
    }
}
