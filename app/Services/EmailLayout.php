<?php

declare(strict_types=1);

namespace App\Services;

use App\Model\Common\Country;
use App\Model\Common\Setting;

/**
 * Puts an email's message into the shared layout, so templates hold only their message and the
 * look lives in one place. Admins pick a style (light, dark, plain, or their own HTML with {{body}}
 * where the message goes), a brand colour and an optional signature. Admin emails always use light.
 *
 * Templates can use three ready-made blocks; their style is added here, so it can't be broken
 * in the editor and follows the brand colour:
 *   <a class="button" href="{{url}}">Pay now</a>
 *   <div class="code">{{otp}}</div>
 *   <table class="details"><tr><th>Order</th><td>{{number}}</td></tr></table>
 */
final class EmailLayout
{
    public const STYLES = ['light', 'dark', 'plain', 'custom'];

    private const WHITE = '#ffffff';

    /** Colours for each built-in style. */
    private const THEMES = [
        'light' => ['scheme' => 'light', 'page' => '#f2f5f9', 'card' => self::WHITE, 'border' => '#e2e9f2', 'text' => '#283c54', 'heading' => '#172a41',
            'muted' => '#43546c', 'link' => '#1756a4', 'soft' => '#f3f7fb', 'line' => '#dde6f0', 'head' => '#eaf0f7'],
        'dark' => ['scheme' => 'dark', 'page' => '#0f1720', 'card' => '#1b2633', 'border' => '#2b3a4b', 'text' => '#d5dde7', 'heading' => self::WHITE,
            'muted' => '#a3b3c5', 'link' => '#8ab8ff', 'soft' => '#233142', 'line' => '#34465a', 'head' => '#2a3a4d'],
        'plain' => ['scheme' => 'light', 'page' => self::WHITE, 'card' => self::WHITE, 'border' => self::WHITE, 'text' => '#222222', 'heading' => '#111111',
            'muted' => '#555555', 'link' => '#1756a4', 'soft' => '#f6f6f6', 'line' => '#e5e5e5', 'head' => '#eeeeee'],
    ];

    /**
     * @param  array<string, mixed>  $values  the placeholder values
     * @return array{html: string, text: string}
     */
    public static function render(string $body, array $values, bool $toAdmin, Setting $setting, string $title = ''): array
    {
        $style = $toAdmin ? 'light' : (string) $setting->email_style;
        $custom = trim((string) $setting->email_custom_layout);
        $theme = self::THEMES[$style] ?? self::THEMES['light']; // custom HTML still gets light-styled blocks
        $signature = trim((string) $setting->email_footer_text);
        if (! $toAdmin && $signature !== '') { // the signature ends every customer email, whatever the style
            $body .= '<p class="signature" style="margin:24px 0 0;">'.nl2br(Notifier::fill(e($signature), $values)).'</p>';
        }
        $body = self::blocks($body, self::color($setting->email_brand_color), $theme);

        if ($style === 'custom' && str_contains($custom, '{{body}}')) {
            return ['html' => self::custom(Notifier::fill($custom, [...$values, 'body' => $body]), $theme, $title, $setting), 'text' => self::text($body)];
        }

        $html = view('emails.mail', [
            'body' => $body,
            'title' => $title,
            'theme' => $theme,
            'toAdmin' => $toAdmin,
            'setting' => $setting,
            'phone' => self::phone($setting),
        ])->render();

        return ['html' => $html, 'text' => self::text($body)];
    }

    /**
     * The block styles (details tables, lists) live in a <style>: a custom layout needs them too.
     * A full document gets them added to its <head>; a fragment is wrapped in one.
     *
     * @param  array<string, string>  $theme
     */
    private static function custom(string $html, array $theme, string $title, Setting $setting): string
    {
        $data = ['html' => $html, 'theme' => $theme, 'title' => $title, 'setting' => $setting];
        $headEnd = stripos($html, '</head>');
        if ($headEnd === false) {
            return view('emails.custom', $data)->render();
        }
        // keep the admin's own meta and title, add only the styles
        $styles = (string) preg_replace('#<title>.*?</title>|<meta [^>]*>#s', '', view('emails.partials.head', $data)->render());

        return substr_replace($html, $styles, $headEnd, 0);
    }

    /** A sample message, so admins can see the layout before saving it. */
    public static function sample(): string
    {
        return '<p class="email-greeting">{{greeting}}</p>'
            .'<p class="lead">Thank you. We’ve received your payment of <strong>USD 120.00</strong>.</p>'
            .'<table class="details"><tr><th scope="row">Invoice</th><td>INV-1001</td></tr>'
            .'<tr><th scope="row">Balance due</th><td>USD 0.00</td></tr></table>'
            .'<p>Keep this message for your records. You can review the payment from your account.</p>'
            .'<p><a class="button" href="{{website_url}}">View invoice</a></p>';
    }

    /**
     * A details table from label => value pairs; values are escaped, empty ones left out.
     *
     * @param  array<string, string|int|float|null>  $rows
     */
    public static function details(array $rows): string
    {
        $cells = collect($rows)->filter(fn ($value): bool => $value !== null && $value !== '')
            ->map(fn ($value, string $label): string => '<tr><th scope="row">'.e($label).'</th><td>'.e((string) $value).'</td></tr>');

        return $cells->isEmpty() ? '' : '<table class="details">'.$cells->implode('').'</table>';
    }

    /** @param  array<string, string>  $theme */
    private static function blocks(string $body, string $color, array $theme): string
    {
        return strtr($body, [
            'class="headline"' => 'class="headline" style="margin:0 0 22px;font-size:30px;line-height:1.24;font-weight:700;letter-spacing:-0.35px;color:'.$theme['heading'].';"',
            'class="lead"' => 'class="lead" style="margin:0 0 16px;font-size:17px;line-height:1.6;color:'.$theme['heading'].';"',
            'class="button"' => 'class="button" style="display:inline-block;background:'.$color.';color:'.self::buttonTextColor($color).';text-decoration:none;font-weight:700;font-size:15px;line-height:20px;padding:14px 22px;border-radius:12px;mso-padding-alt:0;mso-border-alt:10px solid '.$color.';"',
            'class="code"' => 'class="code" style="font-family:Consolas,monospace;font-size:30px;line-height:1.4;letter-spacing:5px;font-weight:700;text-align:center;background:'.$theme['soft'].';color:'.$theme['heading'].';border-radius:9px;padding:16px;margin:18px 0;white-space:nowrap;"',
            'class="details"' => 'class="details" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:separate;border-spacing:0;background:'.$theme['soft'].';border:1px solid '.$theme['line'].';border-radius:9px;margin:18px 0;"',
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

    private static function buttonTextColor(string $color): string
    {
        [$red, $green, $blue] = array_map(static function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        $luminance = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;

        // White text like the client panel's buttons; dark text only on a very light brand colour.
        return $luminance > 0.5 ? '#172a41' : self::WHITE;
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
