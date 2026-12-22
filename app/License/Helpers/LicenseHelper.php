<?php

namespace App\License\Helpers;

use DateTime;

class LicenseHelper
{
    public static function validateIntegerValue(mixed $number, int $min = 1, int $max = 999999999): bool
    {
        if (is_float($number)) {
            return false;
        }

        return filter_var($number, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]) !== false;
    }

    public static function verifyDateTime(?string $datetime, string $format): bool
    {
        if (in_array($datetime, [null, '', '0'], strict: true) || ($format === '' || $format === '0')) {
            return false;
        }

        $dt = DateTime::createFromFormat($format, $datetime);
        $errors = DateTime::getLastErrors();

        return $dt && empty($errors['warning_count']);
    }

    public static function validateRawDomain(?string $url): bool
    {
        if (in_array($url, [null, '', '0'], strict: true)) {
            return false;
        }

        return (bool) preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', strtolower($url));
    }

    public static function getRawDomain(?string $url): string
    {
        if (in_array($url, [null, '', '0'], strict: true)) {
            return '';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (empty($scheme)) {
            $url = 'http://'.$url;
        }

        return str_ireplace('www.', '', (string) (parse_url($url, PHP_URL_HOST) ?? ''));
    }

    /**
     * The install address as it is stored everywhere: no scheme, www or trailing slash, path kept.
     * "https://www.example.com/helpdesk/" → "example.com/helpdesk". Products send it, so markup never gets in.
     */
    public static function installationDomain(?string $url): string
    {
        $url = str_replace(['<', '>', '"', "'"], '', (string) $url);
        if (in_array($url, ['', '0'], strict: true) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return self::getRawDomain($url);
        }

        $parsed = parse_url($url);

        return str_ireplace('www.', '', $parsed['host'] ?? '').rtrim($parsed['path'] ?? '', '/');
    }

    /**
     * A real internet domain is one place whatever IP its server has today. localhost, IP addresses
     * and private names (.local, .test…) exist on many servers, so for those the IP tells them apart.
     */
    public static function isPublicDomain(?string $installationDomain): bool
    {
        $host = strtolower((string) parse_url('https://'.$installationDomain, PHP_URL_HOST));

        return str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)
            && ! preg_match('/\.(localhost|local|localdomain|test|example|invalid|internal|intranet|lan|home|corp|private|arpa)$/', $host);
    }

    /** The key that tells two places apart when counting installations against the limit. */
    public static function installationPlace(?string $installationDomain, ?string $ip): string
    {
        return strtolower((string) $installationDomain).(self::isPublicDomain($installationDomain) ? '' : '|'.$ip);
    }

    /**
     * Log an admin action on a license to the Activity Log, as the signed-in admin ("System" for
     * automatic ones such as auto-bans). $message is plain text: the Activity Log shows HTML.
     *
     * @param  array<string, mixed>  $changes  ['old' => [...], 'attributes' => [...]]
     */
    public static function logAdminAction(string $event, string $message, array $changes = []): void
    {
        logActivity(e($message), $event, 'License', properties: $changes);
    }

    /** "license ABCD…, order 1234" — how a license is named in the Activity Log. */
    public static function licenseName(?string $code, ?string $orderNumber): string
    {
        return 'license '.$code.($orderNumber ? ', order '.$orderNumber : '');
    }

    public static function formatClient(?string $licenseCode, ?string $clientEmail): string
    {
        if (! in_array($licenseCode, [null, '', '0'], strict: true)) {
            return $licenseCode;
        }

        if (filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            return (string) $clientEmail;
        }

        return 'Unknown Client';
    }

    public static function statusFormatter(mixed $status): mixed
    {
        if (strtolower($status) === 'active') {
            return 1;
        }

        if (strtolower($status) === 'inactive') {
            return 0;
        }

        return $status;
    }
}
