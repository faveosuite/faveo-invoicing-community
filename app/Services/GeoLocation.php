<?php

declare(strict_types=1);

namespace App\Services;

use App\Model\Common\CommonSettings;
use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PharData;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Where a visitor is, from their IP.
 *
 * 1. MaxMind's free GeoLite2 City database, read on this server: instant, nothing is sent anywhere.
 *    `geo:update-database` downloads it weekly with the licence key saved in Settings → Third-Party
 *    Integrations → Geolocation (common_settings). MaxMind's licence says old
 *    copies must go within 30 days of a new release, so a file built more than 30 days ago is not used.
 * 2. Without a usable file: free public lookup services (country only). Each IP is remembered for
 *    30 days; when none answers, lookups pause for 5 minutes so an outage doesn't slow every visitor.
 * 3. Otherwise nothing: the visitor gets the default currency, and no state/city is guessed.
 */
class GeoLocation
{
    /** Tried in order; each answers JSON with the two-letter code in "country". */
    public const array SERVICES = [
        'https://api.country.is/%s',
        'https://get.geojs.io/v1/ip/country/%s.json',
        'https://ipinfo.io/%s/json',
    ];

    private const int MAX_AGE = 30 * 86400;

    private const string DOWNLOAD_URL = 'https://download.maxmind.com/app/geoip_download';

    /** common_settings.option_name of the MaxMind rows: license_key, last_update_at, last_update_error */
    public const string SETTING = 'maxmind';

    /** @var array<string, Reader|null> one open reader per file per request */
    private static array $readers = [];

    public function __construct(private readonly ?string $file = null) {}

    /**
     * The saved MaxMind licence key, or '' when there is none. Plain text, like the app's other API keys:
     * common_settings.option_value is 191 characters, too short for an encrypted key.
     */
    public static function licenseKey(): string
    {
        return (string) commonSettings(self::SETTING, 'license_key');
    }

    public static function saveSetting(string $field, ?string $value): void
    {
        if ($value === null) {
            CommonSettings::where('option_name', self::SETTING)->where('optional_field', $field)->delete();

            return;
        }
        CommonSettings::upsert(
            [['option_name' => self::SETTING, 'optional_field' => $field, 'option_value' => $value, 'status' => '']],
            ['option_name', 'optional_field'],
            ['option_value']
        );
    }

    /** Remember how the last download went, for the settings page: '' = it worked. */
    public static function recordUpdate(string $error): void
    {
        self::saveSetting('last_update_at', now()->toIso8601String());
        self::saveSetting('last_update_error', $error === '' ? null : mb_strimwidth($error, 0, 190, '…')); // option_value is 191 characters
    }

    /**
     * Ask MaxMind whether $licenseKey may download the database. A HEAD request: nothing is downloaded.
     *
     * @return string '' when it may, else why not
     */
    public function checkKey(string $licenseKey): string
    {
        try {
            $status = Http::timeout(15)->head(self::DOWNLOAD_URL, ['edition_id' => 'GeoLite2-City', 'license_key' => $licenseKey, 'suffix' => 'tar.gz'])->status();
        } catch (Throwable) {
            return __('message.maxmind_unreachable');
        }

        return match (true) {
            $status >= 200 && $status < 300 => '',
            $status === 401 => __('message.maxmind_key_invalid'),
            default => __('message.maxmind_unreachable'),
        };
    }

    /** Where the downloaded database lives (storage/app is not in git). */
    public function file(): string
    {
        return $this->file ?? storage_path('app/geoip/GeoLite2-City.mmdb');
    }

    /**
     * @return array{ip: string, iso_code: string, state: string, city: string, timezone: string}
     */
    public function locate(?string $ip = null): array
    {
        // request()->ip() honours TRUSTED_PROXIES, so behind a proxy this is still the visitor
        $ip ??= (string) request()->ip();
        $found = ['ip' => $ip, 'iso_code' => '', 'state' => '', 'city' => '', 'timezone' => ''];

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $found; // a local or private address: nothing to look up
        }

        $reader = $this->isFresh($this->file()) ? $this->reader($this->file()) : null;
        if ($reader instanceof Reader) {
            try {
                $record = $reader->city($ip);

                return [
                    'ip' => $ip,
                    'iso_code' => (string) $record->country->isoCode,
                    'state' => (string) $record->mostSpecificSubdivision->isoCode,
                    'city' => (string) $record->city->name,
                    'timezone' => (string) $record->location->timeZone,
                ];
            } catch (AddressNotFoundException) {
                return $found;
            } catch (Throwable) {
                // a damaged file: let the public services answer
            }
        }

        return ['iso_code' => $this->serviceCountry($ip)] + $found;
    }

    /** Whether the database file may be used: it opens and was built no more than 30 days ago. */
    public function isFresh(string $file): bool
    {
        $built = $this->built($file);

        return $built !== null && time() - $built <= self::MAX_AGE;
    }

    /** When MaxMind built the file (Unix time), or null when it can't be opened. */
    public function built(string $file): ?int
    {
        $built = $this->reader($file)?->metadata()->buildEpoch;

        return $built === null ? null : (int) $built;
    }

    /**
     * Download the GeoLite2 City database with $licenseKey. The working file is only replaced by a
     * download that opens as a City database, so a bad download never breaks lookups.
     *
     * @return string '' on success, else why not
     */
    public function update(string $licenseKey): string
    {
        $file = $this->file();
        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0755, true)) {
            return 'Cannot create '.dirname($file).'.';
        }

        $base = (string) tempnam(sys_get_temp_dir(), 'geolite2');
        $archive = $base.'.tar.gz'; // PharData goes by the extension
        $tmp = $file.'.tmp';
        try {
            $response = Http::timeout(120)->sink($archive)->get(self::DOWNLOAD_URL, [
                'edition_id' => 'GeoLite2-City', 'license_key' => $licenseKey, 'suffix' => 'tar.gz',
            ]);
            if ($response->status() === 401) {
                return __('message.maxmind_key_invalid');
            }
            if (! $response->successful()) {
                return 'Could not download the database: HTTP '.$response->status();
            }

            foreach (new RecursiveIteratorIterator(new PharData($archive)) as $entry) {
                if (str_ends_with($entry->getFilename(), '.mmdb')) {
                    copy($entry->getPathname(), $tmp);
                    break;
                }
            }

            unset(self::$readers[$tmp]);
            if (! str_contains((string) $this->reader($tmp)?->metadata()->databaseType, 'City')) {
                return 'The downloaded database is not usable; the previous one is kept.';
            }
            unset(self::$readers[$tmp], self::$readers[$file]);
            rename($tmp, $file);

            return '';
        } catch (Throwable $e) {
            return 'Could not update the database: '.$e->getMessage();
        } finally {
            @unlink($base);
            @unlink($archive);
            @unlink($tmp);
        }
    }

    private function reader(string $file): ?Reader
    {
        if (! is_readable($file)) {
            return null;
        }

        try {
            return self::$readers[$file] ??= new Reader($file);
        } catch (Throwable) {
            return null; // damaged or not a MaxMind file
        }
    }

    /** The country from the public services (remembered per IP for 30 days), or '' when none answers. */
    private function serviceCountry(string $ip): string
    {
        $key = 'geo_ip_'.md5($ip); // NOSONAR - names a cache key, protects nothing
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        if (Cache::has('geo_ip_paused')) {
            return '';
        }

        foreach (self::SERVICES as $service) {
            try {
                $country = strtoupper((string) Http::timeout(2)->get(sprintf($service, rawurlencode($ip)))->json('country'));
            } catch (Throwable) {
                continue;
            }
            if (preg_match('/^[A-Z]{2}$/', $country)) {
                Cache::put($key, $country, self::MAX_AGE);

                return $country;
            }
        }

        Cache::put('geo_ip_paused', true, 300);

        return '';
    }
}
