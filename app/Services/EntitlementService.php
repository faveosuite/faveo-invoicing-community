<?php

declare(strict_types=1);

namespace App\Services;

use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Services\Ed25519SigningService;
use App\Model\Order\Order;
use App\Model\Order\OrderEntitlement;
use App\Model\Payment\Plan;
use App\Model\Product\Entitlement;
use App\Model\Product\Grant;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\Cloud\CloudEvents;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Works out what a license lets the customer use: one value per feature code,
 * ['sla' => true, 'agents' => 25, 'data_region' => 'eu']. payload() turns that into the block
 * the installed product reads.
 *
 * Every right is a grant (see Grant): the plan's value (copied at purchase, so editing a plan
 * later doesn't change what existing customers bought until an admin applies it to them) →
 * bought extras → admin override, which can end on a date, after which the plan value applies
 * again. Features with no grant aren't sent. The license's dates are grants too (run, updates,
 * support), kept in step with its date columns. Each change bumps licenses.version.
 *
 * `agents` is special: the plan's Agents row sets how many are included, the agent count lives
 * in the license code's last four digits (installed helpdesks read it there) and is written only by
 * AgentCountService (extras bought, an admin's override), so a license always reads it from the code.
 * A number with an empty value (null) means no limit, everywhere: plan, override, payload
 * (agents: 0000 in the license code).
 */
class EntitlementService // NOSONAR - large class, kept whole: splitting it is a change of its own
{
    public const string AGENTS = 'agents';

    /** Version of the payload() block. Bump only for a change old products can't read. */
    public const int PAYLOAD_VERSION = 1;

    /** A product asks for a fresh record (the verify call) once this much time has passed. */
    public const int RENEW_AFTER_HOURS = 24;

    /** A product keeps working on its saved record this long when billing can't be reached. */
    public const int VALID_DAYS = 30;

    /**
     * What a plan gives: the active features it includes, at its value or the feature's default
     * (an empty number is unlimited: null). Per-agent plans also give their agents.
     *
     * @return array<string, bool|int|string|null>
     */
    public function forPlan(?int $planId): array
    {
        $plan = $planId ? Plan::find($planId) : null;
        if (! $plan) {
            return [];
        }

        $values = $plan->entitlements()->pluck('plan_entitlements.value', 'entitlements.id');
        $result = [];
        foreach (Entitlement::whereIn('id', $values->keys())->where('is_active', true)->orderBy('sort')->orderBy('id')->get() as $item) {
            if (! self::isAgents($item) && $item->type !== 'date') { // dates are grants of their own (dateEnds)
                // A number left empty is unlimited; anything else empty takes the feature's default.
                $result[$item->code] = $item->cast($item->type === 'number' ? $values[$item->id] : ($values[$item->id] ?? $item->default_value));
            }
        }
        if (self::perAgent($plan)) {
            $result[self::AGENTS] = self::includedAgents($plan); // null: unlimited
        }

        return $result;
    }

    public static function isAgents(Entitlement $item): bool
    {
        return $item->code === self::AGENTS;
    }

    /**
     * The plan is sold by agents: it has the Agents row on its Features tab. Without it the plan
     * has a flat price and no agents.
     */
    public static function perAgent(?Plan $plan): bool
    {
        return $plan !== null && $plan->entitlements()->where('code', self::AGENTS)->exists();
    }

    /**
     * Agents the plan's price includes, from its Agents row: N, or 0 when every agent is paid.
     * Null when the plan isn't sold by agents or includes unlimited agents — tell them apart with perAgent().
     */
    public static function includedAgents(?Plan $plan): ?int
    {
        $value = $plan?->entitlements()->where('code', self::AGENTS)->value('plan_entitlements.value');

        return $value === null ? null : (int) $value;
    }

    /** The plan is sold by agents and includes any number of them. */
    public static function unlimitedAgents(?Plan $plan): bool
    {
        return self::perAgent($plan) && self::includedAgents($plan) === null;
    }

    /**
     * The built-in Agents feature. Plans set how many they include (their Agents row) and the
     * per-agent price; a license reads its count from the code. It can't be removed.
     */
    public static function agents(): Entitlement
    {
        return Entitlement::firstOrCreate(
            ['code' => self::AGENTS],
            ['label' => 'Agents', 'type' => 'number', 'default_value' => null, 'is_active' => true, 'sort' => 0],
        );
    }

    /**
     * Copies the plan's values, and the order's extras, as the order's grants: delivered to its
     * license, or kept on the subscription when the product issues none. Called when the order is
     * created and when its plan changes.
     */
    public function grant(License|Subscription $owner, ?int $planId): void
    {
        $changed = $this->writePlan($owner, $this->forPlan($planId));
        $this->bumpIf($owner, $this->writeExtras($owner) || $changed);
    }

    /** Re-reads the order's bought extras (order_entitlements) into its grants. */
    public function syncExtras(License|Subscription $owner): void
    {
        $this->bumpIf($owner, $this->writeExtras($owner));
    }

    /**
     * The plan's date features and how each one ends (see DateRules).
     *
     * @return array<string, array{ends: string, every?: int, unit?: string, date?: string}>
     */
    public function dateRules(?int $planId): array
    {
        if (! $planId) {
            return [];
        }

        return DB::table('plan_entitlements as pe')
            ->join('entitlements as e', 'e.id', '=', 'pe.entitlement_id')
            ->where('pe.plan_id', $planId)->where('e.type', 'date')->where('e.is_active', true)
            ->orderBy('e.sort')->orderBy('e.id')
            ->pluck('pe.value', 'e.code')
            ->map(fn ($value): array => DateRules::decode($value))
            ->all();
    }

    /**
     * New end dates for the plan's date features after a purchase, renewal or plan change.
     *
     * @param  'purchase'|'renewal'|'change'  $event
     * @param  string|null  $subscriptionEnd  the subscription's new end (null = never)
     * @param  array<string, string|null>  $current  code => end today, for renewals
     * @return array<string, string|null> code => end (null = never)
     */
    public function dateEnds(?int $planId, string $event, ?string $subscriptionEnd, array $current = []): array
    {
        $ends = [];
        $rules = $this->dateRules($planId);
        // A One Time plan has no next term: renewing it is buying more updates and support.
        $extends = $event === 'renewal' && $rules !== []
            && Plan::whereKey($planId)->whereHas('periods', fn ($q) => $q->where('kind', \App\Model\Payment\Period::ONE_TIME))->exists();
        foreach ($rules as $code => $rule) {
            $ends[$code] = DateRules::ends($rule, $event, $current[$code] ?? null, $subscriptionEnd, $extends);
        }

        return $ends;
    }

    /**
     * The license's date grants as code => Y-m-d (null = never).
     *
     * @return array<string, string|null>
     */
    public function currentDates(License|Subscription $owner): array
    {
        return array_map(fn (array $row): ?string => $row['ends_at'], $this->current($owner, Grant::DATE));
    }

    /**
     * Saves new end dates as date grants. Dates the plan doesn't set (not on it, or given by hand)
     * stay as they are.
     *
     * @param  array<string, string|null>  $ends  code => end (null = never)
     */
    public function writeDates(License|Subscription $owner, array $ends): void
    {
        $rows = $this->current($owner, Grant::DATE);
        foreach ($ends as $code => $end) {
            $rows[$code] = ['value' => null, 'ends_at' => self::day($end)];
        }
        $this->bumpIf($owner, $this->replace($owner, Grant::DATE, $rows));
    }

    /** Sets one date feature's end (Y-m-d, null = never), keeping the others. */
    public function setDate(License|Subscription $owner, string $code, ?string $end): void
    {
        $rows = $this->current($owner, Grant::DATE);
        $rows[$code] = ['value' => null, 'ends_at' => self::day($end)];
        $this->bumpIf($owner, $this->replace($owner, Grant::DATE, $rows));
    }

    /**
     * When things end (Y-m-d, null = never): license = the subscription end (kept on the
     * license), then every date grant by its code.
     *
     * @return array<string, string|null>
     */
    public function dates(License $license): array
    {
        return ['license' => self::day($license->license_expire_date), ...$this->currentDates($license)];
    }

    /**
     * Releases published after this moment can't be downloaded for the order: the end of the
     * date its product limits downloads by. Null = no limit.
     */
    public function downloadsEndAt(Order $order): ?Carbon
    {
        return $this->downloadsEnd((int) $order->getRawOriginal('product'), $order->number, $order->subscription);
    }

    /** As downloadsEndAt(), for a subscription (its order may be missing). */
    public function downloadsEndForSubscription(Subscription $subscription): ?Carbon
    {
        return $this->downloadsEnd((int) $subscription->product_id, $subscription->order?->number, $subscription);
    }

    private function downloadsEnd(int $productId, int|string|null $orderNumber, ?Subscription $subscription): ?Carbon
    {
        $code = Product::whereKey($productId)->value('downloads_limited_by');
        if (! $code) {
            return null;
        }

        // The order's date grant: on its license, or on the subscription when the product issues none.
        $license = $orderNumber !== null ? License::where('license_order_number', $orderNumber)->first() : null;
        $owner = $license ?? $subscription;
        $grant = $owner !== null ? $this->scope($owner)->where('source', Grant::DATE)->where('code', $code)->first() : null;
        $end = $grant !== null ? $grant->ends_at?->toDateString() : self::day($subscription?->ends_at); // no grant: the subscription term

        return $end !== null ? Carbon::parse($end)->endOfDay() : null;
    }

    /**
     * Every item that applies to the license, with where its value comes from.
     *
     * A number's null value is unlimited; `overridden` tells an override of unlimited (null) from none.
     *
     * `plugin` = on because a plugin bought on its own order is installed on this license's website
     * ({@see attachedPlugins()}); `plugin_until` = that plugin license's last day (null = never).
     *
     * @return list<array{item: Entitlement, plan: bool|int|string|null, in_plan: bool, extra: int, overridden: bool, override: string|null, until: string|null, value: bool|int|string|null, locked: bool, plugin: bool, plugin_until: string|null}>
     */
    public function rows(License|Subscription $owner): array
    {
        // A license gets everything delivered to it; an order without one, what its subscription owns.
        $grants = ($owner instanceof License ? Grant::where('license_id', $owner->id) : $this->scope($owner))
            ->where('source', '!=', Grant::DATE)->active()->get()->groupBy('source');
        $base = ($grants[Grant::PLAN] ?? collect())->pluck('value', 'code')->all();
        $extras = ($grants[Grant::EXTRA] ?? collect())->pluck('value', 'code')->all();
        $overrides = ($grants[Grant::ADMIN] ?? collect())->mapWithKeys(fn (Grant $g): array => [
            $g->code => ['value' => $g->value, 'until' => $g->ends_at?->toDateString()],
        ])->all();
        $agents = $owner instanceof License ? $this->agentDigits($owner->license_code) : null;
        $attached = $owner instanceof License ? $this->attachedPlugins($owner) : [];
        $codes = [...array_keys($base), ...array_keys($extras), ...array_keys($overrides), ...array_keys($attached), ...($agents !== null ? [self::AGENTS] : [])];
        $rows = [];

        foreach ($this->items($codes) as $item) {
            $code = $item->code;
            $inBase = array_key_exists($code, $base);

            $fromPlugin = array_key_exists($code, $attached);

            // Archived items stay only for licenses that already have them.
            if (! $item->is_active && ! $inBase && ! isset($overrides[$code]) && ! $fromPlugin) {
                continue;
            }

            // Not in the plan: starts empty (off / 0), so only what was bought or overridden counts.
            $plan = $item->cast($inBase ? $base[$code] : null);
            // A license's agents are its code's digits; an Agents override is shown, and already written there.
            $locked = $code === self::AGENTS && $agents !== null;
            $override = $overrides[$code] ?? null;
            $extra = (int) ($extras[$code] ?? 0);

            $rows[] = [
                'item' => $item,
                'plan' => $plan,
                'in_plan' => $inBase,
                'extra' => $extra,
                'overridden' => $override !== null,
                'override' => $override['value'] ?? null,
                'until' => $override['until'] ?? null,
                'value' => match (true) {
                    $locked => (int) $agents > 0 ? (int) $agents : null, // 0000: unlimited
                    $override !== null => $item->cast($override['value']),
                    default => $this->withExtra($item, $plan, $inBase, $extra, $fromPlugin),
                },
                'locked' => $locked,
                'plugin' => $fromPlugin,
                'plugin_until' => $attached[$code] ?? null,
            ];
        }

        return $rows;
    }

    /** What the plan and the bought units give together: units add to the plan's number, a bought on/off feature is on. */
    private function withExtra(Entitlement $item, bool|int|string|null $plan, bool $inPlan, int $extra, bool $fromPlugin): bool|int|string|null
    {
        if ($fromPlugin && $item->type === 'boolean') {
            return true; // its own plugin order pays for it
        }
        $unlimited = $item->type === 'number' && $inPlan && $plan === null;

        return match (true) {
            $extra === 0, $unlimited => $plan, // bought units don't limit an unlimited plan
            $item->type === 'number' => (int) $plan + $extra,
            $item->type === 'boolean' => true,
            default => $plan,
        };
    }

    private function offlineValidUntil(License $license): ?string
    {
        $end = self::day($license->license_expire_date);

        return $end !== null ? Carbon::parse($end)->endOfDay()->toAtomString() : null;
    }

    /**
     * The license's final value per feature code.
     *
     * @return array<string, bool|int|string|null>
     */
    public function resolve(License $license): array
    {
        $result = [];
        foreach ($this->rows($license) as $row) {
            $result[$row['item']->code] = $row['value'];
        }

        return $result;
    }

    /** The licence's state as the product should act on it (the same rules as LicenseValidator). */
    public static function status(License $license): string
    {
        $ends = $license->license_expire_date ? substr((string) $license->license_expire_date, 0, 10) : null;

        return match (true) {
            (int) $license->license_status === 2 => 'suspended',
            (int) $license->license_status === 0 => 'cancelled',
            $ends !== null && $ends < today()->toDateString() => 'expired',
            default => 'active',
        };
    }

    /**
     * The block the installed product reads, in the license file and the license check:
     *  - features: on/off features that are on
     *  - limits:   numbers (null = unlimited)
     *  - values:   select / text choices
     *  - ends:     an on/off feature given only by an override until a date (Y-m-d); the product
     *              switches it off after that day without waiting for a new license
     *  - expires:  license end and every date feature (Y-m-d, null = never)
     *  - version:     goes up whenever the license's rights change; a product keeps the newest
     *  - renew_after: when the product should fetch a fresh record (the verify call); null in an
     *                 offline file, which can't be renewed
     *  - valid_until: how long the product may keep using this record without reaching billing;
     *                 in an offline file, the end of the license day (null = never)
     *  - status:      active, suspended, cancelled or expired
     *  - kid:         which signing key signed it
     * Anything not listed is off (deny by default).
     *
     * @return array{v: int, status: string, features: list<string>, limits: array<string, int|null>, values: array<string, string>, ends: array<string, string>, expires: array<string, string|null>, version: int, renew_after: string|null, valid_until: string|null, kid: string, issued_at: string}
     */
    public function payload(License $license, bool $offline = false): array
    {
        $features = [];
        $limits = [];
        $values = [];
        $ends = [];

        foreach ($this->rows($license) as $row) {
            $code = $row['item']->code;
            $value = $row['value'];

            if ($row['item']->type === 'boolean') {
                if ($value === true) {
                    $features[] = $code;
                }
            } elseif ($row['item']->type === 'number') {
                // A number left empty on the plan means no limit, like agents' 0000.
                $limits[$code] = $value === null ? null : (int) $value;
            } elseif ($value !== null) {
                $values[$code] = (string) $value;
            }

            $until = $this->onOnlyUntil($row);
            if ($until !== null) {
                $ends[$code] = $until;
            }
        }

        return [
            'v' => self::PAYLOAD_VERSION,
            // Signed, so a product can trust it (the notification header isn't): active, suspended,
            // cancelled or expired. Clients that don't know it ignore it.
            'status' => self::status($license),
            'features' => $features,
            'limits' => $limits,
            'values' => $values,
            'ends' => $ends,
            'expires' => $this->dates($license),
            'version' => (int) License::whereKey($license->id)->value('version'),
            // An offline file can't be renewed: it holds until the license ends (null = never).
            'renew_after' => $offline ? null : now()->addHours(self::RENEW_AFTER_HOURS)->toAtomString(),
            'valid_until' => $offline ? $this->offlineValidUntil($license) : now()->addDays(self::VALID_DAYS)->toAtomString(),
            'kid' => resolve(Ed25519SigningService::class)->keyId(),
            'issued_at' => now()->toAtomString(),
        ];
    }

    /**
     * The day a feature goes off when it is on only until a date (a dated override, or a separately
     * bought plugin), so the product can be told; null when it is off or has no such end.
     *
     * @param  array{plan: bool|int|string|null, extra: int, overridden: bool, until: string|null, value: bool|int|string|null, plugin_until: string|null}  $row  one of rows()
     */
    private function onOnlyUntil(array $row): ?string
    {
        if ($row['value'] !== true || $row['plan'] === true || $row['extra'] !== 0) {
            return null;
        }

        return $row['overridden'] ? $row['until'] : $row['plugin_until'];
    }

    /**
     * The record as products receive it: payload() as a JSON string, plus billing's Ed25519
     * signature over "product_id|license_code|root_url|<json>" — the online check sends it, and
     * so do the cloud events. The product checks it with billing's public key.
     *
     * @return array{entitlements: string, entitlements_signature: string}
     */
    public function signedRecord(License $license, string $productId, string $licenseCode, string $rootUrl): array
    {
        $json = (string) json_encode($this->payload($license), JSON_UNESCAPED_SLASHES);

        return [
            'entitlements' => $json,
            'entitlements_signature' => resolve(Ed25519SigningService::class)->sign($productId.'|'.$licenseCode.'|'.$rootUrl.'|'.$json),
        ];
    }

    /**
     * The order's list for showing to the customer: the code (a unique key), its name, one-line
     * description and category, its value, and where it comes from — `plan` (the plan includes it),
     * `addon` (bought on top), `trial` (given by us until `until`) or `gift` (given by us, no end).
     * `bought` stays for the add-on chip and count. An order without a license reads its subscription.
     *
     * @return list<array{code: string, label: string, description: string|null, type: string, category: string|null, value: bool|int|string|null, bought: bool, source: string, until: string|null}>
     */
    public function forDisplay(License|Subscription $owner): array
    {
        return array_map(fn (array $row): array => [
            'code' => $row['item']->code,
            'label' => $row['item']->label,
            'description' => $row['item']->description,
            'type' => $row['item']->type,
            'category' => $row['item']->category,
            'value' => $row['value'],
            'bought' => $row['extra'] > 0,
            'source' => match (true) {
                $row['overridden'] && ! $row['locked'] => $row['until'] !== null ? 'trial' : 'gift',
                $row['extra'] > 0, $row['plugin'] => 'addon',
                default => 'plan',
            },
            'until' => $row['overridden'] ? $row['until'] : null,
        ], $this->rows($owner));
    }

    /**
     * Plugins bought on their own order and installed on this license's website: code => that
     * plugin license's last day (Y-m-d, null = never). Worked out from the installations, not
     * stored: installing a plugin's own license on the helpdesk is what attaches it, and deleting
     * that installation (from any of the places that do) detaches it.
     * Only the same customer's plugin licenses that are active and not past their end count.
     *
     * @return array<string, string|null>
     */
    public function attachedPlugins(License $license): array
    {
        if ($license->user_id === null) {
            return [];
        }
        $domains = Installation::where('license_code', $license->license_code)->where('installation_status', 1)->pluck('installation_domain');
        if ($domains->isEmpty()) {
            return [];
        }

        $plugins = DB::table('installations as i')
            ->join('licenses as l', fn ($join) => $join->on('l.license_code', '=', 'i.license_code')->on('l.product_id', '=', 'i.product_id'))
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->join('entitlements as e', 'e.id', '=', 'p.unlocks_entitlement_id')
            ->whereIn('i.installation_domain', $domains)
            ->where('i.installation_status', 1)
            ->where('p.product_type', 'addon')
            ->where('l.user_id', $license->user_id)
            ->where('l.license_code', '!=', $license->license_code)
            ->where('l.license_status', 1)
            ->where(fn ($q) => $q->whereNull('l.license_expire_date')->orWhere('l.license_expire_date', '>=', today()->toDateString()))
            ->get(['e.code', 'l.license_expire_date']);

        $ends = [];
        foreach ($plugins as $plugin) {
            $end = self::day($plugin->license_expire_date);
            if (! array_key_exists($plugin->code, $ends)) {
                $ends[$plugin->code] = $end;
            } elseif ($ends[$plugin->code] !== null) {
                // The same plugin attached twice: never-ending wins, else the later end.
                $ends[$plugin->code] = $end === null ? null : max($ends[$plugin->code], $end);
            }
        }

        return $ends;
    }

    /** Sets one item to a value for this license only, optionally until a date (Y-m-d). A number's null is unlimited. */
    public function setOverride(License|Subscription $owner, Entitlement $item, ?string $value, ?string $until): void
    {
        $rows = $this->current($owner, Grant::ADMIN);
        $rows[$item->code] = ['value' => $value, 'ends_at' => $until];
        $this->bumpIf($owner, $this->replace($owner, Grant::ADMIN, $rows));
    }

    public function removeOverride(License|Subscription $owner, Entitlement $item): void
    {
        $rows = $this->current($owner, Grant::ADMIN);
        unset($rows[$item->code]);
        $this->bumpIf($owner, $this->replace($owner, Grant::ADMIN, $rows));
    }

    /**
     * Moves an old license's live overrides to the license that replaces it (plan upgrade or
     * downgrade).
     */
    public function carryOverrides(License $from, License $to): void
    {
        $kept = Grant::where('license_id', $from->id)->where('source', Grant::ADMIN)->active()->get()
            ->mapWithKeys(fn (Grant $g): array => [$g->code => ['value' => $g->value, 'ends_at' => $g->ends_at?->toDateString()]])
            ->all();

        if ($kept !== []) {
            $this->bumpIf($to, $this->replace($to, Grant::ADMIN, [...$this->current($to, Grant::ADMIN), ...$kept]));
        }
    }

    /**
     * Saves how a plan offers each feature: none, included (with its value) or optional (an add-on),
     * and the prices per currency of what can be bought. $rows as the admin sends them:
     * [{id, mode, value, prices: {currency: {unit_price, renew_price, offer_percent}}}].
     *
     * @param  array<int, array<string, mixed>>  $rows
     *
     * @throws ValidationException a row that can't be saved, keyed entitlements.<index>.value
     */
    public function savePlanFeatures(Plan $plan, array $rows): void
    {
        $items = Entitlement::whereIn('id', array_column($rows, 'id'))->get()->keyBy('id');
        $currencies = $plan->planPrice()->pluck('currency')->unique()->all();

        DB::transaction(function () use ($rows, $items, $plan, $currencies): void {
            foreach ($rows as $i => $row) {
                $item = $items->get($row['id']);
                if ($item) {
                    $this->savePlanFeature($plan, $item, $i, $row, $currencies);
                }
            }
        });
    }

    /**
     * Saves one row of savePlanFeatures(): the feature on the plan, then its prices.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $currencies
     */
    private function savePlanFeature(Plan $plan, Entitlement $item, int|string $index, array $row, array $currencies): void
    {
        $prices = self::pricesFrom((array) ($row['prices'] ?? []));
        $sellable = in_array($item->type, ['boolean', 'number'], strict: true);
        // Agents can't be optional: a plan sold by agents needs a count on the license.
        $mode = self::isAgents($item) && $row['mode'] === 'optional' ? 'included' : $row['mode'];

        if ($mode === 'optional' && (! $sellable || $prices === [])) {
            $this->refuseFeature($index, __('message.entitlement_optional_needs_price', ['key' => $item->label]));
        }

        $plan->entitlements()->detach($item->id);
        $value = null;
        if ($mode === 'included') {
            $value = $this->includedValue($item, $index, $row, $prices, $currencies);
            $plan->entitlements()->attach($item->id, ['value' => $value]);
        }

        // Prices: none → not sold; included on/off or unlimited → nothing more to buy.
        $keep = $sellable && ($mode === 'optional' || ($mode === 'included' && $item->type === 'number' && $value !== null));
        $item->prices()->where('plan_id', $plan->id)->delete();
        foreach ($keep ? $prices : [] as $currency => $price) {
            $item->prices()->create(['plan_id' => $plan->id, 'currency' => $currency, ...$price]);
        }
    }

    /**
     * The value an included feature is stored with, or a refusal when the plan can't have it.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, float|null>>  $prices
     * @param  array<int, string>  $currencies
     */
    private function includedValue(Entitlement $item, int|string $index, array $row, array $prices, array $currencies): ?string
    {
        $agents = self::isAgents($item);
        $value = $item->normalize($row['value'] ?? null);
        // The license code carries agents in four digits.
        if ($value === false || ($agents && (int) $value > 9999)) {
            $this->refuseFeature($index, __('message.entitlement_invalid_value', ['key' => $item->code]));
        }
        // 0 included: every agent is paid, so every currency needs an agent price (else 0000 = unlimited).
        if ($agents && $value === '0' && array_diff($currencies, array_keys($prices)) !== []) {
            $this->refuseFeature($index, __('message.entitlement_agents_price_required'));
        }

        return $value;
    }

    /** @throws ValidationException always, on the row it is about */
    private function refuseFeature(int|string $index, string $message): never
    {
        throw ValidationException::withMessages(["entitlements.$index.value" => $message]);
    }

    /**
     * The filled-in prices per currency, ready to store.
     *
     * @param  array<mixed>  $input
     * @return array<string, array<string, float|null>>
     */
    public static function pricesFrom(array $input): array
    {
        $prices = [];
        foreach ($input as $currency => $price) {
            if (! is_array($price) || ! isset($price['unit_price']) || $price['unit_price'] === '') {
                continue;
            }
            $prices[(string) $currency] = [
                'unit_price' => (float) $price['unit_price'],
                'renew_price' => isset($price['renew_price']) && $price['renew_price'] !== '' ? (float) $price['renew_price'] : null,
                'offer_percent' => isset($price['offer_percent']) && $price['offer_percent'] !== '' ? (float) $price['offer_percent'] : null,
            ];
        }

        return $prices;
    }

    /**
     * Re-copies the plan's current values onto every live order on it: delivered to the order's
     * license, or kept on its subscription when it has none (a service, or an old order without a
     * license). Returns how many orders were updated. Overrides are kept.
     */
    public function applyPlanToOrders(Plan $plan): int
    {
        $values = $this->forPlan($plan->id);
        $count = 0;

        // ponytail: one write per order; batch per chunk if plans grow to tens of thousands of orders.
        $apply = function (License|Subscription $owner) use ($values, &$count): void {
            // Agents stay as bought: the license code carries them and the customer paid for that count.
            // An order that never got them takes the plan's.
            $kept = $values;
            $current = $this->current($owner, Grant::PLAN);
            if (array_key_exists(self::AGENTS, $current)) {
                $kept[self::AGENTS] = $current[self::AGENTS]['value'];
            } elseif ($owner instanceof License) {
                unset($kept[self::AGENTS]);
            }
            $this->bumpIf($owner, $this->writePlan($owner, $kept));
            $count++;
        };
        $this->liveLicenses($plan)->each($apply);
        $this->liveUnlicensed($plan)->each($apply);

        return $count;
    }

    /** How many live orders a plan update reaches ({@see applyPlanToOrders()}). */
    public function liveOrderCount(Plan $plan): int
    {
        return $this->liveLicenses($plan)->count() + $this->liveUnlicensed($plan)->count();
    }

    /**
     * Subscriptions on the plan whose order isn't terminated and has no license.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Subscription>
     */
    private function liveUnlicensed(Plan $plan): \Illuminate\Database\Eloquent\Builder
    {
        return Subscription::where('plan_id', $plan->id)
            ->whereIn('order_id', Order::where('order_status', '!=', 'Terminated')
                ->whereNotIn('number', License::whereNotNull('license_order_number')->select('license_order_number'))
                ->select('id'));
    }

    /**
     * Licenses of the plan's orders that aren't terminated.
     *
     * @return \Illuminate\Database\Eloquent\Builder<License>
     */
    public function liveLicenses(Plan $plan): \Illuminate\Database\Eloquent\Builder
    {
        $orderNumbers = Order::whereIn('id', Subscription::where('plan_id', $plan->id)->select('order_id'))
            ->where('order_status', '!=', 'Terminated')
            ->select('number');

        return License::whereIn('license_order_number', $orderNumbers);
    }

    /**
     * The feature that unlocks a plugin product, created on first use: an on/off feature coded
     * from the SKU (WHT-APP-PRO → wht_app_pro), labelled with the product name, under "Plugins".
     * The code is set once; editing the SKU later doesn't change it. An existing on/off feature
     * with that code is reused; a clash with anything else, or no SKU, appends the product id.
     */
    public static function pluginFeature(Product $plugin): Entitlement
    {
        if ($plugin->unlocks_entitlement_id !== null && ($item = Entitlement::find($plugin->unlocks_entitlement_id))) {
            return $item;
        }

        $code = substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $plugin->product_sku)), '_'), 0, 40);
        $code = preg_match('/^[a-z]/', $code) === 1 ? $code : 'plugin_'.ltrim($code.'_'.$plugin->id, '_');
        $item = Entitlement::where('code', $code)->first();
        if ($item && ($item->type !== 'boolean' || Product::where('unlocks_entitlement_id', $item->id)->whereKeyNot($plugin->id)->exists())) {
            $code .= '_'.$plugin->id;
            $item = null;
        }
        // Two plugins with the same name (a free and a Pro edition) get their SKU added, so plans
        // and customers can tell them apart.
        $label = (string) $plugin->name;
        if (Entitlement::where('label', $label)->exists()) {
            $label .= ' ('.$plugin->product_sku.')';
        }
        $item ??= Entitlement::create([
            'code' => $code, 'category' => 'Plugins', 'label' => $label, 'type' => 'boolean',
            'default_value' => '0', 'is_active' => true, 'sort' => (int) Entitlement::max('sort') + 1,
        ]);

        Product::whereKey($plugin->id)->update(['unlocks_entitlement_id' => $item->id]);
        $plugin->unlocks_entitlement_id = $item->id;

        return $item;
    }

    /**
     * Plugin products this license may run and download: those whose feature it has (from its
     * plan, a bought add-on or an admin override).
     *
     * @return list<int>
     */
    public function pluginIds(License $license): array
    {
        $granted = array_keys(array_filter($this->resolve($license), fn ($value): bool => $value === true));

        return $granted === [] ? [] : array_values(Product::whereIn('unlocks_entitlement_id', Entitlement::whereIn('code', $granted)->select('id'))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * Plugin products a product's plans include or sell — what "bundled with" used to mean.
     *
     * @return list<int>
     */
    public static function productPluginIds(int $productId): array
    {
        $plans = Plan::where('product', $productId)->select('id');
        $features = Entitlement::where(fn ($q) => $q
            ->whereIn('id', \DB::table('plan_entitlements')->whereIn('plan_id', $plans)->select('entitlement_id'))
            ->orWhereIn('id', \DB::table('entitlement_prices')->whereIn('plan_id', $plans)->select('entitlement_id')))
            ->select('id');

        return array_values(Product::whereIn('unlocks_entitlement_id', $features)->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * Replaces the license's plan grants with these values.
     *
     * @param  array<string, bool|int|string|null>  $values
     */
    private function writePlan(License|Subscription $owner, array $values): bool
    {
        return $this->replace($owner, Grant::PLAN, array_map(fn ($value): array => [
            'value' => match (true) {
                $value === null => null,
                is_bool($value) => $value ? '1' : '0',
                default => (string) $value,
            },
            'ends_at' => null,
        ], $values));
    }

    private function writeExtras(License|Subscription $owner): bool
    {
        $orderId = match (true) {
            $owner instanceof Subscription => $owner->order_id,
            $owner->license_order_number !== null => Order::where('number', $owner->license_order_number)->value('id'),
            default => null,
        };
        $rows = [];
        if ($orderId !== null) {
            foreach (OrderEntitlement::with('entitlement:id,code')->where('order_id', $orderId)->where('quantity', '>', 0)->get() as $extra) {
                $rows[$extra->entitlement->code] = ['value' => (string) $extra->quantity, 'ends_at' => null];
            }
        }

        return $this->replace($owner, Grant::EXTRA, $rows);
    }

    /**
     * The license's grants from one source, as code => {value, ends_at}.
     *
     * @return array<string, array{value: string|null, ends_at: string|null}>
     */
    private function current(License|Subscription $owner, string $source): array
    {
        return $this->scope($owner)->where('source', $source)->get()
            ->mapWithKeys(fn (Grant $g): array => [$g->code => ['value' => $g->value, 'ends_at' => $g->ends_at?->toDateString()]])
            ->all();
    }

    /**
     * Makes the license's grants from one source exactly these rows. Returns whether anything changed.
     *
     * @param  array<string, array{value: string|null, ends_at: string|null}>  $rows
     */
    private function replace(License|Subscription $owner, string $source, array $rows): bool
    {
        $current = $this->current($owner, $source);
        ksort($current);
        ksort($rows);
        if ($current === $rows) {
            return false;
        }

        [$licenseId, $subscriptionId] = $this->target($owner);
        DB::transaction(function () use ($owner, $licenseId, $subscriptionId, $source, $rows): void {
            $this->scope($owner)->where('source', $source)->delete();
            $now = now();
            Grant::insert(array_map(fn (string $code, array $row): array => [
                'subscription_id' => $subscriptionId, 'license_id' => $licenseId, 'code' => $code, 'value' => $row['value'],
                'source' => $source, 'ends_at' => $row['ends_at'], 'created_at' => $now, 'updated_at' => $now,
            ], array_keys($rows), $rows));
        });
        resolve(OrderFeatures::class)->refreshFor($owner); // the order list searches the saved copy

        return true;
    }

    /**
     * Grants are owned by an order's subscription and delivered to its license when it has one:
     * a license means (its id, its order's subscription), a subscription alone (none, its id).
     *
     * @return array{0: int|null, 1: int|null} [license_id, subscription_id]
     */
    private function target(License|Subscription $owner): array
    {
        return $owner instanceof License ? [$owner->id, $this->subscriptionIdOf($owner)] : [null, $owner->id];
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Grant> */
    private function scope(License|Subscription $owner): \Illuminate\Database\Eloquent\Builder
    {
        [$licenseId, $subscriptionId] = $this->target($owner);

        return Grant::query()
            ->when($licenseId !== null, fn ($q) => $q->where('license_id', $licenseId), fn ($q) => $q->whereNull('license_id'))
            ->when($subscriptionId !== null, fn ($q) => $q->where('subscription_id', $subscriptionId), fn ($q) => $q->whereNull('subscription_id'));
    }

    /** @var array<string, int|null> "license id|order number" => that order's subscription id */
    private array $subscriptionIds = [];

    /** The subscription of the license's order (null: an old license without an order here). */
    public function subscriptionIdOf(License $license): ?int
    {
        $key = $license->id.'|'.$license->license_order_number;
        if (! array_key_exists($key, $this->subscriptionIds)) {
            $orderId = $license->license_order_number !== null ? Order::where('number', $license->license_order_number)->value('id') : null;
            $id = $orderId !== null ? Subscription::where('order_id', $orderId)->value('id') : null;
            $this->subscriptionIds[$key] = $id !== null ? (int) $id : null;
        }

        return $this->subscriptionIds[$key];
    }

    /** Something the record carries changed outside the grants (the license code, its end date). */
    public function changed(License $license): void
    {
        $this->bumpIf($license, true);
        resolve(OrderFeatures::class)->refreshFor($license); // agents live in the code
    }

    /** A product compares versions to tell a newer record, so every change to a license counts one up. */
    private function bumpIf(License|Subscription $owner, bool $changed): void
    {
        if ($changed && $owner instanceof License) {
            DB::table('licenses')->where('id', $owner->id)->increment('version');
            resolve(CloudEvents::class)->licenseChanged($owner); // a cloud tenant gets the new record
        }
    }

    /** A stored date as Y-m-d; empty or 0000-00-00 means never (null). */
    public static function day(mixed $date): ?string
    {
        $date = (string) $date;

        return $date !== '' && ! str_starts_with($date, '0000') ? substr($date, 0, 10) : null;
    }

    /** The license code's last four digits, the agent count (0000 = unlimited), or null for codes without them. */
    private function agentDigits(string $code): ?string
    {
        $digits = substr($code, -4);

        return strlen($code) > 4 && ctype_digit($digits) ? $digits : null;
    }

    /**
     * The features with these codes, archived included, in display order.
     *
     * @param  list<string>  $codes
     * @return Collection<int, Entitlement>
     */
    private function items(array $codes): Collection
    {
        return $codes === [] ? new Collection
            : Entitlement::whereIn('code', array_unique($codes))->orderBy('sort')->orderBy('id')->get();
    }
}
