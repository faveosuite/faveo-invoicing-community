<?php

declare(strict_types=1);

namespace App\Services\Organization;

/**
 * Canonical form of e-mail/organisation domains: lower-case, punycode, no scheme, path, port or "www.".
 */
final class DomainNormalizer
{
    public static function normalize(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        if ($value === '') {
            return null;
        }

        if (str_contains($value, '@')) {
            $value = substr($value, strrpos($value, '@') + 1);
        }

        $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = (string) preg_replace('#[/?\#].*$#', '', $value);
        $value = (string) preg_replace('#:\d+$#', '', $value);
        $value = rtrim($value, '.');

        if (str_starts_with($value, 'www.')) {
            $value = substr($value, 4);
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $value)) {
            $ascii = idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $value = $ascii !== false ? $ascii : $value;
        }

        if (strlen($value) > 191 || ! preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $value)) {
            return null;
        }

        return $value;
    }

    public static function fromEmail(?string $email): ?string
    {
        $email = (string) $email;

        return str_contains($email, '@') ? self::normalize($email) : null;
    }

    public static function isFreeMail(string $domain): bool
    {
        return in_array($domain, (array) config('helpdesk.free_mail_domains', []), true);
    }

    /**
     * Splits "a.com, b.com" or arrays into unique normalised domains; invalid entries are dropped.
     *
     * @param  string|array<int, string>|null  $value
     * @return list<string>
     */
    public static function many(string|array|null $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map(self::normalize(...), array_map(strval(...), $items)))));
    }
}
