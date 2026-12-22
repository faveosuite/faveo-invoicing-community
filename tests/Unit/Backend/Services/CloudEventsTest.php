<?php

namespace Tests\Unit\Backend\Services;

use App\License\Models\InstallationLog;
use App\License\Models\License;
use App\License\Services\Ed25519SigningService;
use App\Model\Cloud\CloudEvent;
use App\Model\Common\FaveoCloud;
use App\Model\Order\Order;
use App\Model\Product\CloudProducts;
use App\Model\Product\Entitlement;
use App\Model\Product\Product;
use App\Services\Cloud\CloudEvents;
use App\Services\EntitlementService;
use App\ThirdPartyApp;
use App\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\DBTestCase;

class CloudEventsTest extends DBTestCase
{
    private Product $product;

    /** @var list<array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        ThirdPartyApp::firstOrCreate(['app_name' => 'faveo_app_key'], ['app_key' => 'cloud-key', 'app_secret' => 'cloud-secret']);
        FaveoCloud::firstOrCreate([], ['cloud_central_domain' => 'https://central.test', 'cloud_cname' => 'test']);
        $this->product = Product::factory()->create();
        CloudProducts::create(['cloud_product' => $this->product->id]);
    }

    /** @param  list<Response>  $responses */
    private function events(array $responses): CloudEvents
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CloudEvents(new Client(['handler' => $stack]));
    }

    /** An order's license, checked in from the tenant's domain ('' = no tenant yet). */
    private function cloudLicense(string $domain = 'acme.faveocloud.test'): License
    {
        $order = Order::factory()->create(['product' => $this->product->id, 'client' => User::factory()->create()->id, 'order_status' => 'executed']);
        $license = License::create([
            'product_id' => $this->product->id, 'license_code' => 'CLOUD'.strtoupper(uniqid()).'0005',
            'license_order_number' => $order->number, 'license_limit' => 1, 'license_status' => 1,
        ]);
        if ($domain !== '') {
            InstallationLog::create(['license_code' => $license->license_code, 'installation_domain' => $domain, 'installation_last_active_date' => now()]);
        }

        return $license;
    }

    public function test_a_cloud_license_change_queues_one_license_updated_and_other_products_none(): void
    {
        $chat = Entitlement::create(['code' => 'chat', 'label' => 'Chat', 'type' => 'boolean', 'default_value' => '0']);
        $license = $this->cloudLicense(); // its first date grants already queue one
        $service = resolve(EntitlementService::class);

        $service->setOverride($license, $chat, '1', null);
        $service->setOverride($license, $chat, '0', null); // still pending: no more events
        $this->assertSame(1, CloudEvent::where('type', CloudEvents::LICENSE_UPDATED)->whereNull('sent_at')->where('payload->license_id', $license->id)->count());
        $this->assertSame('acme.faveocloud.test', CloudEvent::where('payload->license_id', $license->id)->value('tenant'));

        $selfHosted = License::create(['product_id' => Product::factory()->create()->id, 'license_code' => 'SELF'.uniqid(), 'license_domain' => 'x.test', 'license_limit' => 1, 'license_status' => 1]);
        $service->setOverride($selfHosted, $chat, '1', null);
        $this->assertSame(0, CloudEvent::where('payload->license_id', $selfHosted->id)->count());
    }

    public function test_an_event_is_sent_signed_and_carries_the_ed25519_signed_record(): void
    {
        $license = $this->cloudLicense();
        $event = resolve(CloudEvents::class)->record(CloudEvents::LICENSE_UPDATED, 'acme.faveocloud.test', ['license_id' => $license->id]);

        $this->assertTrue($this->events([new Response(200, [], '{"status":"success"}')])->send($event));

        $request = $this->history[0]['request'];
        $body = (string) $request->getBody();
        $secret = (string) ThirdPartyApp::where('app_name', 'faveo_app_key')->value('app_secret');
        $this->assertStringEndsWith('/billing/events', (string) $request->getUri());
        $this->assertSame($event->id, $request->getHeaderLine('webhook-id'));
        $this->assertSame(
            CloudEvents::signature($event->id, $request->getHeaderLine('webhook-timestamp'), $body, $secret),
            $request->getHeaderLine('webhook-signature'),
        );

        $data = json_decode($body, true)['data'];
        $this->assertSame('https://acme.faveocloud.test', $data['root_url']);
        $this->assertTrue(resolve(Ed25519SigningService::class)->verify(
            $license->product_id.'|'.$license->license_code.'|'.$data['root_url'].'|'.$data['entitlements'],
            $data['entitlements_signature'],
        ));
        $this->assertNotNull($event->fresh()->sent_at);
    }

    public function test_a_refused_event_is_retried_with_growing_gaps_then_failed_after_3_days(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $event = resolve(CloudEvents::class)->record(CloudEvents::LICENSE_SUSPENDED, 'acme.faveocloud.test', ['license_code' => 'X']);

        $this->assertFalse($this->events([new Response(500)])->send($event));
        $this->assertSame('2026-11-20 10:01:00', $event->fresh()->next_attempt_at?->toDateTimeString());

        $this->assertFalse($this->events([new Response(401)])->send($event->fresh()));
        $this->assertSame('2026-11-20 10:05:00', $event->fresh()->next_attempt_at?->toDateTimeString());

        Carbon::setTestNow('2026-11-23 10:00:01');
        $this->assertFalse($this->events([new Response(500)])->send($event->fresh()));
        $this->assertNotNull($event->fresh()->failed_at);
        $this->assertSame(0, $this->events([])->sendDue()); // failed: not sent again

        resolve(CloudEvents::class)->resend($event->fresh());
        $this->assertSame(1, $this->events([new Response(200)])->sendDue());
        Carbon::setTestNow();
    }

    public function test_a_suspend_still_waiting_is_sent_as_the_status_the_license_has_when_sent(): void
    {
        $license = $this->cloudLicense();

        $license->update(['license_status' => 2]); // the cloud is down: this one keeps retrying
        $license->update(['license_status' => 1]);

        $events = CloudEvent::whereIn('type', [CloudEvents::LICENSE_SUSPENDED, CloudEvents::LICENSE_UNSUSPENDED])->where('payload->license_id', $license->id)->get();
        $this->assertCount(1, $events, 'one pending status event per license');

        $this->assertTrue($this->events([new Response(200)])->send($events->first()));
        $this->assertSame(CloudEvents::LICENSE_UNSUSPENDED, json_decode((string) $this->history[0]['request']->getBody(), true)['type']);
    }

    public function test_a_change_made_while_the_record_was_being_sent_is_sent_again(): void
    {
        $license = $this->cloudLicense();
        CloudEvent::query()->delete();
        $event = resolve(CloudEvents::class)->record(CloudEvents::LICENSE_UPDATED, 'acme.faveocloud.test', ['license_id' => $license->id]);
        $stack = HandlerStack::create(new MockHandler([function () use ($license) {
            \Illuminate\Support\Facades\DB::table('licenses')->where('id', $license->id)->increment('version'); // committed mid-send

            return new Response(200);
        }]));

        $this->assertTrue((new CloudEvents(new Client(['handler' => $stack])))->send($event));

        $this->assertSame(1, CloudEvent::where('type', CloudEvents::LICENSE_UPDATED)->whereNull('sent_at')->where('payload->license_id', $license->id)->count());
    }

    public function test_a_change_after_a_failed_try_gets_its_own_event_id(): void
    {
        $license = $this->cloudLicense();
        CloudEvent::query()->delete();
        $tried = resolve(CloudEvents::class)->record(CloudEvents::LICENSE_UPDATED, 'acme.faveocloud.test', ['license_id' => $license->id]);
        $this->assertFalse($this->events([new Response(504)])->send($tried)); // the cloud may have taken it

        resolve(CloudEvents::class)->licenseChanged($license);

        $ids = CloudEvent::where('type', CloudEvents::LICENSE_UPDATED)->whereNull('sent_at')->where('payload->license_id', $license->id)->pluck('id');
        $this->assertCount(2, $ids);
        $this->assertContains($tried->id, $ids);
    }

    public function test_the_daily_reconcile_queues_every_active_cloud_license(): void
    {
        $active = $this->cloudLicense('one.faveocloud.test');
        $this->cloudLicense(''); // no tenant yet

        resolve(CloudEvents::class)->reconcile();

        $this->assertSame(1, CloudEvent::where('type', CloudEvents::LICENSE_UPDATED)->where('payload->license_id', $active->id)->count());
    }

    public function test_the_daily_reconcile_resends_a_suspended_licenses_status(): void
    {
        $suspended = $this->cloudLicense('two.faveocloud.test');
        $suspended->update(['license_status' => 2]);
        CloudEvent::query()->update(['failed_at' => now()]); // the suspend gave up after 3 days

        resolve(CloudEvents::class)->reconcile();

        $this->assertSame(1, CloudEvent::where('type', CloudEvents::LICENSE_SUSPENDED)->whereNull('failed_at')->where('payload->license_id', $suspended->id)->count());
        $this->assertSame(0, CloudEvent::where('type', CloudEvents::LICENSE_UPDATED)->whereNull('failed_at')->where('payload->license_id', $suspended->id)->count());
    }

    public function test_a_replaced_or_ended_orders_license_never_reaches_the_tenant(): void
    {
        $domain = 'moved.faveocloud.test';
        $replaced = $this->cloudLicense($domain);
        $ended = $this->cloudLicense($domain);
        $deleted = $this->cloudLicense($domain);
        $current = $this->cloudLicense($domain);
        \Illuminate\Support\Facades\DB::table('terminated_order_upgrade')->insert(['terminated_order_id' => $replaced->order->id, 'upgraded_order_id' => $current->order->id]);
        $ended->order->update(['order_status' => 'Terminated']);
        \App\Model\Product\Subscription::factory()->create(['order_id' => $deleted->order->id, 'product_id' => $this->product->id, 'user_id' => $deleted->order->client, 'is_deleted' => 1]);
        CloudEvent::query()->delete();

        foreach ([$replaced, $ended, $deleted] as $old) {
            License::find($old->id)->update(['license_status' => 0]);
        }
        $this->assertSame(0, CloudEvent::count());

        resolve(CloudEvents::class)->reconcile();
        $this->assertSame([$current->id], CloudEvent::where('tenant', $domain)->get()->pluck('payload.license_id')->unique()->values()->all());
    }
}
