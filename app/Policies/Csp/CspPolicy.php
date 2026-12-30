<?php

namespace App\Policies\Csp;

use App\Model\Common\ChatScript;
use Illuminate\Support\Facades\Vite;
use Spatie\Csp\Directive;
use Spatie\Csp\Keyword;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;
use Throwable;

class CspPolicy implements Preset
{
    private const string RAZORPAY = '*.razorpay.com';

    private const string TAWK = '*.tawk.to';

    public function configure(Policy $policy): void
    {
        if (Vite::isRunningHot()) {
            return;
        }

        $policy
            ->add(Directive::DEFAULT, Keyword::SELF)
            ->add(Directive::SCRIPT, [
                Keyword::REPORT_SAMPLE,
                Keyword::UNSAFE_INLINE,
                Keyword::UNSAFE_EVAL,
                Keyword::SELF,
                'cdn.jsdelivr.net',         // tawk.to emoji
                'cdnjs.cloudflare.com',     // installer: timezone detection
                'unpkg.com',                // Leaflet map (cloud settings)
                'connect.facebook.net',     // WhatsApp sign-up
                self::RAZORPAY,
                'js.stripe.com',
                '*.js.stripe.com',
                self::TAWK,
                'www.google.com',           // reCAPTCHA
                'www.gstatic.com',          // reCAPTCHA
                'www.googletagmanager.com',
                'www.googleadservices.com',
                'googleads.g.doubleclick.net',
            ])
            ->add(Directive::STYLE, [
                Keyword::REPORT_SAMPLE,
                Keyword::UNSAFE_INLINE,
                Keyword::SELF,
                'cdn.jsdelivr.net',         // tawk.to
                'fonts.googleapis.com',     // tawk.to
                self::TAWK,
                'fonts.bunny.net',          // Pulse dashboard
                'unpkg.com',                // Leaflet map
            ])
            ->add(Directive::OBJECT, [Keyword::NONE])
            ->add(Directive::BASE, [Keyword::SELF])
            ->add(Directive::CONNECT, [
                Keyword::SELF,
                ...$this->sentryHost(),
                self::RAZORPAY,
                'api.stripe.com',
                self::TAWK,
                'wss://*.tawk.to',
                'connect.facebook.net',
                'www.facebook.com',
                'google.com',
                'www.google.com',
                'www.google.co.in',
                'analytics.google.com',
                '*.analytics.google.com',
                '*.google-analytics.com',
                'www.googletagmanager.com',
                'www.googleadservices.com',
                'googleads.g.doubleclick.net',
                'stats.g.doubleclick.net',
            ])
            ->add(Directive::FONT, [
                Keyword::SELF,
                self::TAWK,
                'fonts.gstatic.com',        // tawk.to
                'fonts.bunny.net',          // Pulse dashboard
            ])
            ->add(Directive::FRAME, [
                Keyword::SELF,
                self::RAZORPAY,
                'js.stripe.com',
                '*.js.stripe.com',
                'hooks.stripe.com',         // bank card checks (3D Secure)
                self::TAWK,
                'www.facebook.com',
                'web.facebook.com',
                'www.google.com',           // reCAPTCHA
                'recaptcha.google.com',
                'www.googletagmanager.com',
                'td.doubleclick.net',
            ])
            ->add(Directive::IMG, [
                Keyword::SELF,
                'data:',
                self::RAZORPAY,
                self::TAWK,
                'cdn.jsdelivr.net',         // tawk.to emoji
                'tawk.link',                // files shared in chat
                'www.facebook.com',
                'www.google.com',
                'www.google.co.in',
                'www.googletagmanager.com',
                'www.googleadservices.com',
                'googleads.g.doubleclick.net',
                '*.google-analytics.com',
                'gravatar.com',             // Pulse dashboard
                'www.gravatar.com',         // profile pictures of users without a photo
                '*.tile.openstreetmap.org', // Leaflet map
                'unpkg.com',                // Leaflet map pins
                'www.faveohelpdesk.com',    // older product descriptions
                // Images inside GitHub release notes (my-orders page).
                '*.githubusercontent.com',
                'github.com',
            ])
            ->add(Directive::MANIFEST, [Keyword::SELF])
            ->add(Directive::MEDIA, [
                Keyword::SELF,
                self::TAWK,
            ])
            ->add(Directive::WORKER, [Keyword::SELF])
            ->setReportUri((string) url(config('csp.report_uri'))); // @phpstan-ignore cast.string

        $this->allowScriptDomains($policy);
    }

    /**
     * Scripts added by the admin (Settings > Widgets > Analytics) may load from the domains they
     * need. They only run on the client pages, so the admin panel's policy stays as it is.
     */
    private function allowScriptDomains(Policy $policy): void
    {
        if (request()->is('admin', 'admin/*') || request()->expectsJson()) {
            return;
        }

        try {
            $domains = ChatScript::all()->flatMap->cspDomains()->unique()->values()->all();
        } catch (Throwable) {
            return; // not installed yet, so no table to read
        }

        if ($domains === []) {
            return;
        }

        $policy
            ->add([Directive::SCRIPT, Directive::STYLE, Directive::IMG, Directive::FONT, Directive::FRAME, Directive::MEDIA, Directive::CONNECT], $domains)
            ->add(Directive::CONNECT, array_map(fn (string $domain): string => 'wss://'.$domain, $domains));
    }

    /**
     * The browser sends crash reports to the host named in the configured DSN.
     *
     * @return list<string>
     */
    private function sentryHost(): array
    {
        $host = parse_url((string) config('sentry.dsn'), PHP_URL_HOST);

        return is_string($host) ? [$host] : [];
    }
}
