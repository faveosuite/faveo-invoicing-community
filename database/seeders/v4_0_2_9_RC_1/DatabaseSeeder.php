<?php

declare(strict_types=1);

namespace Database\Seeders\v4_0_2_9_RC_1;

use App\Http\Controllers\Common\PhpMailController;
use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicenseReport;
use App\Model\Mailjob\Condition;
use App\Model\Notify\NotifyChannel;
use App\Model\Notify\NotifyShortcode;
use App\Model\Notify\NotifyTemplate;
use App\Model\Notify\NotifyTemplateCategory;
use App\Model\Notify\NotifyTemplateDraft;
use App\Model\Notify\NotifyTemplateSet;
use App\Model\Order\Order;
use App\Model\Order\OrderEntitlement;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Entitlement;
use App\Model\Product\Grant;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\AgentCountService;
use App\Services\EmailCatalog;
use App\Services\EntitlementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->classifyPeriods(); // first: later steps ask a plan whether it is one-time or renews
        $this->packageRemoval();
        $this->fillEmptyNumberLimits();
        $this->seedAgentsEntitlements();
        $this->seedPlanAgentRows();
        $this->seedOrderAgentExtras();
        $this->seedCartAgentExtras();
        $this->seedUnpaidInvoiceAgentExtras();
        $this->seedUnlimitedAgentsAsEmpty();
        $this->seedUniquePluginLabels();
        $this->seedUnlimitedLicenseOverrides();
        $this->dropAgentColumns();
        $this->seedFixedCouponCurrency();
        $this->seedTrialPlans();
        $this->moveCloudTrialSettings(); // after seedTrialPlans: it reads cloud_free_plan first
        $this->stripExtrasFromInvoiceItemNames();
        $this->seedPluginFeatures();
        DB::transaction(fn () => $this->seedDateFeatures());
        $this->seedLicenseDateGrants();
        $this->seedGrantOwners();
        $this->seedSubscriptionDateGrants();
        $this->moveLicensePermissionsToProducts();
        $this->dropLicenseTypes();
        $this->moveTemplatesToNotify(); // before the catalog: it brings over admins' reply-to addresses
        $this->seedEmailCatalog();
        $this->seedInvoiceReminderTask();
        $this->seedReleaseFilesTask();
        $this->removeOldAutoRenewalReminderTask();
        $this->tidyLicenseLogs();
        $this->fillInstallationActivity(); // after the logs: it matches check-ins by their address
        $this->backfillBillingColumns(); // before moving auto-renewals: they need each subscription's period
        $this->moveLegacyAutoRenewals(); // after the templates: it sends auto-renewal emails
        $this->quantityOnlyForServices();
        $this->seedOrderListColumns();
        $this->seedInstallationListColumns();
        $this->seedProductListColumns();
        $this->tidyLicenseListColumns();
        $this->clearPlaceholderDefaultPage();
        $this->grantPlanFeaturesToUnlicensedOrders();
        $this->fillOrderFeatures(); // after every step that changes features
        $this->dropSubscriptionDateColumns(); // last: earlier steps read them
        $this->dropLicenseDateColumns();
    }

    /**
     * Orders without a license (services, old orders) that never got their plan's features: a plan
     * update used to reach licensed orders only. They get them now, as a new order would.
     */
    private function grantPlanFeaturesToUnlicensedOrders(): void
    {
        $subscriptions = Subscription::whereNotNull('plan_id')
            ->whereIn('order_id', Order::where('order_status', '!=', 'Terminated')
                ->whereNotIn('number', License::whereNotNull('license_order_number')->select('license_order_number'))
                ->select('id'))
            ->whereIn('plan_id', DB::table('plan_entitlements as pe')->join('entitlements as e', 'e.id', '=', 'pe.entitlement_id')
                ->where('e.type', '!=', 'date')->select('pe.plan_id'))
            ->whereNotIn('id', Grant::where('source', Grant::PLAN)->whereNotNull('subscription_id')->select('subscription_id'))
            ->get();

        foreach ($subscriptions as $subscription) {
            resolve(EntitlementService::class)->grant($subscription, (int) $subscription->plan_id);
        }
        $this->command?->info("Plan features given to {$subscriptions->count()} order(s) without a license");
    }

    /** "My Invoices" used to be saved as page 1, which is also a real page's id: save it as 0. */
    private function clearPlaceholderDefaultPage(): void
    {
        DB::table('default_pages')->where('page_id', 1)->where('page_url', 'like', '%/my-invoices')->update(['page_id' => 0]);
    }

    /** The order list's feature filter searches a saved copy of each order's features: build it once. */
    private function fillOrderFeatures(): void
    {
        // One transaction: a commit per order takes most of the time.
        $count = DB::transaction(fn (): int => resolve(\App\Services\OrderFeatures::class)->refreshAll());
        $this->command?->info("Saved the features of {$count} order(s) for the order list filter");
    }

    /**
     * The admin order list's columns, in the order the list shows them: Agents (from the key
     * digits), Order Status (always "Executed") and Installation Status give way to Kind, State,
     * Renewal and Installs. The set is rewritten in this order, so the saved column choices of the
     * old set are dropped: admins start from the new defaults. Runs once: skipped when Kind exists.
     */
    private function seedOrderListColumns(): void
    {
        if (DB::table('report_columns')->where('type', 'orders')->where('key', 'features')->exists()) {
            return;
        }

        $defaults = ['checkbox', 'number', 'client', 'product_name', 'kind', 'state', 'update_ends_at', 'renewal', 'installs', 'features', 'action'];
        $keys = ['checkbox', 'number', 'client', 'product_name', 'kind', 'state', 'update_ends_at', 'renewal', 'installs', 'features',
            'order_date', 'next_charge', 'gateway', 'version', 'license_mode', 'plan_name', 'group_name', 'email', 'mobile', 'country', 'action'];

        DB::transaction(function () use ($keys, $defaults): void {
            $old = DB::table('report_columns')->where('type', 'orders')->pluck('id');
            DB::table('users_link_reports')->whereIn('column_id', $old)->delete();
            DB::table('report_columns')->whereIn('id', $old)->delete();
            DB::table('report_columns')->insert(array_map(fn (string $key): array => [
                'key' => $key, 'label' => $key, 'type' => 'orders', 'default' => in_array($key, $defaults, true) ? '1' : '0',
                'created_at' => now(), 'updated_at' => now(),
            ], $keys));
        });
    }

    /** The installations list's columns, in the order it shows them. Safe to run again. */
    public function seedInstallationListColumns(): void
    {
        $this->saveListColumns('installations', ['installation_domain', 'product_title', 'order_number', 'client_email', 'version', 'last_check_in', 'activity'],
            ['installation_ip', 'license', 'installation_date'], 'actions');
    }

    /** Column choices for the products, plans, coupons, product groups and suspended users lists. Safe to run again. */
    public function seedProductListColumns(): void
    {
        $this->saveListColumns('products', ['select', 'name', 'image', 'group', 'kind', 'store'], ['product_sku', 'created_at']);
        $this->saveListColumns('plans', ['name', 'group', 'terms', 'currencies', 'warnings']);
        $this->saveListColumns('coupons', ['select', 'code', 'type', 'value', 'products', 'uses', 'expiry', 'state'], ['start', 'created_at']);
        $this->saveListColumns('product_groups', ['select', 'name', 'products_count', 'store'], ['created_at']);
        $this->saveListColumns('suspended_users', ['select', 'name', 'email', 'mobile', 'country', 'deleted_at'], ['created_at']);
    }

    /**
     * @param  list<string>  $shown
     * @param  list<string>  $hidden  offered, but off until the admin picks them
     */
    private function saveListColumns(string $type, array $shown, array $hidden = [], string $actions = 'action'): void
    {
        foreach ([...$shown, ...$hidden, $actions] as $key) {
            DB::table('report_columns')->updateOrInsert(['type' => $type, 'key' => $key], [
                'label' => $key, 'default' => in_array($key, $hidden, true) ? '0' : '1', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** The licenses list: the limit is part of Installations now, and mostly empty columns start hidden. Safe to run again. */
    public function tidyLicenseListColumns(): void
    {
        $columns = fn () => DB::table('report_columns')->where('type', 'licenses');
        DB::table('users_link_reports')->whereIn('column_id', $columns()->where('key', 'license_limit')->pluck('id'))->delete();
        $columns()->where('key', 'license_limit')->delete();
        $columns()->whereIn('key', ['license_domain', 'license_ip', 'license_date', 'call_backs_count'])->update(['default' => '0']);
    }

    /**
     * Buying more than 1 is only for services now: a licensed product's order makes one license and one
     * subscription whatever its quantity, so "3" was charged three times for one. Licensed products stop
     * offering it; more capacity is sold as extras (Agents). Safe to run again.
     */
    public function quantityOnlyForServices(): void
    {
        DB::table('products')->where('can_modify_quantity', 1)->where('issues_license', 1)->update(['can_modify_quantity' => 0]);
    }

    /**
     * Plugin features named alike (two products called "Adhoc Approval", free and Pro) look the same on
     * plans and to customers: every one after the first gets its product's SKU added.
     */
    public function seedUniquePluginLabels(): void
    {
        $plugins = Product::whereNotNull('unlocks_entitlement_id')->pluck('product_sku', 'unlocks_entitlement_id');
        foreach (Entitlement::where('category', 'Plugins')->orderBy('id')->get()->groupBy('label') as $label => $same) {
            foreach ($same->slice(1) as $item) {
                $sku = $plugins[$item->id] ?? null;
                if ($sku) {
                    $item->update(['label' => $label.' ('.$sku.')']);
                }
            }
        }
    }

    /**
     * A license that runs unlimited agents (code ending 0000) on a plan that now counts them, with no
     * admin override, is billed for the plan's count while the product gives unlimited (the plan's
     * Agents row changed after the sale). Record the unlimited the customer has as an override, so
     * billing matches the license and agents can't be sold to it. The license is never rewritten.
     */
    public function seedUnlimitedLicenseOverrides(): void
    {
        $agents = EntitlementService::agents();
        $service = resolve(EntitlementService::class);
        Order::where('order_status', '!=', 'Terminated')->whereNotNull('serial_key')->with('subscription')->chunkById(500, function ($orders) use ($agents, $service): void {
            foreach ($orders as $order) {
                if (substr((string) $order->serial_key, -4) !== '0000'
                    || EntitlementService::includedAgents(Plan::find((int) $order->subscription?->plan_id)) === null
                    || resolve(AgentCountService::class)->hasOverride($order)) {
                    continue;
                }
                $owner = License::where('license_order_number', (string) $order->number)->first() ?? $order->subscription;
                if ($owner !== null) {
                    $service->setOverride($owner, $agents, null, null);
                    $this->command?->warn("Order {$order->id}: license runs unlimited agents on a counted plan; recorded as an unlimited override");
                }
            }
        });
    }

    /** Unlimited agents were stored as -1 (plan grants and admin overrides); now, like any number, as empty. */
    public function seedUnlimitedAgentsAsEmpty(): void
    {
        Grant::where('code', EntitlementService::AGENTS)->where('value', '-1')->update(['value' => null, 'updated_at' => now()]);
    }

    public function packageRemoval(): void
    {
        $packages = [
            'darryldecode/cart',         // no Laravel 13 support; cart lives in App\Model\Cart\*
            'driftingly/rector-laravel', // Rector dropped as a dev tool
            'rector/rector',             // pulled in by driftingly/rector-laravel
            'webmozart/assert',          // only Rector used it
            'torann/geoip',              // replaced by App\Services\GeoLocation
            // never used by the app: no mail driver, Twig view or Html helper calls them
            'coconutcraig/laravel-postmark',
            'vemcogroup/laravel-sparkpost-driver',
            'symfony/google-mailer',
            'laravel/helpers',
            'spatie/laravel-html',
            'twig/cssinliner-extra',
            'twig/extra-bundle',
            'twig/twig',
            'symfony/twig-bundle',
            'symfony/twig-bridge',
            'symfony/framework-bundle',  // the rest came in with the packages above
            'symfony/dependency-injection',
            'symfony/config',
            'symfony/cache',
            'symfony/cache-contracts',
            'symfony/var-exporter',
            'psr/cache',
        ];

        $configs = [
            'shopping_cart.php', // belonged to darryldecode/cart
            'geoip.php',         // belonged to torann/geoip
            // left over from packages removed long ago; nothing reads them
            'breadcrumbs.php',
            'captcha.php',
            'chumper.datatable.php',
            'compile.php',
            'tracker.php',
            'visitortracker.php',
        ];

        foreach ($packages as $package) {

            $packagePath = base_path('vendor/'.$package);

            if (! File::exists($packagePath)) {
                continue;
            }

            File::deleteDirectory($packagePath);

            $authorPath = dirname($packagePath);

            if (
                File::exists($authorPath)
                && File::isDirectory($authorPath)
                && count(File::files($authorPath)) === 0
                && count(File::directories($authorPath)) === 0
            ) {
                File::deleteDirectory($authorPath);
            }
        }

        foreach ($configs as $config) {

            $configPath = config_path($config);

            if (File::exists($configPath)) {
                File::delete($configPath);
            }
        }

        // torann/geoip's 2016 GeoLite2 database: stale, and nothing reads it now. A fresh one is
        // downloaded to storage/app/geoip/ by geo:update-database once a MaxMind key is saved.
        File::delete(storage_path('app/geoip.mmdb'));

        // The key pair of the removed /serial endpoints: it was public in git, so it must not stay in use.
        File::delete([storage_path('app/private.key'), storage_path('app/public.key')]);
    }

    /**
     * An empty number on a plan now means unlimited; before, it meant the feature's default. Plans
     * saved that way get the default written in, so they keep their limit. Agents are left alone
     * (empty was already unlimited), and so is a feature without a default. Safe to run again.
     */
    public function fillEmptyNumberLimits(): void
    {
        $agents = Entitlement::where('code', EntitlementService::AGENTS)->value('id');
        foreach (Entitlement::where('type', 'number')->where('is_active', true)->whereNotNull('default_value')->where('default_value', '!=', '')
            ->when($agents !== null, fn ($q) => $q->whereKeyNot($agents))->get(['id', 'default_value']) as $item) {
            DB::table('plan_entitlements')->where('entitlement_id', $item->id)
                ->where(fn ($q) => $q->whereNull('value')->orWhere('value', ''))
                ->update(['value' => $item->default_value, 'updated_at' => now()]);
        }
    }

    /**
     * Agents are a built-in feature. Each per-agent plan whose agent count customers could change
     * (the product's old "can modify agents" box, or a cloud product) gets its per-agent price in
     * every currency it's sold in: plan price ÷ its agents (same for the renewal price, same
     * offer %), so customers pay exactly what they did. A plan's agent price is now what lets
     * customers change the count, so plans that had it fixed get none. Prices an admin already
     * set are left alone.
     */
    public function seedAgentsEntitlements(): void
    {
        // Runs once, before the agent columns are dropped: afterwards admins own these prices.
        if (! Schema::hasColumn('products', 'show_agent') || ! Schema::hasColumn('plan_prices', 'no_of_agents')) {
            return;
        }
        $agents = EntitlementService::agents();

        $rows = DB::table('plan_prices')
            ->join('plans', 'plans.id', '=', 'plan_prices.plan_id')
            ->join('products', 'products.id', '=', 'plans.product')
            ->where('products.show_agent', 1)
            ->where('plan_prices.no_of_agents', '>', 0)
            ->where(fn ($q) => Schema::hasColumn('products', 'can_modify_agent')
                ? $q->where('products.can_modify_agent', 1)->orWhereIn('products.id', cloudPopupProducts())
                : $q->whereIn('products.id', cloudPopupProducts()))
            ->get(['plan_prices.plan_id', 'plan_prices.currency', 'plan_prices.add_price', 'plan_prices.renew_price', 'plan_prices.offer_price', 'plan_prices.no_of_agents']);

        foreach ($rows->unique(fn (object $r): string => $r->plan_id.'|'.$r->currency) as $r) {
            $agents->prices()->firstOrCreate(
                ['plan_id' => $r->plan_id, 'currency' => $r->currency],
                [
                    'unit_price' => round((float) $r->add_price / (int) $r->no_of_agents, 4),
                    'renew_price' => round((float) $r->renew_price / (int) $r->no_of_agents, 4),
                    'offer_percent' => (float) $r->offer_price > 0 ? (float) $r->offer_price : null,
                ],
            );
        }
    }

    /**
     * Plans of products sold by agents get the Agents row with the count their price includes
     * (plan_prices.no_of_agents; 0 or none = unlimited). Rows already there with no value held the
     * count in no_of_agents too, so they get it the same way; "every agent paid" rows ('0') stay.
     */
    public function seedPlanAgentRows(): void
    {
        if (! Schema::hasColumn('products', 'show_agent') || ! Schema::hasColumn('plan_prices', 'no_of_agents')) {
            return;
        }
        $agentsId = EntitlementService::agents()->id;

        $plans = DB::table('plans')->join('products', 'products.id', '=', 'plans.product')->where('products.show_agent', 1)->pluck('plans.id');
        foreach ($plans as $planId) {
            $row = DB::table('plan_entitlements')->where('plan_id', $planId)->where('entitlement_id', $agentsId)->first();
            if ($row !== null && $row->value !== null && $row->value !== '') {
                continue;
            }
            $count = (int) DB::table('plan_prices')->where('plan_id', $planId)->max(DB::raw('CAST(no_of_agents AS UNSIGNED)'));
            $value = $count > 0 ? (string) $count : null;
            if ($row === null) {
                DB::table('plan_entitlements')->insert(['plan_id' => $planId, 'entitlement_id' => $agentsId, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('plan_entitlements')->where('id', $row->id)->update(['value' => $value, 'updated_at' => now()]);
            }
        }
    }

    /**
     * Live orders on a plan with a set agent count keep the count their last invoice charged for:
     * agents above the plan become an Agents extra, fewer than the plan a negative one, priced at
     * the plan's agent renewal price (else its share of the plan price) so renewals cost the same.
     * A license with unlimited agents (0000) gets an Agents override of unlimited. License codes
     * are never changed; orders whose license disagrees with the invoice are listed. Runs once,
     * while plan_prices.no_of_agents is still there.
     */
    public function seedOrderAgentExtras(): void
    {
        if (! Schema::hasColumn('plan_prices', 'no_of_agents')) {
            return;
        }
        $agents = EntitlementService::agents()->load('prices');
        $service = resolve(EntitlementService::class);
        $included = DB::table('plan_entitlements')->where('entitlement_id', $agents->id)->whereNotNull('value')->pluck('value', 'plan_id');
        $plans = Plan::whereIn('id', $included->keys())->get()->keyBy('id');

        Order::join('subscriptions', 'subscriptions.order_id', '=', 'orders.id')
            ->whereIn('subscriptions.plan_id', $included->keys())
            ->where('orders.order_status', '!=', 'Terminated')
            ->select('orders.*', 'subscriptions.plan_id as agents_plan_id')
            ->chunkById(200, fn ($orders) => DB::transaction(function () use ($orders, $agents, $service, $included, $plans): void {
                foreach ($orders as $order) {
                    $planId = (int) $order->getAttribute('agents_plan_id');
                    $plan = $plans->get($planId);
                    $planIncluded = (int) $included[$planId];
                    $total = DB::table('order_invoice_relations as r')
                        ->join('invoice_items as i', 'i.invoice_id', '=', 'r.invoice_id')
                        ->where('r.order_id', $order->id)->where('i.product_id', $order->product)
                        ->whereNotNull('i.agents')->where('i.agents', '!=', '')
                        ->orderByDesc('r.invoice_id')->orderByDesc('i.id')->value('i.agents');
                    if ($plan === null || $total === null) {
                        continue;
                    }
                    $total = (int) $total;
                    $digits = substr((string) $order->serial_key, -4);
                    if ($digits !== str_pad((string) $total, 4, '0', STR_PAD_LEFT)) {
                        $this->command?->warn("Order {$order->id}: invoice {$total} agents, license {$digits}");
                    }

                    if ($digits === '0000') {
                        $owner = License::where('license_order_number', (string) $order->number)->first() ?? Subscription::where('order_id', $order->id)->first();
                        $hasOverride = $owner !== null && Grant::where('code', EntitlementService::AGENTS)->where('source', Grant::ADMIN)
                            ->where($owner instanceof License ? 'license_id' : 'subscription_id', $owner->id)->exists();
                        if ($owner !== null && ! $hasOverride) {
                            $service->setOverride($owner, $agents, null, null); // null: unlimited
                        }
                    }

                    $diff = $total - $planIncluded;
                    if ($diff === 0 || $total === 0 || OrderEntitlement::where('order_id', $order->id)->where('entitlement_id', $agents->id)->exists()) {
                        continue;
                    }
                    $currency = (string) userCurrencyAndPrice($order->client, $plan)['currency'];
                    $planPrice = PlanPrice::where('plan_id', $plan->id)->where('currency', $currency)->first();
                    $share = $planPrice !== null && $planIncluded > 0 ? round((float) $planPrice->renew_price / $planIncluded, 4) : null;
                    $unitPrice = $agents->priceIn($currency, $plan, 'renewal') ?? $share;
                    if ($diff < 0 && $unitPrice !== null && $share !== null) {
                        $unitPrice = min($unitPrice, $share); // fewer agents never took off more than their share of the plan
                    }
                    if ($unitPrice === null) {
                        $this->command?->warn("Order {$order->id}: no agent price in {$currency}, its {$total} agents were not moved");

                        continue;
                    }
                    OrderEntitlement::create([
                        'order_id' => $order->id, 'entitlement_id' => $agents->id, 'quantity' => $diff,
                        'unit_price' => $unitPrice, 'currency' => $currency, 'period_id' => $plan->periodId(),
                    ]);
                }
            }), 'orders.id', 'id');
    }

    /** Cart lines with more agents than their plan includes keep the rest as an Agents extra. */
    public function seedCartAgentExtras(): void
    {
        if (! Schema::hasColumn('cart_items', 'agents')) {
            return;
        }
        $agentsId = (string) EntitlementService::agents()->id;
        $plans = [];

        foreach (DB::table('cart_items')->where('agents', '>', 0)->get(['id', 'plan_id', 'agents', 'extras']) as $line) {
            $plans[$line->plan_id] ??= EntitlementService::includedAgents(Plan::find((int) $line->plan_id));
            $extras = json_decode((string) $line->extras, true) ?: [];
            $included = $plans[$line->plan_id];
            if ($included === null || $line->agents <= $included || isset($extras[$agentsId])) {
                continue;
            }
            $extras[$agentsId] = $line->agents - $included;
            DB::table('cart_items')->where('id', $line->id)->update(['extras' => json_encode($extras)]);
        }
    }

    /**
     * The same for purchases not paid yet: the order made once they are paid takes its agents from the
     * plan and the line's extras, so without this the extra agents would be paid for and not delivered.
     */
    public function seedUnpaidInvoiceAgentExtras(): void
    {
        $agentsId = (string) EntitlementService::agents()->id;
        $plans = [];

        DB::table('invoice_items as i')->join('invoices as v', 'v.id', '=', 'i.invoice_id')
            ->whereNotIn('v.status', ['success', 'void'])->where('v.is_renewed', 0)->where('i.agents', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_invoice_relations as r')->whereColumn('r.invoice_id', 'v.id'))
            ->select('i.id', 'i.plan_id', 'i.agents', 'i.extras')
            ->chunkById(500, function ($lines) use ($agentsId, &$plans): void {
                foreach ($lines as $line) {
                    $plans[$line->plan_id] ??= EntitlementService::includedAgents(Plan::find((int) $line->plan_id));
                    $extras = json_decode((string) $line->extras, true) ?: [];
                    $included = $plans[$line->plan_id];
                    if ($included === null || (int) $line->agents <= $included || isset($extras[$agentsId])) {
                        continue;
                    }
                    $extras[$agentsId] = (int) $line->agents - $included;
                    DB::table('invoice_items')->where('id', $line->id)->update(['extras' => json_encode($extras)]);
                }
            }, 'i.id', 'id');
    }

    /** The agent columns the Agents feature replaces; read by the steps above first. */
    public function dropAgentColumns(): void
    {
        foreach (['products' => ['show_agent', 'can_modify_agent'], 'plan_prices' => ['no_of_agents'], 'cart_items' => ['agents']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn ($t) => $t->dropColumn($column));
                }
            }
        }
    }

    /**
     * Fixed Amount coupons (type 2) now carry the currency their amount is in. Ones made before
     * get the default currency — the one their amount was most likely written in.
     */
    public function seedFixedCouponCurrency(): void
    {
        DB::table('promotions')->where('type', 2)->whereNull('currency')
            ->update(['currency' => (string) DB::table('settings')->value('default_currency')]);
    }

    /**
     * Plans now say they are a free trial (plans.is_trial). Before, a trial was guessed from its 14
     * days or "free" in its name, which also caught "Freelancer". Marks the 14-day plans, every
     * cloud product's free plan, and plans named "free trial", as long as they cost nothing (a paid
     * 14-day plan is no trial). Only ever sets the flag, so a re-run changes nothing.
     */
    public function seedTrialPlans(): void
    {
        $cloudFreePlan = Schema::hasColumn('cloud_products', 'cloud_free_plan');
        Plan::where('is_trial', false)
            ->whereDoesntHave('planPrice', fn ($q) => $q->where('add_price', '>', 0))
            ->where(fn ($q) => $q->where('days', '14')
                ->when($cloudFreePlan, fn ($q) => $q->orWhereIn('id', DB::table('cloud_products')->whereNotNull('cloud_free_plan')->select('cloud_free_plan')))
                ->orWhereRaw("LOWER(name) REGEXP 'free[ -]?trial'"))
            ->update(['is_trial' => true]);
    }

    /**
     * The free trial is set on the pricing page now (the trial plan, on or off), for every product.
     * Cloud settings had their own copy: a free plan per cloud product, a trial switch per product
     * and one site-wide "free trial button". A trial switched off there is switched off on its plan,
     * the old 14-day term comes off trial plans (a trial has its own days), and the columns go.
     */
    public function moveCloudTrialSettings(): void
    {
        $trials = Plan::where('is_trial', true);
        if (Schema::hasColumn('status_settings', 'cloud_button') && ! (int) DB::table('status_settings')->value('cloud_button')) {
            $trials->clone()->whereIn('product', DB::table('cloud_products')->select('cloud_product'))->update(['status' => 0]);
        }
        if (Schema::hasColumn('cloud_products', 'trial_status')) {
            $trials->clone()->whereIn('product', DB::table('cloud_products')->where('trial_status', false)->select('cloud_product'))->update(['status' => 0]);
        }
        DB::table('plans_periods_relation')->whereIn('plan_id', $trials->clone()->select('id'))->delete();

        if (Schema::hasColumn('cloud_products', 'cloud_free_plan')) {
            Schema::table('cloud_products', function ($t): void {
                $t->dropForeign(['cloud_free_plan']);
                $t->dropColumn('cloud_free_plan');
            });
        }
        foreach (['cloud_products' => 'trial_status', 'status_settings' => 'cloud_button'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn ($t) => $t->dropColumn($column));
            }
        }
    }

    /**
     * Invoice lines used to carry their add-ons in the name ("Plan (+ Storage × 4, …)").
     * The add-ons are listed from the line's extras now, so keep just the product name.
     */
    public function stripExtrasFromInvoiceItemNames(): void
    {
        DB::table('invoice_items')->whereNotNull('extras')->where('product_name', 'like', '% (+ %')
            ->update(['product_name' => DB::raw("SUBSTRING_INDEX(product_name, ' (+ ', 1)")]);
    }

    /**
     * Plugins become features, so one rule decides access. Each plugin product gets the feature
     * that unlocks it; a product's bundled plugins become features its plans include; every
     * license without plan grants gets its plan's, keeping only the plugins it was linked to;
     * and a plugin link no plan explains (added by hand, or a license with no order here) becomes
     * a permanent admin grant. Every customer keeps exactly the plugins they had. Safe to run
     * again. Verify with `php artisan license:check-grants`.
     */
    public function seedPluginFeatures(): void
    {
        $this->seedPluginFeatureItems();
        $features = DB::table('products')->whereNotNull('unlocks_entitlement_id')->pluck('unlocks_entitlement_id', 'id');
        $codes = Entitlement::whereIn('id', $features)->pluck('code', 'id');

        // Bundled plugins → features every plan of the product includes.
        foreach (DB::table('product_plugin_group')->get(['product_id', 'plugin_id']) as $bundle) {
            if (isset($features[$bundle->plugin_id])) {
                DB::table('plan_entitlements')->insertOrIgnore(DB::table('plans')->where('product', $bundle->product_id)->pluck('id')
                    ->map(fn ($planId): array => ['plan_id' => $planId, 'entitlement_id' => $features[$bundle->plugin_id], 'value' => '1', 'created_at' => now(), 'updated_at' => now()])
                    ->all());
            }
        }

        // Licenses without plan grants get their plan's (one lookup per plan), minus plugins the
        // license was never linked to: nobody gains a plugin from the move. "Apply to existing
        // licenses" on the plan, or a plan change, gives them later, like linking used to.
        $service = resolve(EntitlementService::class);
        $planValues = [];
        DB::table('licenses as l')
            ->join('orders as o', 'o.number', '=', 'l.license_order_number')
            ->join('subscriptions as s', 's.order_id', '=', 'o.id')
            ->whereNotExists(fn ($q) => $q->from('grants')->whereColumn('grants.license_id', 'l.id')->where('grants.source', Grant::PLAN))
            ->select('l.id', 'l.product_id', 's.plan_id')
            ->chunkById(500, function ($rows) use ($service, &$planValues, $codes): void {
                $linked = $this->linkedCodes($rows->pluck('id')->all());
                $grants = [];
                foreach ($rows as $row) {
                    $planValues[$row->plan_id] ??= $service->forPlan((int) $row->plan_id);
                    $notLinked = array_diff($codes->all(), $linked[$row->id] ?? []);
                    foreach (array_diff_key($planValues[$row->plan_id], array_flip($notLinked)) as $code => $value) {
                        $grants[] = $this->grantRow((int) $row->id, (string) $code, Grant::PLAN, match (true) {
                            $value === null => null,
                            is_bool($value) => $value ? '1' : '0',
                            default => (string) $value,
                        });
                    }
                }
                foreach (array_chunk($grants, 1000) as $part) {
                    DB::table('grants')->insertOrIgnore($part);
                }
            }, 'l.id', 'id');

        // Plugin links the plan doesn't cover → permanent admin grant.
        DB::table('license_plugins')->select('license_id')->distinct()->orderBy('license_id')
            ->chunk(500, function ($rows): void {
                $ids = $rows->pluck('license_id')->all();
                $planOn = DB::table('grants')->whereIn('license_id', $ids)->where('source', Grant::PLAN)->where('value', '1')
                    ->get(['license_id', 'code'])->groupBy('license_id')->map(fn ($g) => $g->pluck('code')->all());
                // Already granted (by an earlier run, whatever its subscription): not added twice.
                $owned = DB::table('grants')->whereIn('license_id', $ids)->where('source', Grant::ADMIN)
                    ->get(['license_id', 'code'])->groupBy('license_id')->map(fn ($g) => $g->pluck('code')->all());
                $grants = [];
                foreach ($this->linkedCodes($ids) as $licenseId => $linkedCodes) {
                    foreach (array_diff($linkedCodes, $planOn[$licenseId] ?? [], $owned[$licenseId] ?? []) as $code) {
                        $grants[] = $this->grantRow((int) $licenseId, $code, Grant::ADMIN, '1');
                    }
                }
                foreach (array_chunk($grants, 1000) as $part) {
                    DB::table('grants')->insertOrIgnore($part);
                }
            });
    }

    /**
     * Updates and support become date features that every plan includes, with the rule that
     * gives today's dates: they used to run for the plan's days when the product's license type
     * had "Generate Updates/Support Expiry Date" on, and never end otherwise. Products limit
     * downloads by updates unless that setting was off. Runs once: an admin's later choices
     * aren't overwritten.
     */
    public function seedDateFeatures(): void
    {
        $permissionOf = ['updates' => 'generateUpdatesxpiryDate', 'support' => 'generateSupportExpiryDate'];
        $items = [];
        foreach (['updates' => 'Updates', 'support' => 'Support'] as $code => $label) {
            $items[$code] = Entitlement::firstOrCreate(['code' => $code], [
                'label' => $label, 'type' => 'date', 'category' => 'Dates', 'default_value' => null,
                'is_active' => true, 'sort' => (int) Entitlement::max('sort') + 1,
            ]);
        }
        if (! $items['updates']->wasRecentlyCreated) {
            return;
        }

        // All or nothing (the two features above included): it runs once, so a half-done run would never be finished.
        Product::orderBy('id')->each(function (Product $product) use ($items, $permissionOf): void {
            $permissions = $this->oldPermissions($product);
            DB::table('products')->where('id', $product->id)
                ->update(['downloads_limited_by' => $permissions['generateUpdatesxpiryDate'] ? 'updates' : null]);

            foreach (Plan::where('product', $product->id)->get() as $plan) {
                $days = (int) $plan->days;
                $followsTerm = $permissions['generateLicenseExpiryDate'] && $days > 0
                    && ! $plan->isOneTime();
                foreach ($items as $code => $item) {
                    $rule = match (true) {
                        ! $permissions[$permissionOf[$code]] || $days <= 0 => ['ends' => 'never'],
                        $followsTerm => ['ends' => 'subscription'],
                        default => ['ends' => 'custom', 'every' => $days, 'unit' => 'day'],
                    };
                    DB::table('plan_entitlements')->insertOrIgnore([
                        'plan_id' => $plan->id, 'entitlement_id' => $item->id, 'value' => json_encode($rule),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    /**
     * Every grant belongs to its license's order subscription (licenses from the old license
     * server without an order here keep none). Safe to run again.
     */
    public function seedGrantOwners(): void
    {
        DB::statement('
            UPDATE grants g
            JOIN licenses l ON l.id = g.license_id
            JOIN orders o ON o.number = l.license_order_number
            JOIN subscriptions s ON s.order_id = o.id
            SET g.subscription_id = s.id
            WHERE g.subscription_id IS NULL');
    }

    /**
     * Every order keeps its update/support dates as grants before the old subscription columns go:
     * those without a grant yet (no license, or a license that had none) get one on the subscription.
     * Safe to run again.
     */
    public function seedSubscriptionDateGrants(): void
    {
        foreach (['updates' => 'update_ends_at', 'support' => 'support_ends_at'] as $code => $column) { // the old subscription columns, dropped at the end of run()
            DB::statement("
                INSERT INTO grants (subscription_id, license_id, code, value, source, ends_at, created_at, updated_at)
                SELECT s.id, NULL, ?, NULL, ?, CASE WHEN s.{$column} IS NULL OR CAST(s.{$column} AS CHAR) LIKE '0000%' THEN NULL ELSE DATE(s.{$column}) END, NOW(), NOW()
                FROM subscriptions s
                JOIN orders o ON o.id = s.order_id
                WHERE NOT EXISTS (SELECT 1 FROM grants g WHERE g.subscription_id = s.id AND g.code = ? AND g.source = ?)", [$code, Grant::DATE, $code, Grant::DATE]);
        }
    }

    /**
     * License-type permissions go: "Can be Downloaded" and "Allow Downloads Before Updates
     * Expire" become the product's downloadable / keep_old_downloads; the expiry permissions are
     * already plan date rules (seedDateFeatures), and the license now ends with its plan period.
     * Plans whose licenses never expired but have a recurring period are listed, since their
     * licenses will now end each period. Runs after seedDateFeatures, which reads the same tables.
     */
    public function moveLicensePermissionsToProducts(): void
    {
        if (! Schema::hasTable('license_license_permissions')) {
            return;
        }

        Product::orderBy('id')->each(function (Product $product): void {
            $permissions = $this->oldPermissions($product);
            DB::table('products')->where('id', $product->id)->update([
                'downloadable' => $permissions['downloadPermission'],
                'keep_old_downloads' => $permissions['allowDownloadTillExpiry'],
            ]);

            if ($permissions['generateLicenseExpiryDate']) {
                return;
            }
            foreach (Plan::where('product', $product->id)->get() as $plan) {
                if ((int) $plan->days > 0 && ! $plan->isOneTime()) {
                    $this->command?->warn("Plan {$plan->id} ({$plan->name}) of {$product->name}: its licenses never expired; they now end with each {$plan->days}-day period.");
                }
            }
        });

        Schema::dropIfExists('license_license_permissions');
        Schema::dropIfExists('license_permissions');
    }

    /**
     * License types go: what they decided now lives on the product (Downloadable, the
     * downloads date, product_type "addon" for plugins). A product typed "plugin" that isn't
     * an add-on is listed, since only add-ons are kept from deploying now. Runs after
     * moveLicensePermissionsToProducts, which reads products.type.
     */
    public function dropLicenseTypes(): void
    {
        if (! Schema::hasColumn('products', 'type')) {
            return;
        }

        if (Schema::hasTable('license_types')) {
            // "No License" products (services) stop issuing licenses: their rights stay on the subscription.
            DB::table('products')->whereIn('type', DB::table('license_types')->whereRaw("LOWER(TRIM(name)) = 'no license'")->select('id'))
                ->update(['issues_license' => false]);

            $plugins = DB::table('products as p')->join('license_types as t', 't.id', '=', 'p.type')
                ->whereRaw("LOWER(TRIM(t.name)) = 'plugin'")->where(fn ($q) => $q->whereNull('p.product_type')->orWhere('p.product_type', '!=', 'addon'))
                ->get(['p.id', 'p.name']);
            foreach ($plugins as $product) {
                $this->command?->warn("Product {$product->id} ({$product->name}) had license type plugin but isn't an add-on: set its product type to add-on if it must not be deployed.");
            }
        }

        Schema::table('products', fn ($table) => $table->dropColumn('type'));
        Schema::dropIfExists('license_types');
    }

    /**
     * The product's old license-type permissions, read straight from the tables
     * moveLicensePermissionsToProducts() drops; all off once they are gone.
     *
     * @return array<string, bool>
     */
    private function oldPermissions(Product $product): array
    {
        $map = [
            'Generate Updates Expiry Date' => 'generateUpdatesxpiryDate',
            'Generate License Expiry Date' => 'generateLicenseExpiryDate',
            'Generate Support Expiry Date' => 'generateSupportExpiryDate',
            'Can be Downloaded' => 'downloadPermission',
            'Allow Downloads Before Updates Expire' => 'allowDownloadTillExpiry',
        ];
        $result = array_fill_keys(array_values($map), false);
        if (! Schema::hasTable('license_license_permissions')) {
            return $result;
        }

        $labels = DB::table('license_license_permissions as lp')
            ->join('license_permissions as p', 'p.id', '=', 'lp.license_permission_id')
            ->where('lp.license_type_id', $product->getRawOriginal('type'))
            ->pluck('p.permissions');
        foreach ($labels as $label) {
            if (isset($map[$label])) {
                $result[$map[$label]] = true;
            }
        }

        return $result;
    }

    /**
     * Each license's update and support dates become date grants (ends_at = the date, null =
     * never), before dropLicenseDateColumns() removes the columns. Safe to run again.
     */
    public function seedLicenseDateGrants(): void
    {
        if (! Schema::hasColumn('licenses', 'license_updates_date')) {
            return; // already moved
        }
        foreach (['updates' => 'license_updates_date', 'support' => 'license_support_date'] as $code => $column) {
            // The unique key includes subscription_id, which seedGrantOwners fills in later: once it
            // has, INSERT IGNORE alone no longer sees the old row, so a re-run checks explicitly.
            DB::statement("
                INSERT IGNORE INTO grants (license_id, code, value, source, ends_at, created_at, updated_at)
                SELECT l.id, ?, NULL, ?, CASE WHEN l.{$column} IS NULL OR CAST(l.{$column} AS CHAR) LIKE '0000%' THEN NULL ELSE DATE(l.{$column}) END, NOW(), NOW()
                FROM licenses l
                WHERE NOT EXISTS (SELECT 1 FROM grants g WHERE g.license_id = l.id AND g.code = ? AND g.source = ?)", [$code, Grant::DATE, $code, Grant::DATE]);
        }
    }

    /**
     * The plugin feature codes each license is linked to (license_plugins).
     *
     * @param  array<int, mixed>  $licenseIds
     * @return array<array-key, array<int, mixed>>
     */
    private function linkedCodes(array $licenseIds): array
    {
        return DB::table('license_plugins as lp')
            ->join('products as p', 'p.id', '=', 'lp.product_id')
            ->join('entitlements as e', 'e.id', '=', 'p.unlocks_entitlement_id')
            ->whereIn('lp.license_id', $licenseIds)
            ->get(['lp.license_id', 'e.code'])
            ->groupBy('license_id')
            ->map(fn ($links): array => $links->pluck('code')->unique()->values()->all())
            ->all();
    }

    /** @return array<string, mixed> */
    private function grantRow(int $licenseId, string $code, string $source, ?string $value): array
    {
        return ['license_id' => $licenseId, 'code' => $code, 'value' => $value, 'source' => $source, 'ends_at' => null, 'created_at' => now(), 'updated_at' => now()];
    }

    /** One on/off feature per plugin product (see EntitlementService::pluginFeature). */
    private function seedPluginFeatureItems(): void
    {
        Product::where(fn ($q) => $q->whereIn('id', DB::table('license_plugins')->select('product_id'))
            ->orWhereIn('id', DB::table('product_plugin_group')->select('plugin_id'))
            ->orWhere('product_type', 'addon'))
            ->orderBy('id')
            ->each(fn (Product $plugin) => EntitlementService::pluginFeature($plugin));
    }

    /**
     * Gives every renewing subscription the billing engine's period: paid through its current end
     * date (license end, else updates end), renewing on the day after it, collected manually until
     * auto-renewal is moved or turned on. One-time plans and closed orders are left alone. Only rows
     * without a period are touched, so it can run again.
     */
    public function backfillBillingColumns(): void
    {
        $grace = \App\Model\Common\StatusSetting::autoRenewalGraceDays();
        $today = \Carbon\CarbonImmutable::today();
        $plans = [];
        DB::table('subscriptions')
            ->join('orders', 'orders.id', '=', 'subscriptions.order_id')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->whereNull('subscriptions.current_period_end')
            ->where('subscriptions.is_deleted', 0) // the cloud site is gone: nothing to renew
            ->where('orders.order_status', '!=', 'Terminated')
            // The term end: ends_at, else its last date feature (seeded as grants by the steps before this one)
            ->whereRaw(Subscription::termEndSql().' is not null')
            ->select('subscriptions.id', 'subscriptions.plan_id', DB::raw(Subscription::termEndSql().' as term_end'))
            // By id, not by page: the rows done so far no longer match, so pages would skip every second batch
            ->chunkById(500, fn ($rows) => DB::transaction(function () use ($rows, $grace, $today, &$plans): void {
                foreach ($rows as $row) {
                    // Only plans that renew: a one-time plan's end date is its updates window, not a renewal.
                    $plans[$row->plan_id] ??= Plan::with('periods')->find((int) $row->plan_id);
                    if ($plans[$row->plan_id]?->renews() !== true) {
                        continue;
                    }
                    $end = \Carbon\CarbonImmutable::parse((string) $row->term_end)->startOfDay();
                    DB::table('subscriptions')->where('id', $row->id)->update([
                        'current_period_end' => $end->toDateString(),
                        'billing_anchor_day' => $end->addDay()->day,
                        'billing_status' => $end->addDays($grace)->lt($today) ? 'expired' : 'active',
                        'collection' => 'manual',
                    ]);
                }
            }), 'subscriptions.id', 'id');
    }

    /**
     * Stores what each period is, read for the last time from its old name and days: "One Time" is
     * bought once (its days are the updates window), under 4 weeks is a trial, the rest renew every
     * N months. Only periods still unclassified are touched, so it is safe to run again.
     */
    public function classifyPeriods(): void
    {
        foreach (\App\Model\Payment\Period::where('kind', \App\Model\Payment\Period::RECURRING)->whereNull('interval_months')->get() as $period) {
            $days = (int) $period->days;
            [$kind, $months] = match (true) {
                strcasecmp(trim($period->name), 'One Time') === 0 => [\App\Model\Payment\Period::ONE_TIME, null],
                $days < 28 => [\App\Model\Payment\Period::TRIAL, null],
                $days >= 360 => [\App\Model\Payment\Period::RECURRING, (int) round($days / 365) * 12],
                default => [\App\Model\Payment\Period::RECURRING, (int) round($days / 30)],
            };
            $period->update(['kind' => $kind, 'interval_months' => $months]);
        }
    }

    /**
     * The old auto-renewal engine is gone in this release: move its customers onto the new one (Stripe and Razorpay
     * calls, some customer emails), then drop its columns. Runs here, not in a migration, because the update runs
     * every migration before any seeder and the move needs the old columns. Safe to run again.
     */
    public function moveLegacyAutoRenewals(): void
    {
        $mover = resolve(\App\Billing\Migration\LegacyMover::class);
        $report = $mover->run();
        if ($report !== []) {
            Log::info('Moved legacy auto-renewals to the billing engine', ['orders' => $report]);
            $this->command?->table(['Order', 'Before', 'Result'], $report);
        }

        // One that could not be moved needs the old columns for its next try.
        if (($left = $mover->left()) > 0) {
            $this->command?->warn("{$left} auto-renewal(s) could not be moved. Fix the errors above, then run: php artisan billing:move-legacy");

            return;
        }

        // Outside the move: a run that stopped part-way (schema changes can't roll back)
        // still finishes the clean-up when run again.
        $this->dropLegacyAutoRenewalColumns();
    }

    /** The old auto-renewal's storage: the billing engine keeps what it needs on subscriptions and payment_methods. */
    public function dropLegacyAutoRenewalColumns(): void
    {
        // Each part only if it's still there: installs differ (some never had the index)
        if (Schema::hasIndex('subscriptions', 'subscriptions_subscribe_id_index')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->dropIndex('subscriptions_subscribe_id_index');
            });
        }
        $old = array_values(array_filter(['autoRenew_status', 'rzp_subscription', 'subscribe_id'], fn (string $c): bool => Schema::hasColumn('subscriptions', $c)));
        if ($old !== []) {
            Schema::table('subscriptions', function (Blueprint $table) use ($old) {
                $table->dropColumn($old);
            });
        }
        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('auto_renewals');
        Schema::enableForeignKeyConstraints();
        if (Schema::hasColumn('status_settings', 'stripe_auto_renewal_engine')) {
            Schema::table('status_settings', function (Blueprint $table) {
                $table->dropColumn(['stripe_auto_renewal_engine', 'razorpay_auto_renewal_engine']);
            });
        }
    }

    /**
     * Every email of the app (EmailCatalog): renamed ones keep the admin's edits under their new key,
     * retired ones go, and each one gets its draft and templates.
     */
    public function seedEmailCatalog(): void
    {
        foreach (EmailCatalog::RENAMED as $old => $new) {
            if (! NotifyTemplateDraft::where('template', $new)->exists()) {
                NotifyTemplateDraft::where('template', $old)->update(['template' => $new]);
            }
        }

        foreach (NotifyTemplateDraft::whereIn('template', [...EmailCatalog::RETIRED, ...array_keys(EmailCatalog::RENAMED)])->get() as $draft) {
            $draft->templates()->delete();
            $draft->shortcodes()->detach();
            $draft->delete();
        }

        // Replies always go to the company email (the visitor, for contact forms): no per-template reply-to.
        NotifyTemplate::whereNotNull('reply_to')->update(['reply_to' => null]);

        $this->refreshEmailDefaults();
    }

    /** Refresh defaults for the catalog while preserving customized template sets. */
    public function refreshEmailDefaults(): void
    {
        foreach (array_keys(EmailCatalog::EMAILS) as $key) {
            $this->seedCatalogEmail($key);
        }
    }

    /** The cron task that reminds customers of unpaid invoices, 3 and 7 days after they were made. */
    public function seedInvoiceReminderTask(): void
    {
        Condition::firstOrCreate(['job' => 'invoiceReminder'], [
            'command' => 'invoice:reminders', 'value' => 'daily', 'active' => true, 'days' => [3, 7],
        ]);
    }

    /** The cron task that deletes uploaded zips no version uses. Off until an admin turns it on. */
    public function seedReleaseFilesTask(): void
    {
        Condition::firstOrCreate(['job' => 'releaseFilesCleanup'], [
            'command' => 'release-files:cleanup', 'value' => 'daily', 'active' => false, 'days' => 1,
        ]);
    }

    /** Updates and support live in grants (date features); the subscription's copies go. */
    public function dropSubscriptionDateColumns(): void
    {
        $columns = array_values(array_filter(['update_ends_at', 'support_ends_at'], fn (string $c): bool => Schema::hasColumn('subscriptions', $c)));
        if ($columns !== []) {
            Schema::table('subscriptions', fn ($table) => $table->dropColumn($columns));
        }
    }

    /**
     * Updates and support live in grants on the license too: its date and "expiry email sent" columns
     * go, with the two notification texts nothing sent, and the license list's columns for them.
     */
    public function dropLicenseDateColumns(): void
    {
        $columns = array_values(array_filter(['license_updates_date', 'license_updates_email_date', 'license_support_date', 'license_support_email_date'],
            fn (string $c): bool => Schema::hasColumn('licenses', $c)));
        if ($columns !== []) {
            Schema::table('licenses', fn ($table) => $table->dropColumn($columns));
        }
        $texts = array_values(array_filter(['notification_updates_expired', 'notification_support_expired'], fn (string $c): bool => Schema::hasColumn('license_notifications', $c)));
        if ($texts !== []) {
            Schema::table('license_notifications', fn ($table) => $table->dropColumn($texts));
        }
        $columnIds = DB::table('report_columns')->where('type', 'licenses')->whereIn('key', ['license_updates_date', 'license_support_date'])->pluck('id');
        DB::table('users_link_reports')->whereIn('column_id', $columnIds)->delete(); // admins' saved column choices
        DB::table('report_columns')->whereIn('id', $columnIds)->delete();
    }

    /** The gateway-subscription reminder task: its email is retired; the billing engine sends renewal reminders itself. */
    public function removeOldAutoRenewalReminderTask(): void
    {
        Condition::where('job', 'subsExpirymail')->delete();
    }

    /**
     * License Logs replaced the four report pages and the callbacks page: two clean-up tasks have
     * nothing left to clean, check-ins saved with a full URL get the address form installations use,
     * and refusals saved as text get their reason. Safe to run again.
     */
    public function tidyLicenseLogs(): void
    {
        Condition::whereIn('job', ['licenseCrackReportsCleanup', 'licenseSystemReportsCleanup'])->delete();

        DB::table('license_callbacks')->where('callback_domain', 'like', 'http%://%')->distinct()->pluck('callback_domain')
            ->each(fn (string $url) => DB::table('license_callbacks')->where('callback_domain', $url)
                ->update(['callback_domain' => LicenseHelper::installationDomain($url)]));

        $reasons = [
            'License not found' => 'license_not_found',
            'Invalid license signature' => 'invalid_signature',
            'Installation does not exist or is inactive' => 'installation_not_found',
            'Product not found (ID: %' => 'product_not_found',
            'Host banned: %' => 'host_banned',
            'Maximum installations limit (%' => 'license_limit',
            'Installation on % belongs to another user' => 'domain_in_use',
            'Plugin license used on another customer%' => 'plugin_other_account',
        ];
        foreach (['invalid_ip', 'invalid_domain', 'domain_required', 'license_expired', 'license_suspended', 'license_cancelled'] as $reason) {
            $reasons[$reason] = $reason;
        }
        foreach ($reasons as $text => $reason) {
            DB::table('license_reports')->whereNull('reason')->whereNotNull('license_code')
                ->where('report_text', 'like', $text)->update(['reason' => $reason]);
        }

        // The facts those texts hold, moved to where new refusals keep them.
        LicenseReport::whereIn('reason', ['domain_in_use', 'license_limit', 'product_not_found'])->whereNull('details')->whereNull('domain')
            ->eachById(function (LicenseReport $report): void {
                $text = (string) $report->report_text;
                if (preg_match('/^Installation on (.+) \((.+)\) belongs/', $text, $found)) {
                    $report->update(['domain' => mb_substr($found[1], 0, 250), 'ip' => mb_substr($found[2], 0, 45)]);
                } elseif (preg_match('/^Maximum installations limit \((\d+)\)/', $text, $found)) {
                    $report->update(['details' => ['expected' => ['license_limit' => (int) $found[1]]]]);
                } elseif (preg_match('/^Product not found \(ID: (.+)\)/', $text, $found)) {
                    $report->update(['details' => ['sent' => ['product_id' => $found[1]]]]);
                }
            });
    }

    /**
     * Installations keep their own last check-in and version now: filled from the check-ins and the
     * installation history. The task that marked them inactive gives way to a setting, which keeps the
     * days of an admin who used it. Safe to run again.
     */
    public function fillInstallationActivity(): void
    {
        $task = Condition::where('job', 'installationLogs')->first();
        if ($task) {
            if ($task->active && is_numeric($task->days)) {
                DB::table('settings')->update(['installation_inactive_days' => max(2, min(365, (int) $task->days))]);
                Cache::forget(Installation::INACTIVE_DAYS);
            }
            $task->delete();
        }

        // The same address and IP first; then real domains whose server changed its IP.
        $this->fillActivityFromHistory(['installation_ip' => 'ip']);
        Installation::whereNull('last_check_in')->distinct()->pluck('installation_domain')
            ->filter(fn (?string $domain): bool => LicenseHelper::isPublicDomain($domain))
            ->chunk(1000)
            ->each(fn ($domains) => $this->fillActivityFromHistory([], array_values($domains->all())));
        $this->command?->info('Installations with a last check-in: '.Installation::whereNotNull('last_check_in')->count());
    }

    /**
     * @param  array<string, string>  $alsoMatch  installation column => check-in column, besides the license and address
     * @param  list<string>|null  $domains  only these addresses
     */
    private function fillActivityFromHistory(array $alsoMatch, ?array $domains = null): void
    {
        $checkIns = DB::table('license_callbacks')->where('callback_status', '1')
            ->selectRaw('license_code, product_id, callback_domain as domain, callback_ip as ip, callback_date_time as seen, NULL as version');
        // The history has one row per address, of the license's main product.
        $history = DB::table('installation_logs as g')->join('licenses as l', 'l.license_code', '=', 'g.license_code')
            ->selectRaw('g.license_code, l.product_id, g.installation_domain, g.installation_ip, g.installation_last_active_date, NULLIF(g.version_number, "")');
        $columns = ['license_code', 'product_id', 'domain', ...array_values($alsoMatch)];
        $seen = DB::query()->fromSub($checkIns->unionAll($history), 'h')
            ->when($domains !== null, fn ($query) => $query->whereIn('domain', $domains))
            ->groupBy($columns)
            ->select($columns)->selectRaw('MAX(seen) as seen, MAX(version) as version');

        DB::table('installations as i')
            ->joinSub($seen, 's', function ($join) use ($alsoMatch): void {
                $join->on('s.license_code', '=', 'i.license_code')->on('s.product_id', '=', 'i.product_id')->on('s.domain', '=', 'i.installation_domain');
                foreach ($alsoMatch as $ours => $theirs) {
                    $join->on('s.'.$theirs, '=', 'i.'.$ours);
                }
            })
            ->whereNull('i.last_check_in')
            ->update([
                'i.last_check_in' => DB::raw('s.seen'),
                'i.version' => DB::raw('COALESCE(NULLIF(i.version, ""), s.version)'),
            ]);
    }

    private function seedCatalogEmail(string $key): void
    {
        $email = EmailCatalog::EMAILS[$key];
        $draft = $this->seedTemplate($key, $email['group'], $email['subject'], $email['placeholders']);
        $draft->update(['audience' => $email['to']]);
        if ($draft->wasRecentlyCreated && in_array($key, EmailCatalog::OFF_BY_DEFAULT, true)) {
            $draft->update(['active' => false]);
        }
    }

    /**
     * Ships an email: its draft (the default text, which "reset to default" goes back to) and a
     * template made from it in every set that lacks one. Templates admins edited are left alone.
     * The default text is the message only (email_templates.php); the shared layout adds the rest.
     *
     * @param  list<string>  $placeholders
     */
    private function seedTemplate(string $template, string $category, string $subject, array $placeholders, ?string $html = null): NotifyTemplateDraft
    {
        $html = trim($html ?? self::defaultBody($template));
        $before = NotifyTemplateDraft::where('template', $template)->first(['subject', 'long_message']);
        $draft = NotifyTemplateDraft::updateOrCreate(['template' => $template], [
            'desc_lang_key' => 'message.template_desc_'.$template,
            'subject' => $subject,
            'long_message' => $html,
            'short_message' => '',
            'category_id' => $this->templateCategory($category)->id,
        ]);
        $this->linkShortcodes($draft, $placeholders);

        // Templates still holding the old default text were never edited: they get the new one.
        if ($before) {
            $defaults = $draft->templates()->where('subject', $before->subject)->where('content', $before->long_message)
                ->get(['id', 'subject', 'content'])
                ->filter(fn (NotifyTemplate $existing): bool => $existing->subject === $before->subject
                    && $existing->content === $before->long_message);

            $draft->templates()->whereKey($defaults->modelKeys())->update(['subject' => $subject, 'content' => $html]);
        }
        foreach (NotifyTemplateSet::all() as $set) {
            $set->templatesOfSet()->firstOrCreate(['template_id' => $draft->id], ['subject' => $subject, 'content' => $html]);
        }

        return $draft;
    }

    /**
     * Email templates move to the notify tables (channel, sets per language, drafts, shortcodes,
     * categories). Each old email type becomes a draft. The app's own emails get their new default
     * text (their layout changed), so an admin's old wording is not carried over; other types (a
     * plugin's) keep their text. The old tables stay, renamed to old_templates and
     * old_template_types, so that wording can still be looked up and copied. Done here rather than
     * in a migration because older seeders still write the old tables on fresh installs.
     */
    public function moveTemplatesToNotify(): void
    {
        $channel = NotifyChannel::firstOrCreate(['channel' => NotifyChannel::EMAIL], [
            'lang_key' => 'message.email', 'desc_lang_key' => 'message.notify_channel_email_desc', 'icon' => 'fas fa-envelope',
            'system_default' => true, 'template_types' => 'long', 'event_listener_class' => PhpMailController::class,
        ]);
        NotifyTemplateSet::firstOrCreate(['channel_id' => $channel->id, 'is_default' => true], [
            'name' => 'Default', 'active' => true, 'template_language' => 'en',
        ]);

        if (! Schema::hasTable('template_types')) {
            return;
        }

        $selected = Schema::hasColumn('template_types', 'selected_template_id');
        foreach (DB::table('template_types')->get() as $type) {
            // The template this type sent: its selection when that is of this type, else its first one.
            $old = DB::table('templates')->where('type', $type->id)
                ->orderByRaw('id = ? desc', [(int) ($selected ? $type->selected_template_id : 0)])->orderBy('id')->first();
            if (! $old) {
                continue; // a retired type with nothing to send
            }

            $key = EmailCatalog::RENAMED[$type->name] ?? $type->name;
            if (in_array($key, EmailCatalog::RETIRED, true)) {
                continue;
            }
            // Emails of the catalog get their new default text; any other type (a plugin's) keeps its old one.
            isset(EmailCatalog::EMAILS[$key])
                ? $this->seedCatalogEmail($key)
                : $this->seedTemplate($key, 'other', (string) $old->name, [], (string) $old->data);
        }

        foreach (['templates', 'template_types'] as $table) {
            Schema::hasTable($table) && ! Schema::hasTable('old_'.$table) && Schema::rename($table, 'old_'.$table);
        }
    }

    /** The shipped message of an email, or $fallback when it has none. */
    private static function defaultBody(string $template, string $fallback = ''): string
    {
        /** @var array<string, string>|null $bodies */
        static $bodies = null;
        $bodies ??= require __DIR__.'/email_templates.php';

        return $bodies[$template] ?? $fallback;
    }

    private function templateCategory(string $category): NotifyTemplateCategory
    {
        return NotifyTemplateCategory::firstOrCreate(['category' => $category], [
            'lang_key' => 'message.template_category_'.$category,
            'desc_lang_key' => 'message.template_category_'.$category.'_desc',
        ]);
    }

    /**
     * Links the draft to its placeholders: the listed ones plus every {{key}} its text uses.
     *
     * @param  list<string>  $listed
     */
    private function linkShortcodes(NotifyTemplateDraft $draft, array $listed): void
    {
        preg_match_all('/\{\{([\w-]+)\}\}/', $draft->subject.' '.$draft->long_message, $used);
        // Notifier fills these in every email (see Notifier::commonValues), so every list shows them.
        $common = ['greeting', 'name', 'username', 'app_name', 'website_url', 'contact_url', 'company_email'];
        $ids = collect([...$listed, ...$used[1], ...$common])->unique()->map(fn (string $key): int => NotifyShortcode::firstOrCreate(
            ['key_name' => $key],
            ['shortcode' => '{{'.$key.'}}', 'desc_lang_key' => 'message.shortcode_'.$key]
        )->id);

        $draft->shortcodes()->sync($ids->all());
    }
}
