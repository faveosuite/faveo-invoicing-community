<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Model\Common\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers where a visitor came from until they sign up. The company website adds the
 * FIELDS below to its links to us; a visitor who comes straight here is worked out from
 * the link's UTM values, a Google ad's click id, or the site that sent them.
 */
class CaptureSignupSource
{
    private const string SESSION_KEY = 'signup_source';

    /** Longest value kept for each field. */
    private const array FIELDS = [
        'traffic_source' => 150,
        'utm_source' => 150,
        'utm_medium' => 150,
        'utm_campaign' => 150,
        'ref_source' => 150,
        'ref_medium' => 150,
        'ref_domain' => 150,
        'first_referrer' => 500,
        'first_entry_page' => 500,
        'first_entry_url' => 500,
    ];

    private const array GOOGLE_AD_PARAMS = ['gclid', 'gbraid', 'wbraid'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET')) {
            $this->capture($request);
        }

        return $next($request);
    }

    /**
     * What to save on a new user. `referrer` is the name to show for the source.
     *
     * @return array{referrer: string, signup_source: array<string, string>|null}
     */
    public static function forNewUser(): array
    {
        $source = (array) session(self::SESSION_KEY, []);
        $type = $source['traffic_source'] ?? '';
        $site = $source['ref_domain'] ?? $source['ref_source'] ?? null;

        $name = match ($type) {
            'referral' => $site ?? $source['utm_source'] ?? $type,
            'campaign', '' => $source['utm_source'] ?? $site ?? $type,
            default => $type,
        };

        return ['referrer' => $name, 'signup_source' => $source ?: null];
    }

    private function capture(Request $request): void
    {
        $session = $request->session();
        $source = $this->fromLink($request);

        // A later "direct" visit tells us nothing new, so it never replaces a real source.
        if ($source !== [] && (($source['traffic_source'] ?? '') !== 'direct' || ! $session->get(self::SESSION_KEY))) {
            $session->put(self::SESSION_KEY, $source);

            return;
        }

        // Only the first page counts: later ones can come from a login provider or a payment
        // page. An empty value is saved too, to mark that the first page has been seen.
        if (! $session->has(self::SESSION_KEY)) {
            $session->put(self::SESSION_KEY, $this->fromReferrer($request));
        }
    }

    /** @return array<string, string> */
    private function fromLink(Request $request): array
    {
        $source = [];

        foreach (self::FIELDS as $field => $length) {
            $value = $request->query($field);

            if (is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '') {
                $source[$field] = Str::limit(trim($value), $length, '');
            }
        }

        if (! isset($source['traffic_source'])) {
            if ($request->hasAny(self::GOOGLE_AD_PARAMS)) {
                $source['traffic_source'] = 'google_ads';
            } elseif (isset($source['utm_source'])) {
                $source['traffic_source'] = $source['utm_source'];
            } elseif ($source !== []) {
                $source['traffic_source'] = 'campaign';
            }
        }

        return $source;
    }

    /** @return array<string, string> */
    private function fromReferrer(Request $request): array
    {
        $referrer = (string) $request->headers->get('referer');

        if ($referrer === '') {
            return ['traffic_source' => 'direct'];
        }

        $host = $this->host($referrer);

        if ($host === '' || $this->isOurs($host, $request)) {
            return [];
        }

        return ['traffic_source' => 'referral', 'ref_domain' => Str::limit($host, self::FIELDS['ref_domain'], '')];
    }

    private function isOurs(string $host, Request $request): bool
    {
        if ($host === $this->host($request->getSchemeAndHttpHost())) {
            return true;
        }

        $website = $this->host((string) Setting::query()->value('website'));

        return $website !== '' && ($host === $website || str_ends_with($host, '.'.$website));
    }

    private function host(string $url): string
    {
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        if (! is_string($host) || ! mb_check_encoding($host, 'UTF-8')) {
            return '';
        }

        return Str::chopStart(strtolower($host), 'www.');
    }
}
