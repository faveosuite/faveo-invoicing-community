<?php

declare(strict_types=1);

namespace App\Http\Controllers\Common;

use App\Facades\Attach;
use App\Http\Controllers\Controller;
use App\Model\Common\CommonSettings;
use App\Model\Common\Setting;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Portal branding: how the portal looks and what guests see before logging in.
 *  - brand: application title, client brand colour, favicon, admin logo and client logo (settings row);
 *  - login: the banner beside the login/register form (show/hide, which side the form sits on,
 *    title, description, tagline, image);
 *  - home:  the home page (show it or send visitors to the store, banner title, subtitle, image).
 * Stored as common_settings rows (option_name per section). Empty text / no image = the client
 * falls back to the translated defaults and the built-in artwork.
 */
class PortalBrandingController extends Controller
{
    /**
     * fields = texts (empty = the translated default); switches = on/off settings (on unless saved off).
     *
     * @var array<string, array{option: string, fields: list<string>, switches: list<string>}>
     */
    private const SECTIONS = [
        'login' => ['option' => 'auth_brand', 'fields' => ['title', 'description', 'tagline'], 'switches' => ['show']],
        // The three home page cards: plans (store), quote (custom quote via the contact page), account (login)
        'home' => ['option' => 'home_page', 'switches' => ['show', 'plans_show', 'quote_show', 'account_show'],
            'fields' => ['title', 'subtitle',
                'plans_title', 'plans_text', 'plans_url', 'plans_icon',
                'quote_title', 'quote_text', 'quote_url', 'quote_icon',
                'account_title', 'account_text', 'account_url', 'account_icon']],
    ];

    /**
     * Extra rules by field ending: a card link is a page on this site or an http(s) address (never javascript: etc.);
     * a card icon is a Font Awesome class name.
     *
     * @var array<string, list<string>>
     */
    private const FIELD_RULES = [
        '_url' => ['regex:#^(/(?!/)|https?://)[^\s<>"\']*$#i'],
        '_icon' => ['regex:/^fa[srb]? fa-[a-z0-9-]+$/'],
    ];

    /**
     * Brand settings that are plain text, kept on the settings row.
     *
     * @var list<string>
     */
    private const BRAND_FIELDS = ['title', 'favicon_title', 'favicon_title_client', 'client_brand_color'];

    /**
     * Logo uploads: request field => [settings column, storage folder, "use default" flag].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const LOGOS = [
        'fav-icon' => ['fav_icon', 'common/images', 'defaulticon'],
        'admin-logo' => ['admin_logo', 'admin/images', 'defaultlogo'],
        'logo' => ['logo', 'images', 'defaultclientlogo'],
    ];

    public function brand(): JsonResponse
    {
        $setting = Setting::find(1) ?: Setting::create(['company' => '']);

        // custom: which logos the admin uploaded (the others show the built-in default)
        $custom = array_map(fn (array $logo): bool => (string) $setting->getRawOriginal($logo[0]) !== '', self::LOGOS);

        return successResponse('', [...$setting->only([...self::BRAND_FIELDS, 'logo', 'admin_logo', 'fav_icon']), 'custom' => $custom]);
    }

    public function updateBrand(Request $request): JsonResponse
    {
        $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'client_brand_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            ...array_fill_keys(array_keys(self::LOGOS), ['sometimes', 'file', 'mimes:jpeg,png,jpg', 'max:2048']),
        ]);

        try {
            $setting = Setting::find(1) ?: Setting::create(['company' => '']);
            foreach (self::LOGOS as $field => [$column, $folder, $useDefault]) {
                if ($request->boolean($useDefault)) {
                    $setting->{$column} = null;
                } elseif ($request->hasFile($field)) {
                    $setting->{$column} = basename((string) Attach::put($folder, $request->file($field), null, true));
                }
            }
            $setting->fill($request->only(self::BRAND_FIELDS))->save();

            return successResponse(__('message.updated-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * A section's current values, shared by the admin form and the client SPA shell (client.blade.php).
     *
     * @return array<string, bool|string|null>
     */
    public static function settings(string $section): array
    {
        $config = self::SECTIONS[$section];
        $rows = CommonSettings::where('option_name', $config['option'])->pluck('option_value', 'optional_field');
        $image = (string) $rows->get('image', '');

        $settings = [];
        foreach ($config['switches'] as $switch) {
            $settings[$switch] = $rows->get($switch, '1') !== '0';
        }
        if ($section === 'login') {
            $settings['form_position'] = $rows->get('form_position') === 'right' ? 'right' : 'left';
        }
        foreach ($config['fields'] as $field) {
            $settings[$field] = (string) $rows->get($field, '');
        }
        $settings['image'] = $image !== '' ? Attach::getUrlPath('images/'.$image) : null;

        return $settings;
    }

    /**
     * @return list<string>
     */
    private static function rulesFor(string $field): array
    {
        foreach (self::FIELD_RULES as $ending => $rules) {
            if (str_ends_with($field, $ending)) {
                return $rules;
            }
        }

        return [];
    }

    public function show(string $section): JsonResponse
    {
        return successResponse('', self::settings($section));
    }

    public function update(Request $request, string $section): JsonResponse
    {
        $config = self::SECTIONS[$section];
        $request->validate([
            'show' => ['required', 'boolean'],
            ...array_fill_keys(array_diff($config['switches'], ['show']), ['sometimes', 'boolean']),
            'form_position' => ['sometimes', 'in:left,right'],
            ...array_combine($config['fields'], array_map(fn (string $field): array => ['nullable', 'string', 'max:255', ...self::rulesFor($field)], $config['fields'])),
            // No SVG: an uploaded SVG opened directly could run script on our origin.
            'image' => ['sometimes', 'file', 'mimes:jpeg,png,jpg,webp', 'max:2048'],
            'use_default_image' => ['nullable', 'boolean'],
        ]);

        try {
            $row = fn (string $field, string $value): array => ['option_name' => $config['option'], 'optional_field' => $field, 'option_value' => $value, 'status' => ''];

            $rows = [];
            foreach ($config['switches'] as $switch) {
                if ($switch === 'show' || $request->has($switch)) { // a card switch left out (older form) stays as it is
                    $rows[] = $row($switch, $request->boolean($switch) ? '1' : '0');
                }
            }
            if ($section === 'login' && $request->has('form_position')) {
                $rows[] = $row('form_position', (string) $request->input('form_position'));
            }
            foreach ($config['fields'] as $field) {
                $rows[] = $row($field, trim((string) $request->input($field, '')));
            }

            if ($request->boolean('use_default_image')) {
                $rows[] = $row('image', '');
            } elseif ($request->hasFile('image')) {
                $rows[] = $row('image', basename((string) Attach::put('images', $request->file('image'), null, true)));
            }

            CommonSettings::upsert($rows, ['option_name', 'optional_field'], ['option_value']);

            return successResponse(__('message.updated-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
