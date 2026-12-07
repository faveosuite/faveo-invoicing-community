<?php

namespace Tests\Unit\Backend\Http\Controllers\Notify;

use App\Model\Notify\NotifyChannel;
use App\Model\Notify\NotifyTemplate;
use App\Model\Notify\NotifyTemplateCategory;
use App\Model\Notify\NotifyTemplateDraft;
use App\Model\Notify\NotifyTemplateSet;

/** Builds notify rows for tests; relies on the email channel and default set the v4.0.2.8 seeder creates. */
trait NotifyTestData
{
    protected function defaultSet(): NotifyTemplateSet
    {
        return NotifyTemplateSet::where('is_default', true)->firstOrFail();
    }

    protected function makeSet(string $language, bool $active = true, string $name = 'Test set'): NotifyTemplateSet
    {
        return NotifyTemplateSet::create([
            'name' => $name, 'template_language' => $language, 'active' => $active,
            'channel_id' => NotifyChannel::where('channel', NotifyChannel::EMAIL)->value('id'),
        ]);
    }

    protected function makeDraft(string $key = '', string $category = 'account'): NotifyTemplateDraft
    {
        return NotifyTemplateDraft::create([
            'template' => $key ?: 'test_'.uniqid(),
            'desc_lang_key' => 'message.template_desc_test',
            'subject' => 'Default subject',
            'long_message' => '<p>Default {{name}}</p>',
            'short_message' => '',
            'category_id' => NotifyTemplateCategory::firstOrCreate(['category' => $category], ['lang_key' => 'x', 'desc_lang_key' => 'x'])->id,
        ]);
    }

    protected function makeTemplate(NotifyTemplateDraft $draft, NotifyTemplateSet $set, string $subject = 'Subject'): NotifyTemplate
    {
        return NotifyTemplate::create(['subject' => $subject, 'content' => '<p>Hi {{name}}</p>', 'template_id' => $draft->id, 'set_id' => $set->id]);
    }
}
