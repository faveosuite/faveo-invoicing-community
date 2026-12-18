<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

/**
 * Why a delivery attempt failed, as a short stable code (stored in webhook_deliveries.error and
 * returned by the API) and as a plain sentence for staff. Transport errors (cURL messages,
 * exception text) never reach the admin screens as they are.
 */
final class WebhookErrors
{
    public const TIMEOUT = 'timeout';

    public const UNRESOLVABLE_HOST = 'unresolvable_host';

    public const CONNECTION_REFUSED = 'connection_refused';

    public const TLS_ERROR = 'tls_error';

    public const EMPTY_REPLY = 'empty_reply';

    public const CONNECTION_FAILED = 'connection_failed';

    public const ENDPOINT_DISABLED = 'endpoint_disabled';

    /** cURL error numbers of a failed TLS handshake or certificate check. */
    private const TLS_CURL_CODES = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /**
     * The code for a transport failure, from the exception message of the HTTP client.
     */
    public static function fromTransport(string $message): string
    {
        $curl = preg_match('/cURL error (\d+)/i', $message, $m) === 1 ? (int) $m[1] : null;
        $text = strtolower($message);

        return match (true) {
            $curl === 28 || str_contains($text, 'timed out') => self::TIMEOUT,
            $curl === 6 || str_contains($text, 'could not resolve') => self::UNRESOLVABLE_HOST,
            str_contains($text, 'refused') => self::CONNECTION_REFUSED,
            in_array($curl, self::TLS_CURL_CODES, true) || str_contains($text, 'ssl') || str_contains($text, 'certificate') => self::TLS_ERROR,
            $curl === 52 || str_contains($text, 'empty reply') => self::EMPTY_REPLY,
            default => self::CONNECTION_FAILED,
        };
    }

    /**
     * A plain sentence for a stored error: one of the codes above, http_<status>,
     * "blocked: <reason>", or (older rows) the raw transport message.
     */
    public static function describe(?string $error): ?string
    {
        $error = trim((string) $error);
        if ($error === '') {
            return null;
        }

        if (preg_match('/^http_(\d{3})$/', $error, $m) === 1) {
            return __('helpdesk.webhook_error_http', ['status' => $m[1]]);
        }
        if (str_starts_with($error, 'blocked:')) {
            $key = 'helpdesk.webhook_url_refused_'.trim(substr($error, strlen('blocked:')));

            return trans()->has($key) ? __($key) : __('helpdesk.webhook_url_refused_invalid_url');
        }

        $code = in_array($error, self::codes(), true) ? $error : self::fromTransport($error);

        return __('helpdesk.webhook_error_'.$code, ['seconds' => (int) config('helpdesk.webhooks.timeout', 10)]);
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return [self::TIMEOUT, self::UNRESOLVABLE_HOST, self::CONNECTION_REFUSED, self::TLS_ERROR, self::EMPTY_REPLY, self::CONNECTION_FAILED, self::ENDPOINT_DISABLED];
    }
}
