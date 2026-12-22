<?php

namespace Tests\Unit\Backend\Http\Controllers\Front;

use App\DefaultPage;
use App\Http\Controllers\Front\PageController;
use App\Model\Common\CommonSettings;
use App\Model\Common\Setting;
use App\Model\Front\FrontendPage;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Services\Seo\SeoTemplateFormatter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class PageControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    public function test_get_all_pages_success(): void
    {
        FrontendPage::factory()->count(5)->create();

        $response = $this->getJson('/pages');

        $response->assertStatus(200)
            ->assertJsonCount(5, 'data.data');
    }

    public function test_get_all_pages_empty(): void
    {
        $response = $this->getJson('/pages');

        $response->assertStatus(200)
            ->assertJsonCount(0, 'data.data');
    }

    // Test cases for DELETE /pages
    public function test_delete_bulk_pages_success(): void
    {
        $pages = FrontendPage::factory()->count(3)->create();
        $pageIds = $pages->pluck('id')->toArray();

        $response = $this->deleteJson('/pages', ['page_ids' => $pageIds]);

        $response->assertStatus(200)
            ->assertJsonFragment(['message' => __('message.deleted-successfully')]);

        foreach ($pageIds as $id) {
            $this->assertDatabaseMissing('frontend_pages', ['id' => $id]);
        }
    }

    public function test_delete_bulk_pages_validation_error(): void
    {
        $response = $this->deleteJson('/pages', ['page_ids' => []]);

        $response->assertStatus(400)->assertJsonFragment([
            'message' => __('message.select-a-row'),
        ]);
    }

    public function test_get_page_success(): void
    {
        $page = FrontendPage::factory()->create();

        $response = $this->getJson('/page/'.$page->id);

        $response->assertStatus(200)
            ->assertJsonFragment(['type' => $page->type]);
    }

    public function test_get_page_not_found(): void
    {
        $response = $this->getJson('/page/9999');

        $response->assertStatus(400);
    }

    public function test_update_page_success(): void
    {
        $page = FrontendPage::factory()->create();
        $updateData = [
            'type' => 'New type',
            'content' => 'New Content',
        ];

        $response = $this->putJson('/page/'.$page->id, $updateData);

        $response->assertStatus(200)
            ->assertJsonFragment(['message' => __('message.updated-successfully')]);

        $this->assertDatabaseHas('frontend_pages', array_merge(['id' => $page->id], $updateData));
    }

    public function test_update_page_not_found(): void
    {
        $response = $this->putJson('/page/9999');

        $response->assertStatus(400);
    }

    public function test_save_demo_page_success(): void
    {
        $response = $this->postJson('/page-settings', ['status' => 1]);

        $response->assertStatus(200)
            ->assertJsonFragment(['message' => __('message.data_updated_successfully')]);

        $this->assertDatabaseHas('demo_pages', ['status' => 1]);
    }

    public function test_save_demo_page_validation_error(): void
    {
        $response = $this->postJson('/page-settings', ['status' => '']);

        $response->assertStatus(412);
    }

    // =========================================================================
    // pageBySlug — returns page content or null
    // =========================================================================

    public function test_page_by_slug_returns_200_with_null_for_unknown_slug(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $response = $this->getJson('/page-content/nonexistent-slug-xyzzy');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
        // No page found → data is null
        $this->assertNull($response->json('data'));
    }

    public function test_page_by_slug_returns_page_when_exists(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $page = FrontendPage::create([
            'name' => 'Test Page',
            'slug' => 'test-page-'.uniqid(),
            'content' => '<p>Hello</p>',
            'publish' => 1,
            'type' => 'custom',
        ]);

        $response = $this->getJson('/page-content/'.$page->slug);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertNotNull($data);
        $this->assertSame($page->slug, $data['slug']);
        $this->assertSame('Test Page', $data['name']);
    }

    public function test_page_by_slug_falls_back_to_the_bare_name_when_page_has_no_own_meta(): void
    {
        Setting::find(1)->update(['company' => 'Acme Inc', 'favicon_title_client' => '']);
        CommonSettings::where('option_name', 'seo')->where('optional_field', 'general_description')->delete();
        // SeoTemplateFormatter is bound as a singleton (AppServiceProvider)
        // and caches Setting/CommonSettings at construction — forget it so
        // the values just set above are actually picked up when the
        // controller resolves it fresh for this request.
        $this->app->forgetInstance(SeoTemplateFormatter::class);

        $page = FrontendPage::create([
            'name' => 'Refund Policy',
            'slug' => 'refund-policy-'.uniqid(),
            'content' => '<p>...</p>',
            'publish' => 1,
            'type' => 'custom',
            'meta_title' => null,
            'meta_description' => null,
        ]);

        $response = $this->getJson('/page-content/'.$page->slug);

        $response->assertStatus(200);
        $this->assertSame('Refund Policy', $response->json('data.meta_title'));
        $this->assertSame('Learn more about Refund Policy at Acme Inc.', $response->json('data.meta_description'));
    }

    /** Sets the company + General SEO OG values, then makes the formatter singleton re-read them. */
    private function seoSettings(string $ogTitle, string $ogDescription): void
    {
        Setting::find(1)->update(['company' => 'Acme Inc', 'favicon_title_client' => '']);
        CommonSettings::where('option_name', 'seo')->whereIn('optional_field', ['general_description', 'general_og_title', 'general_og_description'])->delete();
        foreach (['general_og_title' => $ogTitle, 'general_og_description' => $ogDescription] as $field => $value) {
            CommonSettings::create(['option_name' => 'seo', 'optional_field' => $field, 'option_value' => $value]);
        }

        $this->app->forgetInstance(SeoTemplateFormatter::class);
    }

    /** @param  array<string, string|null>  $meta */
    private function publishedPage(array $meta): FrontendPage
    {
        return FrontendPage::create([
            'name' => 'Refund Policy',
            'slug' => 'refund-policy-'.uniqid(),
            'content' => '<p>...</p>',
            'publish' => 1,
            'type' => 'custom',
        ] + $meta);
    }

    public function test_page_by_slug_resolves_shortcodes_in_the_pages_own_meta(): void
    {
        $this->seoSettings('General OG', 'General OG desc');
        $page = $this->publishedPage([
            'meta_title' => '{name} | {company}',
            'meta_description' => 'About {name}',
            'og_title' => 'OG {name}',
            'og_description' => 'OG about {company}',
        ]);

        $data = $this->getJson('/page-content/'.$page->slug)->assertOk()->json('data');

        $this->assertSame('Refund Policy | Acme Inc', $data['meta_title']);
        $this->assertSame('About Refund Policy', $data['meta_description']);
        $this->assertSame('OG Refund Policy', $data['og_title']);
        $this->assertSame('OG about Acme Inc', $data['og_description']);
    }

    public function test_page_by_slug_og_falls_back_to_general_og_settings(): void
    {
        $this->seoSettings('General OG {company}', 'General OG desc');
        $page = $this->publishedPage(['meta_title' => 'Own title', 'meta_description' => 'Own desc', 'og_title' => null, 'og_description' => '']);

        $data = $this->getJson('/page-content/'.$page->slug)->assertOk()->json('data');

        $this->assertSame('General OG Acme Inc', $data['og_title']);
        $this->assertSame('General OG desc', $data['og_description']);
    }

    public function test_page_by_slug_og_falls_back_to_resolved_meta_when_no_general_og(): void
    {
        $this->seoSettings('', '');
        $page = $this->publishedPage(['meta_title' => '{name} title', 'meta_description' => null, 'og_title' => null, 'og_description' => null]);

        $data = $this->getJson('/page-content/'.$page->slug)->assertOk()->json('data');

        $this->assertSame('Refund Policy title', $data['og_title']);
        $this->assertSame('Learn more about Refund Policy at Acme Inc.', $data['og_description']);
    }

    public function test_page_by_slug_hides_unpublished_pages(): void
    {
        $page = $this->publishedPage(['meta_title' => 'x']);
        $page->update(['publish' => 0]);

        $this->assertNull($this->getJson('/page-content/'.$page->slug)->assertOk()->json('data'));
    }

    // =========================================================================
    // getPageSettings — GET /page-settings
    // =========================================================================

    public function test_get_demo_status_returns_200(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $response = $this->getJson('/page-settings');

        $response->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // Default page — where a client lands after login
    // =========================================================================

    private function pickDefaultPage(?int $pageId): void
    {
        $this->postJson('/page-settings', ['status' => 0, 'default_page_id' => $pageId])->assertOk();
    }

    public function test_default_content_page_lands_on_its_own_address(): void
    {
        $page = FrontendPage::factory()->create(['url' => '', 'type' => '', 'publish' => 1]);

        $this->pickDefaultPage($page->id);

        $this->assertSame(url('/pages/'.$page->slug), DefaultPage::landingUrl());
        $this->assertSame($page->id, $this->getJson('/page-settings')->json('data.default_page_id'));
    }

    public function test_default_page_follows_a_later_url_change(): void
    {
        $page = FrontendPage::factory()->create(['url' => url('/store'), 'type' => '']);
        $this->pickDefaultPage($page->id);

        $page->update(['url' => url('/my-orders')]);

        $this->assertSame(url('/my-orders'), DefaultPage::landingUrl());
    }

    public function test_hidden_or_deleted_default_page_falls_back_to_my_invoices(): void
    {
        $page = FrontendPage::factory()->create(['url' => '', 'type' => '', 'publish' => 1]);
        $this->pickDefaultPage($page->id);

        $page->update(['publish' => 0]);

        $this->assertSame(url('my-invoices'), DefaultPage::landingUrl());
        $this->assertNull($this->getJson('/page-settings')->json('data.default_page_id'));

        $page->delete();
        $this->assertSame(url('my-invoices'), DefaultPage::landingUrl());
    }

    public function test_page_settings_offer_every_page_a_client_can_open(): void
    {
        $open = FrontendPage::factory()->count(11)->create(['url' => '', 'type' => '', 'publish' => 1]);
        $hidden = FrontendPage::factory()->create(['url' => '', 'type' => '', 'publish' => 0]);

        $ids = array_column($this->getJson('/page-settings')->json('data.pages'), 'id');

        $this->assertEmpty($open->pluck('id')->diff($ids));
        $this->assertNotContains($hidden->id, $ids);
        $this->postJson('/page-settings', ['status' => 0, 'default_page_id' => $hidden->id])->assertStatus(412);
    }

    public function test_page_settings_save_when_the_default_page_row_is_missing(): void
    {
        DefaultPage::query()->delete();

        $this->pickDefaultPage(null);

        $this->assertSame(url('my-invoices'), DefaultPage::landingUrl());
    }

    // =========================================================================
    // getPriceDescription — direct call, unknown product → empty string
    // =========================================================================

    public function test_get_price_description_returns_empty_for_unknown_product(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $controller = new PageController;
        $result = $controller->getPriceDescription(999999);

        $this->assertSame('', $result);
    }

    public function test_get_price_description_for_known_product_returns_string(): void
    {
        $this->getLoggedInUser('admin');
        $this->withoutMiddleware();

        $product = Product::first() ?? Product::create(['name' => 'Test Product '.uniqid()]);

        $controller = new PageController;
        $result = $controller->getPriceDescription($product->id);

        $this->assertIsString($result);
    }

    /** Product with one active plan of $days days priced $price (null = no price row). */
    private function pricedProduct(array $product, int $days, ?float $price, ?int $agents = null, ?string $description = 'One Time'): Product
    {
        $product = Product::create($product + ['name' => 'Price '.uniqid()]);
        $plan = Plan::create(['name' => 'P'.uniqid(), 'product' => $product->id, 'days' => $days, 'status' => 1]);
        if ($price !== null) {
            PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'USD', 'add_price' => $price, 'renew_price' => $price, 'price_description' => $description]);
        }
        if ($agents !== null) {
            $plan->entitlements()->attach(\App\Services\EntitlementService::agents()->id, ['value' => (string) $agents]);
        }

        return $product;
    }

    private function priceDescription(Product $product, array $days = [365, 366]): string
    {
        return (new PageController)->getPriceDescription($product->id, $days);
    }

    public function test_get_price_description_for_an_active_product_uses_the_plans_own_text(): void
    {
        $this->assertSame('free', $this->priceDescription($this->pricedProduct(['status' => 1], 365, 0)));
        $this->assertSame('One Time', $this->priceDescription($this->pricedProduct(['status' => 1], 366, 10)));
        // Agents are a plan feature like any other: the price text doesn't mention them.
        $this->assertSame('per year', $this->priceDescription($this->pricedProduct(['status' => 1], 365, 10, agents: 5, description: 'per year')));
        $this->assertSame('per month', $this->priceDescription($this->pricedProduct(['status' => 1], 30, 10, description: 'per month'), [30, 31]));
    }

    public function test_get_price_description_for_an_inactive_product_uses_the_plans_own_text(): void
    {
        $this->assertSame('One Time', $this->priceDescription($this->pricedProduct(['status' => 0], 365, 10)));
        // No plan of the asked length: falls back to the first plan's text.
        $this->assertSame('Per Hour', $this->priceDescription($this->pricedProduct(['status' => 0], 30, 10, description: 'Per Hour')));
        $this->assertSame('', $this->priceDescription($this->pricedProduct(['status' => 0], 30, price: null)));
    }

    public function test_get_price_description_is_empty_for_contact_sales_or_no_matching_plan(): void
    {
        $this->assertSame('', $this->priceDescription($this->pricedProduct(['status' => 1, 'add_to_contact' => 1], 365, 10)));
        $this->assertSame('', $this->priceDescription($this->pricedProduct(['status' => 1], 30, 10)));
        $this->assertSame('', $this->priceDescription($this->pricedProduct(['status' => 1], 365, price: null)));
    }
}
