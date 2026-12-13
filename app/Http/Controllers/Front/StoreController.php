<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Model\CloudDataCenters;
use App\Model\Payment\Currency;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\ProductGroup;
use App\Services\Payment\FreeTrialService;
use App\Services\Seo\SeoTemplateFormatter;
use App\User;
use Auth;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class StoreController extends Controller
{
    public function getGroups(SeoTemplateFormatter $formatter): JsonResponse
    {
        $groups = ProductGroup::where('hidden', '0')
            ->select('id', 'name', 'headline', 'tagline', 'status', 'meta_title', 'meta_description')
            ->orderBy('id')
            ->get()
            ->map(fn ($g): array => array_merge(
                $g->only(['id', 'name', 'headline', 'tagline']),
                [
                    'status' => (bool) $g->status,
                    'meta_title' => $formatter->resolveShortcodes($g->meta_title, $g->name),
                    'meta_description' => $formatter->resolveShortcodes($g->meta_description, $g->name),
                ]
            ));

        return successResponse('', $groups);
    }

    public function getProducts(int $groupId, SeoTemplateFormatter $formatter): JsonResponse
    {
        $group = ProductGroup::findOrFail($groupId);

        $currency = $this->resolveCurrency();
        $symbol = $this->getCurrencySymbol($currency);

        $groupMetaTitle = $formatter->resolveShortcodes($group->meta_title, $group->name) ?: $formatter->title($group->name);
        $groupMetaDescription = $formatter->resolveShortcodes($group->meta_description, $group->name) ?: $formatter->description($group->name);

        return successResponse('', [
            'group' => array_merge(
                $group->only(['id', 'name', 'headline', 'tagline']),
                [
                    // The page's <h1>. headline is the customer-facing title
                    // ("Helpdesk Pricing"); name is the internal one the Store
                    // dropdown links by ("Helpdesk Perpetual").
                    'heading' => $group->headline ?: $group->name,
                    'status' => (bool) $group->status,
                    'meta_title' => $groupMetaTitle,
                    'meta_description' => $groupMetaDescription,
                ]
            ),
            'currency' => $currency,
            'currency_symbol' => $symbol,
            'cloud_subdomain' => cloudSubDomain() ?? '',
            'data_centers' => CloudDataCenters::select('id', 'cloud_countries', 'cloud_state', 'cloud_city')->get()
                ->map(fn ($dc): array => [
                    'id' => $dc->id,
                    'name' => implode(', ', array_filter([$dc->cloud_city, $dc->cloud_state, $dc->cloud_countries])),
                ])->values(),
            'products' => $this->storeProducts($groupId, $currency),
        ]);
    }

    /**
     * A group's product cards in one currency, exactly as the store shows them. The marketing (WordPress) site's
     * pricing feed (HomeController::getPricingData) is built from this too, so both always list the same thing.
     *
     * @return Collection<int, array<mixed>>
     */
    public function storeProducts(int $groupId, string $currency): Collection
    {
        return Product::with([
            'planRelation' => fn ($q) => $q
                ->where('status', 1)
                ->with([
                    'planPrice' => fn ($pq) => $pq->where('currency', $currency),
                    'periods',
                ]),
        ])
            ->where('group', $groupId)
            ->where('hidden', '!=', 1)
            ->whereHas('planRelation', fn (Builder $q) => $q
                ->where('status', 1)
                ->whereHas('planPrice', fn (Builder $pq) => $pq->where('currency', $currency))
            )
            ->orderBy('id')
            ->get()
            // Cheapest plan (after offer) first, so a free product like Freelancer stays first
            // even once a paid plan is added to it; ties are broken by the cheapest PAID plan.
            // Free trials don't count: they are a button, not a price. Contact-sales products go last.
            ->sortBy([
                fn (Product $a, Product $b): int => ($a->add_to_contact == 1) <=> ($b->add_to_contact == 1),
                fn (Product $a, Product $b): int => $this->storePrices($a)->min() <=> $this->storePrices($b)->min(),
                fn (Product $a, Product $b): int => ($this->storePrices($a)->filter()->min() ?? 0) <=> ($this->storePrices($b)->filter()->min() ?? 0),
            ])
            ->values();

        return successResponse('', [
            'group' => array_merge(
                $group->only(['id', 'name', 'headline', 'tagline']),
                [
                    // The page's <h1>. headline is the customer-facing title
                    // ("Helpdesk Pricing"); name is the internal one the Store
                    // dropdown links by ("Helpdesk Perpetual").
                    'heading' => $group->headline ?: $group->name,
                    'status' => (bool) $group->status,
                    'meta_title' => $groupMetaTitle,
                    'meta_description' => $groupMetaDescription,
                ]
            ),
            'currency' => $currency,
            'currency_symbol' => $symbol,
            'cloud_subdomain' => cloudSubDomain() ?? '',
            'data_centers' => CloudDataCenters::select('id', 'cloud_countries', 'cloud_state', 'cloud_city')->get()
                ->map(fn ($dc): array => [
                    'id' => $dc->id,
                    'name' => implode(', ', array_filter([$dc->cloud_city, $dc->cloud_state, $dc->cloud_countries])),
                ])->values(),
            'products' => $products->map(fn (Product $p): array => $this->transformProduct($p, $currency))->values(),
            ...$this->terms($products, $currency),
        ]);
    }

    /**
     * Every loaded plan price of the product, after its offer.
     *
     * @return Collection<int, float>
     */
    private function storePrices(Product $product): Collection
    {
        return $product->planRelation
            ->reject(fn (Plan $pl): bool => $pl->is_trial)
            ->flatMap(fn ($pl) => $pl->planPrice)
            ->map(fn ($pp): float => (float) $pp->add_price * (1 - (float) ($pp->offer_price ?? 0) / 100));
    }

    private function resolveCurrency(): string
    {
        if (Auth::check()) {
            /** @var User $authUser */
            $authUser = Auth::user();

            return getCurrencyForClient($authUser->country);
        }

        $ip = request()->ip();
        $iso = cache()->remember('user_location_'.$ip, 60, fn (): mixed => getLocation($ip)['iso_code'] ?? null);

        return getCurrencyForClient($iso ? findCountryByGeoip($iso) : '');
    }

    public function getCurrencySymbol(string $currency): string
    {
        return Currency::where('code', $currency)->value('symbol') ?? $currency;
    }

    /**
     * @return array<mixed>
     */
    private function transformProduct(Product $product, string $currency): array
    {
        $highlighted = (bool) $product->highlight;

        // The free trial is its own button, not a plan to choose
        $plans = $product->planRelation->reject(fn (Plan $plan): bool => $plan->is_trial)
            ->map(fn (Plan $plan): ?array => $plan->offer($currency))
            ->filter()->sortBy('term_order')->values();
        $trial = $product->planRelation->first(fn (Plan $plan): bool => $plan->is_trial);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'highlighted' => $highlighted,
            'is_cloud' => in_array($product->id, cloudPopupProducts(), strict: true),
            'plans' => $plans,
            'trial_days' => $trial ? (int) $trial->days : null,
            'trial_used' => $trial && Auth::check() && FreeTrialService::used((int) Auth::id(), $product->id),
            // The plan the card opens on when the page has no term to follow: its cheapest (a free one first)
            'fallback_plan_id' => $plans->sortBy('price_raw')->first()['id'] ?? null,
            'button' => $this->buildButton($product, $highlighted ? 'btn-primary' : 'btn-dark'),
        ];
    }

    /**
     * The page's term selector: the paid terms every product sells, shortest first, and the one it
     * opens on — the longest of them (usually "1 Year"). Empty when the products share none.
     *
     * @param  Collection<int, Product>  $products
     * @return array{terms: list<string>, default_term: string|null, term_savings: array<string, array{pct: int, up_to: bool}>}
     */
    private function terms(Collection $products, string $currency): array
    {
        $order = [];   // term => its sort key
        $sellers = []; // term => how many products sell it
        $paid = 0;     // products with a paid plan: the ones a page-wide term must fit
        foreach ($products as $product) {
            $seen = [];
            foreach ($product->planRelation as $plan) {
                $offer = $plan->offer($currency);
                // The free trial is its own button, not a billing term; a free plan (Freelancer's One Time) is one
                if ($plan->is_trial || $offer === null || isset($seen[$offer['term']])) {
                    continue;
                }
                $seen[$offer['term']] = true;
                $order[$offer['term']] = $offer['term_order'];
                $sellers[$offer['term']] = ($sellers[$offer['term']] ?? 0) + 1;
            }
            $paid += $seen === [] ? 0 : 1;
        }
        // Only terms every product sells: a page-wide button must change every card to a price that
        // is really for sale. Where products differ, each card picks its own period instead.
        $order = array_filter($order, fn ($term): bool => $sellers[$term] === $paid, ARRAY_FILTER_USE_KEY);
        asort($order);
        $terms = array_map(strval(...), array_keys($order));
        $default = null;
        foreach ($terms as $term) { // later (longer) terms win ties
            if ($default === null || $sellers[$term] >= $sellers[$default]) {
                $default = $term;
            }
        }

        return ['terms' => $terms, 'default_term' => $default, 'term_savings' => $this->termSavings($products, $currency, $terms)];
    }

    /**
     * How much cheaper each longer term is a month than the shortest one (usually "1 Month"), on
     * each product's real price after offers: term => {pct, up_to}. up_to when the products save
     * different amounts (pct is then the most any saves). A term that saves nothing is left out.
     *
     * @param  Collection<int, Product>  $products
     * @param  list<string>  $terms
     * @return array<string, array{pct: int, up_to: bool}>
     */
    private function termSavings(Collection $products, string $currency, array $terms): array
    {
        $saved = []; // term => each product's saving, in %
        foreach ($products as $product) {
            $monthly = []; // term => price a month
            foreach ($product->planRelation as $plan) {
                $offer = $plan->offer($currency);
                $months = $offer === null || $offer['one_time'] || $offer['free'] ? 0 : intdiv($offer['term_order'], 30);
                if ($months > 0 && in_array($offer['term'], $terms, true)) {
                    $monthly[$offer['term']] = $offer['price_raw'] / $months;
                }
            }
            $base = $monthly[$terms[0] ?? ''] ?? null;
            foreach ($monthly as $term => $perMonth) {
                if ($base > 0 && $term !== $terms[0]) {
                    $saved[$term][] = (int) round((1 - $perMonth / $base) * 100);
                }
            }
        }

        $savings = [];
        foreach ($saved as $term => $pcts) {
            if (max($pcts) > 0) {
                $savings[$term] = ['pct' => max($pcts), 'up_to' => min($pcts) !== max($pcts)];
            }
        }

        return $savings;
    }

    /**
     * @return array<mixed>
     */
    private function buildButton(Product $product, string $btnClass): array
    {
        if ($product->add_to_contact == 1) {
            return [
                'label' => __('message.contact_sales'),
                'class' => $btnClass,
                'type' => 'contact',
                'product_id' => null,
                'url' => url('contact-us'),
            ];
        }

        return [
            'label' => __('message.store_choose_plan'),
            'class' => $btnClass,
            'type' => 'order',
            'product_id' => $product->id,
            'url' => null,
        ];
    }
}
