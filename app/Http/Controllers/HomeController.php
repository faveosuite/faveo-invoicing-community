<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Common\CronController;
use App\Http\Controllers\Front\StoreController;
use App\Http\Controllers\Order\RenewController;
use App\Http\Controllers\Product\ProductController;
use App\Http\Requests\ProductRenewalRequest;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Services\LicenseService;
use App\Model\Common\Country;
use App\Model\Common\Setting;
use App\Model\Configure\PluginCompatibleWithProducts;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Payment\PlanPrice;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\Services\AgentCountService;
use App\Services\BillingInfoToken;
use App\Services\EntitlementService;
use App\User;
use DB;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Logger;
use Symfony\Component\HttpFoundation\Response;
use Validator;

class HomeController extends BaseHomeController
{
    public function downloadForFaveo(Request $request): Response|JsonResponse|RedirectResponse
    {
        // serial_key is stored encrypted, so compare the decrypted value rather than in SQL.
        $order = Order::where('number', $request->input('order_number'))
            ->with('subscription')
            ->first();

        if (! $order || $order->serial_key !== License::currentCode((string) $request->input('serial_key'))) {
            return errorResponse(__('message.invalid_credentials'));
        }

        // The same rules as every other download (cloud, terminated, not downloadable, no subscription).
        $owner = User::find($order->client);
        $allowed = $owner instanceof User ? Gate::forUser($owner)->inspect('download', $order) : null;
        if (! $allowed?->allowed()) {
            return errorResponse($allowed?->message() ?: __('message.no_permission_for_action'));
        }

        // This always sends the newest release, so it also needs the updates period running.
        $downloadsEnd = resolve(EntitlementService::class)->downloadsEndAt($order);
        if ($downloadsEnd && now()->gt($downloadsEnd) && ! $order->subscription?->inAutoRenewalGrace()) {
            return errorResponse(__('message.renew_subscription_download'));
        }

        return resolve(ProductController::class)->adminDownload(
            $order->product,
            $request->input('release', 'official'),
            $order
        );
    }

    public function latestVersion(Request $request, Product $product): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'title' => 'required',
        ],
            [
                'title.required' => __('validation.extend_product.title_required'),
            ]);
        if ($v->fails()) {
            $error = $v->errors();

            return response()->json(compact('error'));
        }

        try {
            $title = $request->has('id') ? $request->input('title') : $this->changeProductName($request->input('title'));

            $id = $request->input('id');

            $product = ($id) ?
                $product->where('id', $id)->select('id')->first() :
                $product->whereRaw('LOWER(`name`) LIKE ? ', strtolower($this->mapOldBoys($title)))->orWhere('id', $id)->select('id')->first();

            if ($request->has('version')) {
                $message = $product ? ['version' => $this->versionsNewerThanRequested($request, $product)] : ['error' => 'product_not_found'];
            } elseif ($product) {
                // For older clients in which version is not sent as parameter
                // $product = $product->where('name', $title)->first();
                $productId = $product->id;
                $productUpload = ProductUpload::where('product_id', $productId)->where('is_restricted', 1)->orderBy('id', 'asc')->first();
                $message = $productUpload ? ['version' => str_replace('v', '', $productUpload->version)] : ['error' => 'version_not_found'];
            } else {
                $message = ['error' => 'product_not_found'];
            }
        } catch (Exception $exception) {
            Logger::exception($exception);
            $message = ['error' => __('message.sorry_something_wrong')];
        }

        return response()->json($message);
    }

    public function isNewVersionAvailable(Request $request, Product $product): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'title' => 'required',
        ], [
            'title.required' => __('validation.extend_product.title_required'),
        ]);
        if ($v->fails()) {
            $error = $v->errors();

            return response()->json(compact('error'));
        }

        try {
            $title = $request->has('id') ? $request->input('title') : $this->changeProductName($request->input('title'));

            $id = $request->input('id');

            $product = ($id) ?
                $product->where('id', $id)->select('id')->first() :
                $product->whereRaw('LOWER(`name`) LIKE ? ', strtolower($this->mapOldBoys($title)))->orWhere('id', $id)->select('id')->first();

            if (! $product instanceof Product) {
                throw new Exception('Product not found');
            }

            /**
             * PLEASE NOTE (documenting updates in the logic change).
             *
             * This API logic has been updated considering
             * - We will maintain security patch releases for older version too that is if the current latest
             *   release series is v5.X and we have found the security issues than the security patch will be
             *   made for older versions too for version like v4.8 and v4.9
             * - We will iterate the products version in descending order of their record id as for vX.Y series
             *   vX.Y.Z+1 will always be stored after vX.Y.Z record hence for vX.Y latest version will always
             *   greater id than the older version of vX.Y
             * - When we are iterating over version once we found the first greater version then the current given
             *   version we will consider the new version is available.
             *
             * This methods gets all the version records version records to iterate in reverse order of their creation
             * to compares all these version with current version and if it finds a first greater version than current
             * version then it updates returns "updates available" else "no updates available".
             */
            $releases = $this->requestedReleases($request);

            $allVersions = ProductUpload::where('product_id', $product->id)->where('is_private', '!=', 1)
                ->whereIn('release_type', $releases)
                ->orderBy('id', 'desc')->pluck('version')->toArray();
            $currenctVersion = $this->getPHPCompatibleVersionString($request->version);
            // `versions`: released helpdesks hand it to their mobile app's update popup, newest first.
            $message = ['status' => '', 'message' => 'no-new-version-available', 'versions' => $allVersions];
            foreach ($allVersions as $version) {
                if (version_compare($this->getPHPCompatibleVersionString($version), $currenctVersion) === 1) {
                    $message = ['status' => 'true', 'message' => 'new-version-available', 'versions' => $allVersions];
                    break;
                }
            }
        } catch (Exception $exception) {
            Logger::exception($exception);
            $message = ['error' => __('message.sorry_something_wrong')];
        }

        return response()->json($message);
    }

    /**
     * PLEASE NOTE (documenting updates in the logic change).
     *
     * This API logic has been updated considering
     * - We will maintain security patch releases for older version too that is if the current latest
     *   release series is v5.X and we have found the security issues than the security patch will be
     *   made for older versions too for version like v4.8 and v4.9
     * - We take all version records including new released version which may have happened for security patch
     *   updates for older version as explained above so we have to ensure that we consider updates available only
     *   after comparing the version. Meaning if record is for v4.8.2 and v5.0.0 is already released then for the
     *   clients using v5.0.0 no update should be available so we are filtering it using PHP's version_compare
     *   method.
     *
     * This methods gets all the version records and compares all these version with current version and returns
     * details of only those versions which are greater than current version else empty version details.
     *
     * @return list<array<string, mixed>>
     */
    private function versionsNewerThanRequested(Request $request, Product $product): array
    {
        $currenctVersion = $this->getPHPCompatibleVersionString($request->version);
        $releases = $this->requestedReleases($request);

        $inBetweenVersions = ProductUpload::where([['product_id', $product->id]])->select('version', 'description', 'created_at', 'is_restricted', 'is_private', 'dependencies')
            ->whereIn('release_type', $releases)
            ->get()->filter(fn ($newVersion): bool => version_compare($this->getPHPCompatibleVersionString($newVersion->version), $currenctVersion) === 1)->sortBy('version', SORT_NATURAL)->toArray();

        return array_values($inBetweenVersions);
    }

    /**
     * Release types the update check should consider. release_type is sent from
     * Faveo v9.3.0.RC.1; older Faveo only sends is_pre_release.
     *
     * @return list<string>
     */
    private function requestedReleases(Request $request): array
    {
        $releases = ProductUpload::releasesForChannel($request->input('release_type'));

        return $request->input('is_pre_release') && $releases === ['official']
            ? ProductUpload::releasesForChannel('pre_release')
            : $releases;
    }

    /**
     * removes "v", "_" and "v." from the version string and returns PHP compatible version strings
     * so the version can be used by PHP's version_compare() method.
     *
     * "v_1_0_0" => "1.0.0"
     * "v1.0.0"  => "1.0.0"
     *
     * @param  string  $version  Namespace(seeder folders) or Semantic(app version tag) version strings
     * @return string PHP compatible converted version string
     *
     * @author  Manish Verma <manish.verma@ladybirdweb.com>
     */
    private function getPHPCompatibleVersionString(?string $version = null): string
    {
        $version = $version ?? '';

        return (string) preg_replace('#v\.|v#', '', str_replace('_', '.', $version));
    }

    public function renewurl(ProductRenewalRequest $request): string|JsonResponse
    {
        try {
            $licenseCode = Installation::where('installation_path', 'like', '%'.$request->input('domain').'%')->value('license_code');
            $orderNumber = License::where('license_code', $licenseCode)->value('license_order_number');
            $orderId = Order::where('number', $orderNumber)->value('id');
            $subscription = Subscription::where('order_id', $orderId)->first();
            if (! $subscription instanceof Subscription) {
                throw new Exception('Subscription not found');
            }

            $basecron = new CronController;
            $order = $basecron->getOrderById($subscription->order_id);
            if (! $order instanceof Order) {
                throw new Exception('Order not found');
            }

            $oldinvoice = $basecron->getInvoiceByOrderId($subscription->order_id);
            if (! $oldinvoice instanceof Invoice) {
                throw new Exception('Invoice not found');
            }

            $item = $basecron->getInvoiceItemByInvoiceId($oldinvoice->id);
            if (! $item instanceof InvoiceItem) {
                throw new Exception('Invoice item not found');
            }

            $product_details = Product::where('id', $item->product_id)->first();
            if (! $product_details instanceof Product) {
                throw new Exception('Product details not found');
            }

            $oldcurrency = (string) $oldinvoice->currency;

            // The order's own plan, priced the same way as every other renewal.
            $planid = (int) ($subscription->plan_id ?: Plan::where('product', $product_details->id)->value('id'));
            $planPrice = PlanPrice::where('plan_id', $planid)->where('currency', $oldcurrency)->first();
            if (! $planPrice instanceof PlanPrice) {
                throw new Exception('Plan not found');
            }

            $user = User::where('id', $subscription->user_id)->first();
            if (! $user instanceof User) {
                throw new Exception('User not found');
            }

            // Clicked again before paying: the unpaid invoice is already on the page this opens.
            DB::transaction(function () use ($subscription, $order, $planPrice, $product_details, $user, $planid, $oldcurrency): void {
                Subscription::whereKey($subscription->id)->lockForUpdate()->first();
                if ($order->latestUnpaidInvoice() instanceof Invoice) {
                    return;
                }

                $renewController = new RenewController;
                $cost = $renewController->renewalCost($order->id, $planPrice);
                $invoiceItems = $renewController->generateInvoice($product_details, $user, $order->id, $planid, $cost, '', resolve(AgentCountService::class)->total($order), $oldcurrency);
                if (! $invoiceItems instanceof InvoiceItem) {
                    throw new Exception('Renewal failed');
                }
            });

            return url('my-invoices');
        } catch (Exception $exception) {
            $message = ['error' => $exception->getMessage()];

            return response()->json($message);
        }
    }

    private function changeProductName(string $title): string
    {
        return match ($title) {
            'Test HelpDesk Company' => 'Test HelpDesk Enterprise',
            'Test HelpDesk Enterprise' => 'Test HelpDesk Enterprise Pro',
            'Test HelpDesk Company (Recurring)' => 'Test HelpDesk Enterprise (Recurring)',
            'Test ServiceDesk Company' => 'Test ServiceDesk Enterprise',
            'Test ServiceDesk Enterprise' => 'Test ServiceDesk Enterprise Pro',
            'Test ServiceDesk Company (Recurring)' => 'Test ServiceDesk Enterprise (Recurring)',

            'HelpDesk Company' => 'HelpDesk Enterprise',
            'HelpDesk Enterprise' => 'HelpDesk Enterprise Pro',
            'HelpDesk Company (Recurring)' => 'HelpDesk Enterprise (Recurring)',
            'ServiceDesk Company' => 'ServiceDesk Enterprise',
            'ServiceDesk Enterprise' => 'ServiceDesk Enterprise Pro',
            'ServiceDesk Company (Recurring)' => 'ServiceDesk Enterprise (Recurring)',
            default => $title
        };
    }

    /**
     * The editor saves our own images and links without the domain ("/storage/images/…"), which another
     * site would look for on itself. Puts this site's address in front; full URLs are left alone.
     */
    private function withFullLinks(?string $html): ?string
    {
        $origin = preg_replace('#^(https?://[^/]+).*$#i', '$1', url('/'));

        return $html === null ? null : preg_replace('#(\s(?:src|href)=["\'])/(?!/)#i', '${1}'.$origin.'/', $html);
    }

    /**
     * Public pricing feed for the marketing (WordPress) site, which fetches it about once an hour and then shows
     * each visitor the store's pricing in their currency. It used to take the visitor's IP, but the site calls from
     * its own server, so every visitor got the same currency. Now it is built from the store itself
     * (StoreController::storeCatalog) for every currency, so the site lists the same products, order, plans and
     * terms as /store/{group}, plus the country → currency map (the rule getCurrencyForClient() applies) so the
     * site picks the visitor's currency without calling back.
     * The response shape is consumed as-is by that site, so it is deliberately not wrapped in successResponse().
     */
    public function getPricingData(StoreController $store): JsonResponse
    {
        try {
            $default = (string) Setting::value('default_currency');
            if ($default === '') {
                throw new Exception('Pricing feed: no default currency is set.');
            }

            // Same rule as getCurrencyForClient(): the country's own currency when it is active, else the default.
            $countryCurrency = Country::whereHas('currency', fn ($query) => $query->where('status', 1))->with('currency')->get()
                ->mapWithKeys(fn (Country $country): array => [$country->country_code_char2 => $country->currency->code])
                ->filter();
            $currencies = collect([$default])->merge($countryCurrency->values())->unique()->values();

            $priced = collect([$default]);
            $groups = [];
            foreach (ProductGroup::where('hidden', '0')->orderBy('id')->get(['id', 'name', 'headline', 'tagline', 'status']) as $group) {
                $entry = $this->pricingGroup($store, $group, $currencies);
                if ($entry !== null) {
                    $groups[] = $entry;
                    $priced->push(...array_keys($entry['prices']));
                }
            }
            $priced = $priced->unique()->values();

            return response()->json([
                'generated_at' => now()->toIso8601String(),
                // Order links go here: {store_url}/pricing?id=…&plan=… adds to the cart, {store_url}/store/{group} is the store.
                'store_url' => url('/'),
                // The store card's wording, in billing's language, so the site says exactly what /store says.
                'labels' => [
                    'custom_pricing' => __('message.custom_pricing'),
                    'free' => __('message.free'),
                    'monthly' => __('message.monthly'),
                    'yearly' => __('message.yearly'),
                    'select_plan' => __('message.select_plan'),
                ],
                'default_currency' => $default,
                'currencies' => (object) $priced->mapWithKeys(fn (string $currency): array => [$currency => $store->getCurrencySymbol($currency)])->all(),
                // Only countries whose own currency is priced; every other visitor gets the default currency.
                'countries' => (object) $countryCurrency->filter(fn (string $currency): bool => $currency !== $default && $priced->contains($currency))->all(),
                'groups' => $groups,
            ]);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return response()->json(['error' => __('message.sorry_something_wrong')], 500);
        }
    }

    /**
     * One store group in the pricing feed, with its prices in each currency it is sold in; null when it is sold in none.
     *
     * @param  Collection<int, non-empty-string>  $currencies
     * @return array{id: int, name: string|null, heading: string|null, tagline: string|null, switcher: bool, products: list<array<string, mixed>>, prices: non-empty-array<non-empty-string, array<mixed>>, terms: array<string, array<string, mixed>>}|null
     */
    private function pricingGroup(StoreController $store, ProductGroup $group, Collection $currencies): ?array
    {
        $products = [];
        $prices = [];
        $terms = [];
        foreach ($currencies as $currency) {
            $catalog = $store->storeCatalog($group->id, $currency);
            if ($catalog['products']->isEmpty()) {
                continue;
            }
            foreach ($catalog['products'] as $card) {
                // A product's text is the same in every currency, so it is sent once.
                $products[$card['id']] ??= [
                    ...Arr::only($card, ['id', 'name', 'short_description', 'description', 'highlighted', 'is_cloud', 'button']),
                    'short_description' => $this->withFullLinks($card['short_description']),
                    'description' => $this->withFullLinks($card['description']),
                ];
            }
            $prices[$currency] = $catalog['products']->map(fn (array $card): array => Arr::only($card, ['id', 'plans', 'fallback_plan_id', 'trial_days']))->all();
            $terms[$currency] = Arr::only($catalog, ['terms', 'default_term', 'term_savings']);
        }

        if ($prices === []) {
            return null;
        }

        return [
            'id' => $group->id,
            'name' => $group->name,
            'heading' => $group->headline ?: $group->name,
            'tagline' => $group->tagline,
            'switcher' => (bool) $group->status,
            'products' => array_values($products),
            'prices' => $prices,
            'terms' => $terms,
        ];
    }

    /**
     * GET /api/billingInfo — the helpdesk's Settings > Subscription page. The caller must prove it holds the
     * order's license: an order number alone is guessable and leaked the client's email to anyone, so it gets
     * the same empty answer as an unknown order. Either proof works: `order` + `license_code` gets the email;
     * the token /api/getOrder gives for a license (sent as `order`) gets everything.
     */
    public function getDetailedBillingInfo(Request $request): JsonResponse
    {
        $sent = (string) $request->input('order');
        $licensed = BillingInfoToken::orderNumber($sent);
        $order = Order::where('number', $licensed ?? $sent)->first();
        $user = $licensed === null
            ? $this->licenseHolder($sent, $order, (string) $request->input('license_code', ''))
            : User::find($order?->client);

        if (! $user instanceof User || ! $user->email) {
            return response()->json([]);
        }

        return response()->json([
            'billing_client_email' => $user->email, // first: older helpdesks store only the first value
            ...($licensed !== null && $order instanceof Order ? $this->subscriptionDetails($order, $user) : []),
        ]);
    }

    /** The customer of an order, when the license code sent with its number really is that order's. */
    private function licenseHolder(string $orderNumber, ?Order $order, string $licenseCode): ?User
    {
        if ($orderNumber === '' || $licenseCode === '') {
            return null;
        }
        $code = License::currentCode($licenseCode);

        // orders.serial_key is stored encrypted, so compare the decrypted value rather than in SQL.
        if ($order instanceof Order && hash_equals((string) $order->serial_key, $code)) {
            return User::find($order->client);
        }

        $holder = License::where('license_order_number', $orderNumber)->where('license_code', $code)->value('user_id');

        return User::where('id', $holder)->first();
    }

    /**
     * Empty text, not null, for what doesn't apply: helpdesks skip a null and would keep showing the old value.
     *
     * @return array<string, string>
     */
    private function subscriptionDetails(Order $order, User $user): array
    {
        $subscription = $order->subscription;
        $plan = $subscription?->plan;
        $license = License::where('license_order_number', $order->number)->first();
        $status = $license instanceof License ? EntitlementService::status($license) : 'active';
        $ends = $subscription?->termEndsAt();
        $stopped = $order->order_status === 'Terminated' || $subscription?->is_deleted || in_array($status, ['suspended', 'cancelled'], true);

        return [
            'company' => (string) $user->company,
            'plan_name' => (string) $plan?->name,
            'billing_cycle' => (string) $plan?->periods->first()?->name,
            'subscription_status' => match (true) {
                $stopped => 'inactive',
                $status === 'expired' || $ends?->isPast() => 'expired',
                default => 'active',
            },
            'start_date' => (string) $order->created_at?->toDateTimeString(),
            // The helpdesk reads a future date as "active", so a stopped subscription sends none.
            'next_billing_date' => $stopped ? '' : (string) $ends?->toDateTimeString(),
            'order_url' => url('my-order/'.$order->id),
        ];
    }

    public function getDetailsForAClient(Request $request, LicenseService $licenseService): string
    {
        $product_id = (int) $request->input('product_id');

        // Faveo versions before paid plugins don't send with_compatible: they get the old answer
        // unchanged, as they can't ask for a licence code (9.4.0.4 – 9.4.3.1 list these rows).
        $pluginLicenses = $request->boolean('with_compatible')
            ? $this->bundledAndCompatiblePlugins($request, $licenseService, $product_id)
            : $licenseService->getPluginLicenses($this->licensesOfClient($request, $product_id));

        $updatedProducts = [];
        foreach ($pluginLicenses as $real) {
            $dependency = DB::table('product_uploads')
                ->where('product_id', $real['product_id'])
                ->where('version', $real['latest_version'])
                ->latest()
                ->value('dependencies');

            $real['version'] = $real['latest_version'];
            $real['dependency'] = $dependency ?? null;

            $updatedProducts[] = $real;
        }

        $res = json_encode($updatedProducts);

        return $res !== false ? $res : '';
    }

    /**
     * /api/pluginInfo for Faveo with paid plugins (sends with_compatible).
     *
     * @return array<mixed>
     */
    private function bundledAndCompatiblePlugins(Request $request, LicenseService $licenseService, int $product_id): array
    {
        // Bundled: the add-ons the client's own licence unlocks through its features,
        // with their licence code, so the client installs them directly.
        $bundled = array_map(
            fn (array $plugin) => [...$plugin, 'type' => 'bundled'],
            $licenseService->getPluginLicenses([License::currentCode((string) $request->input('license'))])
        );

        // Compatible: every other add-on that works with the product, so customers can see and buy
        // it. The client asks for its licence code and verifies it (/api/plugin/verifyLicense).
        $compatible = $licenseService->getCompatiblePlugins($product_id, array_column($bundled, 'product_id'));

        return [...$bundled, ...$compatible];
    }

    /**
     * /api/pluginInfo for older Faveo (no with_compatible): the client's own licence plus the
     * licences of add-ons the same customer ordered for this product.
     *
     * @return array<mixed>
     */
    private function licensesOfClient(Request $request, int $product_id): array
    {
        $license = $request->input('license');

        // The customer comes from the licence the helpdesk runs on, never from the email it sends
        // (`client`), so an email alone can't list someone's plugin codes and keys.
        $owner = License::where('license_code', License::currentCode((string) $license))->first();
        $user = $owner ? (Order::where('number', $owner->license_order_number)->value('client') ?? $owner->user_id) : null;
        if ($user === null) {
            return [];
        }

        $products = Product::where('product_type', 'addon')->pluck('id')->toArray();

        $productComp = PluginCompatibleWithProducts::where('product_id', $product_id)->pluck('plugin_id')->toArray();

        $product = array_intersect($products, $productComp);

        $productsLinked = EntitlementService::productPluginIds((int) $product_id);

        $uniqueElements = array_merge(array_diff($product, $productsLinked), array_diff($productsLinked, $product));

        $uniqueElements = array_values($uniqueElements);

        $uniqueElements = array_merge($uniqueElements, $product);

        $licenses = Order::where('client', $user)->whereIn('product', $uniqueElements)
            ->pluck('serial_key')
            ->toArray();

        return array_merge([$license], $licenses);
    }

    /**
     * @return array<mixed>
     */
    public function getProductRelease(Request $request): array
    {
        $product_id = $request->input('product_id');

        $version = $request->input('version');

        $product_upload = ProductUpload::where('product_id', $product_id)
            ->where('is_private', 0)
            ->where('version', $version)
            ->orderByDesc('version') // Order by version in descending order
            ->select('version', 'title', 'description', 'dependencies', 'updated_at')
            ->first(); // Get the first result (latest version)

        $product = Product::where('id', $product_id)->select('name', 'description', 'product_description', 'group')->first();
        $info = $product ? [...$product->only('name', 'description', 'product_description'), 'shoping_cart_link' => $product->storeUrl()] : null;

        return ['product' => $info, 'release' => $product_upload];
    }

    private function mapOldBoys(string $title): string
    {
        return match ($title) {
            'Helpdesk Startup (5 Agents)' => 'Helpdesk Startup',
            'Helpdesk SME (10 Agents)' => 'Helpdesk SME',
            'Helpdesk Startup (Recurring) (5 Agents)' => 'Helpdesk Startup (Recurring)',
            'Helpdesk SME (Recurring) (10 Agents)' => 'Helpdesk SME (Recurring)',
            'ServiceDesk Startup (5 Agents)' => 'ServiceDesk Startup',
            'ServiceDesk SME (10 Agents)' => 'ServiceDesk SME',
            'ServiceDesk Startup (Recurring) (5 Agents)' => 'ServiceDesk Startup (Recurring)',
            'ServiceDesk SME (Recurring) (10 Agents)' => 'ServiceDesk SME (Recurring)',
            default => $title
        };
    }
}
