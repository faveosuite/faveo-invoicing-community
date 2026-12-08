<?php

namespace Tests\Unit\Backend\Services;

use App\Model\Common\Setting;
use App\Services\EmailLayout;
use Tests\TestCase;

class EmailLayoutTest extends TestCase
{
    private function setting(array $attributes = []): Setting
    {
        return (new Setting)->forceFill([
            'company' => 'Acme Ltd', 'title' => 'Acme Billing', 'logo' => '', 'phone' => '',
            'company_email' => 'help@acme.test', 'website' => 'https://acme.test',
            'email_brand_color' => '#112233', 'email_custom_layout' => null, ...$attributes,
        ]);
    }

    public function test_built_in_layout_wraps_the_message_and_styles_the_blocks_in_the_brand_colour(): void
    {
        $out = EmailLayout::render('<p>Hi Ann</p><a class="button" href="https://pay.test">Pay now</a>', [], false, $this->setting());

        $this->assertStringContainsString('<p>Hi Ann</p>', $out['html']);
        $this->assertStringContainsString('background:#112233', $out['html']);
        $this->assertStringContainsString('Acme Ltd', $out['html']); // footer
        $this->assertStringContainsString('Pay now (https://pay.test)', $out['text']);
        $this->assertStringNotContainsString('<', $out['text']);
    }

    public function test_customer_emails_use_the_custom_layout_admin_emails_do_not(): void
    {
        $setting = $this->setting(['email_custom_layout' => '<div class="mine">{{app_name}}|{{body}}</div>']);

        $customer = EmailLayout::render('<p>Hi</p>', ['app_name' => 'Acme'], false, $setting)['html'];
        $admin = EmailLayout::render('<p>Hi</p>', ['app_name' => 'Acme'], true, $setting)['html'];

        $this->assertSame('<div class="mine">Acme|<p>Hi</p></div>', $customer);
        $this->assertStringNotContainsString('class="mine"', $admin);
        $this->assertStringContainsString(__('message.email_admin_notification'), $admin);
    }

    public function test_a_bad_brand_colour_falls_back_to_the_default(): void
    {
        $html = EmailLayout::render('<a class="button" href="#">Go</a>', [], false, $this->setting(['email_brand_color' => 'red;x']))['html'];

        $this->assertStringContainsString('background:#0088cc', $html);
        $this->assertStringNotContainsString('red;x', $html);
    }
}
