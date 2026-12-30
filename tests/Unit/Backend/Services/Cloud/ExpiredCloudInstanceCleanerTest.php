<?php

namespace Tests\Unit\Backend\Services\Cloud;

use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Common\FaveoCloud;
use App\Model\Mailjob\Condition;
use App\Model\Order\Order;
use App\Model\Product\CloudProducts;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Cloud\ExpiredCloudInstanceCleaner;
use App\ThirdPartyApp;
use App\User;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\DBTestCase;

class ExpiredCloudInstanceCleanerTest extends DBTestCase
{
    use DatabaseTransactions;

    public function test_does_nothing_when_the_cloud_task_is_off(): void
    {
        Condition::where('job', 'cloud')->update(['active' => false]);
        $notDeleted = Subscription::where('is_deleted', 0)->count();

        (new ExpiredCloudInstanceCleaner)();

        $this->assertSame($notDeleted, Subscription::where('is_deleted', 0)->count());
    }

    /** The cloud refuses the first site and deletes the second: only the second is marked deleted, and the first doesn't stop it. */
    public function test_a_site_that_could_not_be_deleted_does_not_stop_the_next_one(): void
    {
        Queue::fake();
        config(['custom.google_chat' => null, 'custom.cloud_delete_job_url_normal' => 'https://jobs.test.local/delete', 'custom.cloud_delete_job_url_custom' => 'https://jobs.test.local/delete']);
        Condition::where('job', 'cloud')->update(['active' => true, 'days' => '10']);
        FaveoCloud::query()->delete();
        FaveoCloud::create(['cloud_central_domain' => 'https://cloud.test.local', 'cloud_cname' => 'test']);
        ThirdPartyApp::updateOrCreate(['app_name' => 'faveo_app_key'], ['app_key' => 'k', 'app_secret' => 's']);
        Subscription::where('is_deleted', 0)->whereIn('product_id', cloudPopupProducts())->update(['is_deleted' => 1]); // leftovers in the test database
        [$refused, $deleted, $recent] = [$this->site('refused.test.local', 30), $this->site('gone.test.local', 30), $this->site('recent.test.local', 5)];
        $asked = [];
        $client = new Client(['handler' => function ($request) use (&$asked) {
            parse_str((string) $request->getBody(), $form);
            $request->getMethod() === 'DELETE' && $asked[] = $form['id'];

            return Create::promiseFor(new Response(200, [], (string) json_encode(($form['id'] ?? '') === 'refused.test.local' ? ['status' => 'fails', 'message' => 'busy'] : ['status' => 'success'])));
        }]);
        $this->app->instance(Client::class, $client);

        (new ExpiredCloudInstanceCleaner)();

        $this->assertSame(['refused.test.local', 'gone.test.local'], $asked);
        $this->assertSame([0, 1, 0], array_map(fn (Subscription $s): int => (int) $s->fresh()->is_deleted, [$refused, $deleted, $recent]));
    }

    /** After a plan change the site belongs to the new order: the old one's expiry must never delete it. */
    #[\PHPUnit\Framework\Attributes\TestWith(['Terminated'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['executed'])]
    public function test_an_old_order_never_deletes_the_site_a_newer_order_owns(string $oldStatus): void
    {
        Queue::fake();
        config(['custom.google_chat' => null]);
        Condition::where('job', 'cloud')->update(['active' => true, 'days' => '10']);
        FaveoCloud::query()->delete();
        FaveoCloud::create(['cloud_central_domain' => 'https://cloud.test.local', 'cloud_cname' => 'test']);
        ThirdPartyApp::updateOrCreate(['app_name' => 'faveo_app_key'], ['app_key' => 'k', 'app_secret' => 's']);
        Subscription::where('is_deleted', 0)->whereIn('product_id', cloudPopupProducts())->update(['is_deleted' => 1]); // leftovers in the test database
        $old = $this->site('live.test.local', 30);
        Order::whereKey($old->order_id)->update(['order_status' => $oldStatus]);
        $this->site('live.test.local', -300);
        $calls = 0;
        $this->app->instance(Client::class, new Client(['handler' => function () use (&$calls) {
            $calls++;

            return Create::promiseFor(new Response(200, [], (string) json_encode(['status' => 'success'])));
        }]));

        (new ExpiredCloudInstanceCleaner)();

        $this->assertSame([0, 0], [$calls, (int) $old->fresh()->is_deleted]);
    }

    /** The site is gone by then, so a cron job that can't be removed must not leave it unrecorded. */
    public function test_deletion_is_recorded_even_when_the_cron_cleanup_fails(): void
    {
        Queue::fake();
        config(['custom.google_chat' => null, 'custom.cloud_delete_job_url_normal' => 'https://jobs.test.local/delete', 'custom.cloud_delete_job_url_custom' => 'https://jobs.test.local/delete']);
        Condition::where('job', 'cloud')->update(['active' => true, 'days' => '10']);
        FaveoCloud::query()->delete();
        FaveoCloud::create(['cloud_central_domain' => 'https://cloud.test.local', 'cloud_cname' => 'test']);
        ThirdPartyApp::updateOrCreate(['app_name' => 'faveo_app_key'], ['app_key' => 'k', 'app_secret' => 's']);
        Subscription::where('is_deleted', 0)->whereIn('product_id', cloudPopupProducts())->update(['is_deleted' => 1]); // leftovers in the test database
        $gone = $this->site('gone.test.local', 30);
        $this->app->instance(Client::class, new Client(['handler' => fn ($request) => $request->getMethod() === 'DELETE' && str_contains((string) $request->getUri(), 'cloud.test.local')
            ? Create::promiseFor(new Response(200, [], (string) json_encode(['status' => 'success'])))
            : Create::rejectionFor(new \RuntimeException('cron server is down'))]));

        (new ExpiredCloudInstanceCleaner)();

        $this->assertSame(1, (int) $gone->fresh()->is_deleted);
    }

    private function site(string $domain, int $expiredDaysAgo): Subscription
    {
        $product = Product::factory()->create();
        CloudProducts::create(['cloud_product' => $product->id, 'cloud_product_key' => 'k'.uniqid()]);
        $code = strtoupper(substr(md5(uniqid()), 0, 12)).'0005';
        $order = Order::create(['client' => User::factory()->create()->id, 'product' => $product->id, 'order_status' => 'executed', 'number' => random_int(10000000, 99999999), 'serial_key' => $code]);
        License::create(['product_id' => $product->id, 'user_id' => $order->client, 'license_code' => $code, 'license_order_number' => $order->number]);
        Installation::create(['product_id' => $product->id, 'user_id' => $order->client, 'license_code' => $code, 'installation_domain' => $domain, 'installation_status' => 1]);

        return Subscription::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'user_id' => $order->client, 'is_deleted' => 0, 'ends_at' => now()->subDays($expiredDaysAgo)]);
    }
}
