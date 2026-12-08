<?php

declare(strict_types=1);

namespace App\Services;

use App\Model\Common\Country;
use App\Model\Common\Setting;

/**
 * Puts an email's message into the shared layout, so templates hold only their message and the
 * look (logo, colour, footer) lives in one place. Customer emails use the admin's custom layout
 * when one is saved; admin emails always use the built-in one.
 *
 * Templates can use three ready-made blocks; their style is added here, so it can't be broken
 * in the editor and follows the brand colour:
 *   <a class="button" href="{{url}}">Pay now</a>
 *   <div class="code">{{otp}}</div>
 *   <table class="details"><tr><th>Order</th><td>{{number}}</td></tr></table>
 */
final class EmailLayout
{
    /**
     * @param  array<string, mixed>  $values  the placeholder values; a custom layout can use them too
     * @return array{html: string, text: string}
     */
    public static function render(string $body, array $values, bool $toAdmin, Setting $setting): array
    {
        $color = self::color($setting->email_brand_color);
        $body = self::blocks($body, $color);
        $custom = trim((string) $setting->email_custom_layout);

        $html = ! $toAdmin && str_contains($custom, '{{body}}')
            ? Notifier::fill($custom, [...$values, 'body' => $body])
            : view('emails.mail', [
                'body' => $body,
                'color' => $color,
                'toAdmin' => $toAdmin,
                'setting' => $setting,
                'phone' => self::phone($setting),
            ])->render();

        return ['html' => $html, 'text' => self::text($body)];
    }

    /** A sample message, so admins can see the layout before saving it. */
    public static function sample(): string
    {
        return '<p>Dear {{name}},</p>'
            .'<p>This is how your emails look. The message of each email goes here.</p>'
            .'<table class="details"><tr><th>Order</th><td>ORD-1001</td></tr><tr><th>Total</th><td>100.00</td></tr></table>'
            .'<p><a class="button" href="{{website_url}}">View order</a></p>';
    }

    /**
     * A details table from label => value pairs; values are escaped, empty ones left out.
     *
     * @param  array<string, string|int|float|null>  $rows
     */
    public static function details(array $rows): string
    {
        $cells = collect($rows)->filter(fn ($value): bool => $value !== null && $value !== '')
            ->map(fn ($value, string $label): string => '<tr><th>'.e($label).'</th><td>'.e((string) $value).'</td></tr>');

        return '<table class="details">'.$cells->implode('').'</table>';
    }

    private static function blocks(string $body, string $color): string
    {
        return strtr($body, [
            'class="button"' => 'class="button" style="display:inline-block;background:'.$color.';color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 24px;border-radius:4px;"',
            'class="code"' => 'class="code" style="font-size:28px;letter-spacing:6px;font-weight:bold;text-align:center;background:#f4f5f7;border-radius:4px;padding:16px;margin:16px 0;"',
            'class="details"' => 'class="details" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:16px 0;"',
        ]);
    }

    /** The plain-text version sent with the HTML: some mail apps show it, and spam filters like it. */
    private static function text(string $html): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $html); // the HTML's own line breaks mean nothing
        $text = (string) preg_replace('/<a\s[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/is', '$2 ($1)', $text);
        $text = (string) preg_replace('/<\/t[hd]>/i', '  ', $text);
        $text = (string) preg_replace('/<(\/p|\/h[1-6]|\/table)\b[^>]*>/i', "\n\n", $text);
        $text = (string) preg_replace('/<(br|\/div|\/tr|\/li)\b[^>]*>/i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn (string $line): string => trim((string) preg_replace('/[ \t]+/', ' ', $line)), explode("\n", $text));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    private static function color(?string $color): string
    {
        return preg_match('/^#[0-9a-f]{6}$/i', (string) $color) ? (string) $color : '#0088cc';
    }

    private static function phone(Setting $setting): string
    {
        if (! $setting->phone) {
            return '';
        }
        $code = Country::where('country_code_char2', $setting->country)->value('phonecode');

        return trim(($code ? '+'.$code.' ' : '').$setting->phone);
    }
}
