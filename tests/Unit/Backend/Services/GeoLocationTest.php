<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Services;

use App\Services\GeoLocation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Phar;
use PharData;
use Tests\TestCase;

class GeoLocationTest extends TestCase
{
    // MaxMind's public test City database (CC BY-SA 4.0; built 2016, so never "fresh"). 81.2.69.142 is London in it.
    private const string TEST_DB = __DIR__.'/../../../Fixtures/GeoIP2-City-Test.mmdb';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/geo-test-'.uniqid();
        mkdir($this->dir);
        Cache::forget('geo_ip_paused');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function geo(): GeoLocation
    {
        return new GeoLocation($this->dir.'/GeoLite2-City.mmdb');
    }

    public function test_private_addresses_are_not_looked_up(): void
    {
        Http::fake();

        $this->assertSame('', $this->geo()->locate('10.0.0.5')['iso_code']);
        $this->assertSame('', $this->geo()->locate('127.0.0.1')['iso_code']);
        Http::assertNothingSent();
    }

    public function test_a_fresh_database_answers_with_state_and_city(): void
    {
        copy(self::TEST_DB, $this->dir.'/GeoLite2-City.mmdb');
        $geo = new class($this->dir.'/GeoLite2-City.mmdb') extends GeoLocation
        {
            public function isFresh(string $file): bool
            {
                return true; // the test database is old; pretend it was just downloaded
            }
        };
        Http::fake();

        $found = $geo->locate('81.2.69.142');

        $this->assertSame('GB', $found['iso_code']);
        $this->assertSame('London', $found['city']);
        $this->assertSame('ENG', $found['state']);
        Http::assertNothingSent();
    }

    public function test_without_a_fresh_database_the_services_answer_in_order_and_are_remembered(): void
    {
        copy(self::TEST_DB, $this->dir.'/GeoLite2-City.mmdb'); // built 2016: must not be used
        $ip = '8.8.'.random_int(0, 255).'.'.random_int(1, 254);
        Http::fake([
            'api.country.is/*' => Http::response('down', 500),
            'get.geojs.io/*' => Http::response(['country' => 'de']),
        ]);

        $this->assertSame('DE', $this->geo()->locate($ip)['iso_code']);
        $this->assertSame('DE', $this->geo()->locate($ip)['iso_code']);
        Http::assertSentCount(2); // two services the first time, none the second
        Cache::forget('geo_ip_'.md5($ip));
    }

    public function test_when_no_service_answers_lookups_pause(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);

        $this->assertSame('', $this->geo()->locate('8.8.4.'.random_int(1, 254))['iso_code']);
        Http::assertSentCount(3);

        $this->assertSame('', $this->geo()->locate('8.8.4.'.random_int(1, 254))['iso_code']);
        Http::assertSentCount(3); // paused: no new requests
    }

    public function test_update_installs_a_downloaded_database(): void
    {
        $archive = $this->dir.'/GeoLite2-City_20261221.tar';
        $tar = new PharData($archive);
        $tar->addFile(self::TEST_DB, 'GeoLite2-City_20261221/GeoLite2-City.mmdb');
        $tar->compress(Phar::GZ);
        Http::fake(['download.maxmind.com/*' => Http::response((string) file_get_contents($archive.'.gz'))]);
        unlink($archive);
        unlink($archive.'.gz');

        $this->assertSame('', $this->geo()->update('key'));
        $this->assertFileEquals(self::TEST_DB, $this->dir.'/GeoLite2-City.mmdb');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'license_key=key') && str_contains($request->url(), 'edition_id=GeoLite2-City'));
    }

    public function test_a_bad_download_keeps_the_previous_database(): void
    {
        file_put_contents($this->dir.'/GeoLite2-City.mmdb', 'previous');

        Http::fake(['*' => Http::sequence()->push('', 401)->push('not an archive')]);

        $this->assertSame(__('message.maxmind_key_invalid'), $this->geo()->update('bad'));
        $this->assertNotSame('', $this->geo()->update('key'));

        $this->assertStringEqualsFile($this->dir.'/GeoLite2-City.mmdb', 'previous');
    }

    public function test_check_key_asks_maxmind_without_downloading(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 200)->push('Invalid license key', 401)->push('', 503)]);

        $this->assertSame('', $this->geo()->checkKey('good'));
        $this->assertSame(__('message.maxmind_key_invalid'), $this->geo()->checkKey('bad'));
        $this->assertSame(__('message.maxmind_unreachable'), $this->geo()->checkKey('good'));
        Http::assertSent(fn ($request): bool => $request->method() === 'HEAD');
    }
}
