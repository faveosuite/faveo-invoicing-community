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
 *     Notifier::send('invoice_mail', $user, ['number' => $invoice->number, 'total' => $total]);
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
        if (! $setting instanceof Setting || ! $setting->sending_status) {
            return false;
        }

        $isUser = $to instanceof User;
        $language = $isUser ? $to->language : ($options['language'] ?? null);
        $notifyTemplate = NotifyTemplate::for($template, $language);
        $draft = $notifyTemplate?->draft;
        if (! $notifyTemplate || ! $draft || ! $draft->active) {
            return false;
        }

        $toAdmin = $draft->audience === 'admin';
        $address = $toAdmin ? (string) $setting->company_email : ($isUser ? (string) $to->email : (string) $to);
        if ($address === '') {
            return false;
        }

        $contact = getContactData();
        $values = [
            'name' => $isUser ? trim(ucfirst((string) $to->first_name).' '.ucfirst((string) $to->last_name)) : '',
            'username' => $isUser ? $to->email : '',
            'logo' => $contact['logo'],
            'contact' => $contact['contact'],
            // the template's own reply-to (in the recipient's language) wins over the company address
            'reply_email' => $notifyTemplate->reply_to ?: $setting->company_email,
            'company_email' => $setting->company_email,
            'website_url' => url('/'),
            'contact_url' => url('/contact-us'),
            'app_name' => $setting->title,
        ];
        $values = [...$values, ...$data];

        (new PhpMailController)->sendEmail(
            (string) $setting->email,
            $address,
            $notifyTemplate->content,
            self::fill($notifyTemplate->subject, $values),
            $options['category'] ?? $template,
            $values,
            [],
            $options['from_name'] ?? '',
            $options['to_name'] ?? ($toAdmin ? 'Admin' : $values['name']),
            [],
            $options['attach'] ?? [],
        );

        return true;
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
