<?php

namespace Tests\Unit\Backend\Models\Notify;

use App\Model\Common\Setting;
use App\Model\Notify\NotifyTemplate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;
use Tests\Unit\Backend\Http\Controllers\Notify\NotifyTestData;

class NotifyTemplateTest extends DBTestCase
{
    use DatabaseTransactions;
    use NotifyTestData;

    public function test_uses_the_active_set_in_the_recipients_language(): void
    {
        $draft = $this->makeDraft('lang_pick');
        $english = $this->makeTemplate($draft, $this->defaultSet());
        $this->makeTemplate($draft, $this->makeSet('de', active: false, name: 'old'));
        $german = $this->makeTemplate($draft, $this->makeSet('de'));

        $this->assertSame($german->id, NotifyTemplate::for('lang_pick', 'de')?->id);
        $this->assertSame($english->id, NotifyTemplate::for('lang_pick')?->id);
    }

    public function test_falls_back_to_the_site_language_then_the_default_set(): void
    {
        Setting::where('id', 1)->update(['content' => 'fr']);
        $draft = $this->makeDraft('lang_fallback');
        $english = $this->makeTemplate($draft, $this->defaultSet());
        $french = $this->makeTemplate($draft, $this->makeSet('fr'));

        $this->assertSame($french->id, NotifyTemplate::for('lang_fallback', 'ja')?->id);

        Setting::where('id', 1)->update(['content' => 'en']);
        $this->assertSame($english->id, NotifyTemplate::for('lang_fallback', 'ja')?->id);
    }

    public function test_uses_the_default_set_when_the_language_set_lacks_the_template(): void
    {
        $draft = $this->makeDraft('lang_missing');
        $english = $this->makeTemplate($draft, $this->defaultSet());
        $this->makeSet('de');

        $this->assertSame($english->id, NotifyTemplate::for('lang_missing', 'de')?->id);
    }

    public function test_unknown_template_is_null(): void
    {
        $this->assertNull(NotifyTemplate::for('no_such_template', 'de'));
    }
}
