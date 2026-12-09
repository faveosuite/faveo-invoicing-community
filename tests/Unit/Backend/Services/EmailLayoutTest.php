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
            'email_brand_color' => '#112233', 'email_style' => 'light', 'email_custom_layout' => null, 'email_footer_text' => null, ...$attributes,
        ]);
    }

    public function test_built_in_layout_wraps_the_message_and_styles_the_blocks_in_the_brand_colour(): void
    {
        $out = EmailLayout::render('<p>Hi Ann</p><a class="button" href="https://pay.test">Pay now</a>', [], false, $this->setting(), 'Invoice A & B is ready');

        $this->assertStringContainsString('<title>Invoice A &amp; B is ready</title>', $out['html']);
        $this->assertStringNotContainsString('<h1', $out['html']); // the subject isn't repeated in the body
        $this->assertStringContainsString('<p>Hi Ann</p>', $out['html']);
        $this->assertStringContainsString('background:#112233', $out['html']);
        $this->assertStringContainsString('Acme Ltd', $out['html']); // footer
        $this->assertStringContainsString('Pay now (https://pay.test)', $out['text']);
        $this->assertStringNotContainsString('<', $out['text']);
    }

    public function test_signature_ends_every_customer_email_escaped_custom_too_never_admin(): void
    {
        $setting = $this->setting(['email_footer_text' => "12 High St\n<b>London</b>"]);
        $signature = '<p class="signature" style="margin:24px 0 0;">12 High St<br />'."\n".'&lt;b&gt;London&lt;/b&gt;</p>';

        $customer = EmailLayout::render('<p>Hi</p>', [], false, $setting)['html'];
        $custom = EmailLayout::render('<p>Hi</p>', [], false, $this->setting(['email_footer_text' => "12 High St\n<b>London</b>", 'email_style' => 'custom', 'email_custom_layout' => '<main>{{body}}</main>']))['html'];
        $admin = EmailLayout::render('<p>Hi</p>', [], true, $setting)['html'];

        $this->assertStringContainsString('<p>Hi</p>'.$signature, $customer);
        $this->assertStringContainsString('<main><p>Hi</p>'.$signature.'</main>', $custom);
        $this->assertStringNotContainsString('High St', $admin);
        $this->assertStringContainsString(__('message.email_admin_notification'), $admin);
    }

    public function test_signature_fills_placeholders(): void
    {
        $html = EmailLayout::render('<p>Hi</p>', ['app_name' => 'Acme', 'company_email' => 'help@acme.test'], false,
            $this->setting(['email_footer_text' => 'The {{app_name}} team · {{company_email}}']))['html'];

        $this->assertStringContainsString('The Acme team · help@acme.test</p>', $html);
    }

    public function test_dark_and_plain_styles_change_the_colours_admin_emails_stay_light(): void
    {
        $dark = EmailLayout::render('<table class="details"></table>', [], false, $this->setting(['email_style' => 'dark']))['html'];
        $plain = EmailLayout::render('<p>Hi</p>', [], false, $this->setting(['email_style' => 'plain']))['html'];
        $admin = EmailLayout::render('<p>Hi</p>', [], true, $this->setting(['email_style' => 'dark']))['html'];

        $this->assertStringContainsString('bgcolor="#0f1720"', $dark);
        $this->assertStringContainsString('content="dark"', $dark);
        $this->assertStringContainsString('background:#233142', $dark); // blocks follow the style
        $this->assertStringContainsString('bgcolor="#ffffff" style="width:100%', $plain);
        $this->assertStringContainsString('bgcolor="#f2f5f9"', $admin);
    }

    public function test_custom_style_uses_the_admins_html_for_customers_only(): void
    {
        $setting = $this->setting(['email_style' => 'custom', 'email_custom_layout' => '<div class="mine">{{app_name}}|{{body}}</div>']);

        $customer = EmailLayout::render('<p>Hi</p>', ['app_name' => 'Acme'], false, $setting)['html'];
        $admin = EmailLayout::render('<p>Hi</p>', ['app_name' => 'Acme'], true, $setting)['html'];
        $broken = EmailLayout::render('<p>Hi</p>', [], false, $this->setting(['email_style' => 'custom', 'email_custom_layout' => '<div>no marker</div>']))['html'];

        $this->assertStringContainsString('<div class="mine">Acme|<p>Hi</p></div>', $customer);
        $this->assertStringStartsWith('<!DOCTYPE html>', $customer); // a fragment becomes a full email document
        $this->assertStringContainsString('.details th, .details td', $customer); // with the block styles
        $this->assertStringNotContainsString('class="mine"', $admin);
        $this->assertStringContainsString('<p>Hi</p>', $broken); // falls back to light, the message never goes missing
        $this->assertStringNotContainsString('no marker', $broken);
    }

    public function test_a_full_custom_document_keeps_its_head_and_gets_the_block_styles(): void
    {
        $doc = '<html><head><title>Mine</title></head><body>{{body}}</body></html>';
        $html = EmailLayout::render('<p>Hi</p>', [], false, $this->setting(['email_style' => 'custom', 'email_custom_layout' => $doc]))['html'];

        $this->assertStringStartsWith('<html><head><title>Mine</title>', $html);
        $this->assertSame(1, substr_count($html, '<title>'));
        $this->assertStringContainsString('.details th, .details td', $html);
        $this->assertStringContainsString('</style></head><body><p>Hi</p></body></html>', preg_replace('/\s+</', '<', $html));
    }

    public function test_unknown_style_falls_back_to_light(): void
    {
        $html = EmailLayout::render('<p>Hi</p>', [], false, $this->setting(['email_style' => 'neon']))['html'];

        $this->assertStringContainsString('bgcolor="#f2f5f9"', $html);
    }

    public function test_a_message_heading_is_used_instead_of_the_inbox_subject(): void
    {
        $body = '<h1 class="headline">Invoice balance</h1><p>Review what is still due.</p>';
        $out = EmailLayout::render($body, [], false, $this->setting(), 'Invoice 1001');

        $this->assertStringContainsString('<title>Invoice 1001</title>', $out['html']);
        $this->assertSame(1, substr_count($out['html'], '<h1 '));
        $this->assertStringContainsString('Invoice balance</h1>', $out['html']);
        $this->assertStringStartsWith('Invoice balance', $out['text']);
    }

    public function test_a_personal_note_opens_with_its_greeting_without_a_body_heading(): void
    {
        $body = '<p class="email-greeting">Hi Ann,</p><p>Welcome to Faveo.</p>';
        $out = EmailLayout::render($body, [], false, $this->setting(), 'Your new Faveo account');

        $this->assertStringContainsString('<title>Your new Faveo account</title>', $out['html']);
        $this->assertStringNotContainsString('<h1', $out['html']);
        $this->assertStringStartsWith('Hi Ann,', $out['text']);
    }

    public function test_light_brand_colours_use_dark_button_text(): void
    {
        $html = EmailLayout::render('<a class="button" href="#">Go</a>', [], false, $this->setting(['email_brand_color' => '#ffffcc']))['html'];

        $this->assertStringContainsString('background:#ffffcc;color:#172a41', $html);
    }

    public function test_a_bad_brand_colour_falls_back_to_the_default(): void
    {
        $html = EmailLayout::render('<a class="button" href="#">Go</a>', [], false, $this->setting(['email_brand_color' => 'red;x']))['html'];

        $this->assertStringContainsString('background:#0088cc', $html);
        $this->assertStringNotContainsString('red;x', $html);
    }
}
