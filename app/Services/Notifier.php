<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Controllers\Common\PhpMailController;
use App\Model\Common\Setting;
use App\Model\Notify\NotifyTemplate;
use App\User;
use Logger;
use Throwable;

/**
 * The one way to send a template email. Callers say which email, to whom, and pass only the
 * values that belong to this email (amount, invoice number, link...). Everything shared is
 * done here: the global and per-email on/off switches, who receives it, the recipient's
 * language and the common placeholders (name, logo, contact, reply email...).
 * It never throws: a mail problem is logged and must not break the payment, order or signup
 * that triggered it.
 *
 *     Notifier::send('invoice_created', $user, ['number' => $invoice->number, 'total' => $total]);
 */
final class Notifier
{
    /**
     * @param  string  $template  the email's key, e.g. invoice_mail
     * @param  User|string|null  $to  customer emails: the user, or an email address for people without an
     *                                account. Admin emails: null, they go to the company address.
     * @param  array<string, mixed>  $data  this email's own placeholder values; they win over the common ones
     * @param  array{language?: ?string, to_name?: string, from_name?: string, category?: string, attach?: list<string|array{path: string, options?: array<string, mixed>}>}  $options
     *                                                                                                                                                                                  language: for an address with no account. category: the mail log category, default the key.
     * @return bool whether the email was handed to the mailer
     */
    public static function send(string $template, User|string|null $to, array $data = [], array $options = []): bool
    {
        try {
            return self::deliver($template, $to, $data, $options);
        } catch (Throwable $e) {
            Logger::exception($e);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{language?: ?string, to_name?: string, from_name?: string, category?: string, attach?: list<string|array{path: string, options?: array<string, mixed>}>}  $options
     */
    private static function deliver(string $template, User|string|null $to, array $data, array $options): bool
    {
        $setting = Setting::find(1);
        // Security and payment emails go out even when sending or the email itself is switched off.
        $required = EmailCatalog::isRequired($template);
        if (! $setting instanceof Setting || (! $setting->sending_status && ! $required)) {
            return false;
        }

        $isUser = $to instanceof User;
        $language = $isUser ? $to->language : ($options['language'] ?? null);
        $notifyTemplate = NotifyTemplate::for($template, $language);
        $draft = $notifyTemplate?->draft;
        if (! $notifyTemplate || ! $draft || (! $draft->active && ! $required)) {
            return false;
        }

        // Admin emails go to the company address, unless the code names the admin (e.g. who asked for a report).
        $toAdmin = $draft->audience === 'admin';
        $address = match (true) {
            $isUser => (string) $to->email,
            $toAdmin => (string) $setting->company_email,
            default => (string) $to,
        };
        if ($address === '') {
            return false;
        }

        $values = [
            ...self::commonValues($setting, $isUser ? trim(ucfirst((string) $to->first_name).' '.ucfirst((string) $to->last_name)) : '', $isUser ? (string) $to->email : ''),
            ...$data,
        ];
        $firstName = $isUser ? e(trim((string) $to->first_name)) : (string) $values['name'];
        $values['greeting'] = self::greeting($firstName, $language);

        (new PhpMailController)->sendEmail(
            (string) $setting->email,
            $address,
            $notifyTemplate->content,
            html_entity_decode(self::fill($notifyTemplate->subject, $values), ENT_QUOTES | ENT_HTML5, 'UTF-8'), // a subject is plain text
            $options['category'] ?? $template,
            $values,
            [],
            $options['from_name'] ?? '',
            $options['to_name'] ?? match (true) {
                $isUser => html_entity_decode((string) $values['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                $toAdmin => 'Admin',
                default => '',
            },
            [],
            $options['attach'] ?? [],
            $toAdmin,
        );

        return true;
    }

    /**
     * The placeholders every email (and a custom layout) can use.
     *
     * @return array<string, mixed>
     */
    public static function commonValues(Setting $setting, string $name = '', string $username = '', ?string $firstName = null): array
    {
        $contact = getContactData();

        return [
            // typed by the user: escaped, as the email is HTML
            'name' => e($name),
            'greeting' => self::greeting(e($firstName ?? $name)),
            'username' => e($username),
            'logo' => $contact['logo'],
            'contact' => $contact['contact'],
            'reply_email' => $setting->company_email,
            'company_email' => $setting->company_email,
            'website_url' => url('/'),
            'contact_url' => url('/contact-us'),
            'app_name' => $setting->title,
        ];
    }

    private static function greeting(string $escapedName, ?string $language = null): string
    {
        return trim($escapedName) === ''
            ? __('message.email_greeting', [], $language)
            : __('message.email_greeting_name', ['name' => $escapedName], $language);
    }

    /**
     * Replaces {{key}} with the value given for key. Arrays and objects are skipped; unknown
     * placeholders stay as they are.
     *
     * @param  array<string, mixed>  $values
     */
    public static function fill(string $text, array $values): string
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $pairs['{{'.$key.'}}'] = (string) $value;
            }
        }

        return strtr($text, $pairs);
    }
}
