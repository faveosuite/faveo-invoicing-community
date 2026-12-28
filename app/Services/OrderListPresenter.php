<?php

namespace App\Services;

use App\License\Helpers\LicenseHelper;
use App\License\Models\Installation;
use App\License\Models\License;
use App\Model\Order\Order;
use App\Model\Product\Entitlement;
use App\Model\Product\Subscription;

/**
 * One order as a row of the admin order list, and of its export: the same values in both.
 *
 * Install counts are read for a whole page at once (prime()); without it each row reads its own.
 * The features summary (featureList()) is read per order, only when asked for.
 */
class OrderListPresenter
{
    /** @var array<int|string, array{used: int, limit: int}> by order number */
    private array $installs = [];

    /** @var array<string, string>|null */
    private ?array $dateLabels = null;

    /** @param bool $withFeatures read each order's features summary (the Features column) */
    public function __construct(private readonly bool $withFeatures = true)
    {
    }

    /**
     * Reads the install counts of many orders in two queries.
     *
     * @param  iterable<Order>  $orders
     */
    public function prime(iterable $orders): void
    {
        $orders = collect($orders);
        $licenses = License::whereIn('license_order_number', $orders->pluck('number')->filter()->unique()->values())
            ->orderBy('id')
            ->get(['license_order_number', 'license_code', 'license_limit'])
            ->groupBy('license_order_number');
        $installs = Installation::whereIn('license_code', $licenses->flatten()->pluck('license_code')->filter()->unique()->values())
            ->get(['license_code', 'product_id', 'installation_domain', 'installation_ip']);

        foreach ($orders as $order) {
            $this->installs[(string) $order->number] = $this->count($order, $licenses->get($order->number, collect()), $installs);
        }
    }

    /**
     * The State column as text: the state, the cancel the customer asked for, and a trial.
     *
     * @param  array<string, mixed>  $row  a row()
     */
    public static function stateLabel(array $row): string
    {
        $label = __(match ($row['state']) {
            'past_due', 'suspended', 'cancelled' => 'message.billing_status_'.$row['state'],
            default => 'message.order_state_'.$row['state'],
        });
        if ($row['cancel_at']) {
            $label .= ' · '.__('message.order_cancels_on', ['date' => $row['cancel_at']]);
        }

        return $row['is_trial'] ? $label.' · '.__('message.order_trial') : $label;
    }

    /**
     * The Installs column as text: "1 / 3" (self-hosted), the domain (cloud), or null.
     *
     * @param  array<string, mixed>  $row  a row()
     */
    public static function installsLabel(array $row): ?string
    {
        return match (true) {
            $row['installs'] !== null => $row['installs']['limit'] > 0
                ? $row['installs']['used'].' / '.$row['installs']['limit']
                : __('message.order_installs_no_limit', ['used' => $row['installs']['used']]),
            default => $row['domain'],
        };
    }

    /** @return array<string, mixed> */
    public function row(Order $order): array
    {
        $subscription = $order->subscription;
        $kind = $order->kind();
        $state = $order->listState();
        $renewal = $subscription?->renewalMode();

        return [
            'id' => $order->id,
            'number' => $order->number,
            'kind' => $kind,
            'state' => $state,
            // The customer asked to stop: it ends then instead of renewing.
            'cancel_at' => $state === 'active' || $state === 'past_due' ? $subscription?->cancel_at?->toDateString() : null,
            'is_trial' => (bool) $subscription?->plan?->is_trial,
            'product_name' => $order->productRelation?->name,
            'product_id' => $order->product,
            'group' => $order->productRelation?->groupRelation?->name,
            'group_id' => $order->productRelation?->group,
            'plan' => $subscription?->plan?->name,
            'plan_id' => $subscription?->plan?->id,
            'order_date' => $order->created_at,
            'update_ends_at' => $subscription?->termEndsAt(), // the "Ends" column (key kept: saved column choices use it)
            'renewal' => $renewal,
            'next_charge' => $renewal === 'auto' && in_array($state, ['active', 'past_due'], true) && $subscription->cancel_at === null
                ? $subscription->current_period_end?->toDateString()
                : null,
            'gateway' => $subscription?->collection === 'auto' ? $subscription->paymentMethod()?->gateway : null,
            'installs' => $kind === 'self_hosted' ? $this->installs($order) : null,
            'domain' => $kind === 'cloud' ? $order->installedDomains()->first() : null,
            'license_mode' => match (true) {
                $kind !== 'self_hosted' => null,
                $order->license_mode === 'File' => 'file',
                default => 'online',
            },
            'versions' => $kind === 'self_hosted' ? $this->versions($order) : [],
            // The Features column: the first few, and how many in all (the pop-up shows every one).
            'features' => $this->withFeatures ? (fn (array $all): array => ['top' => array_slice($all, 0, 3), 'count' => count($all)])($this->featureList($order)) : null,
        ];
    }

    /**
     * Each version the order's installs run, newest check-in first, and whether that install is active.
     *
     * @return list<array{version: string, active: bool}>
     */
    private function versions(Order $order): array
    {
        // Installs that never reported a version still count, as "—".
        return array_values(Installation::onePerPlace($order->licensedInstallations->where('product_id', $order->getRawOriginal('product')))
            ->unique(fn (Installation $install): string => (string) $install->version)
            ->map(fn (Installation $install): array => [
                'version' => $install->version ?: '—',
                'active' => $install->activity() === 'active',
            ])
            ->all());
    }

    /** @return array{used: int, limit: int} limit 0 = no limit */
    private function installs(Order $order): array
    {
        if (! array_key_exists((string) $order->number, $this->installs)) {
            $this->prime([$order]);
        }

        return $this->installs[(string) $order->number];
    }

    /**
     * Installs taking a slot (on the order's own product, as the order page counts them), and the
     * limit of the order's license.
     *
     * @param  \Illuminate\Support\Collection<int, License>  $licenses
     * @param  \Illuminate\Support\Collection<int, Installation>  $installs
     * @return array{used: int, limit: int}
     */
    private function count(Order $order, \Illuminate\Support\Collection $licenses, \Illuminate\Support\Collection $installs): array
    {
        $codes = $licenses->pluck('license_code')->filter()->all();

        return [
            'used' => self::places($installs->whereIn('license_code', $codes)
                ->where('product_id', $order->getRawOriginal('product'))),
            'limit' => (int) self::licenseFor($licenses, $order->serial_key)?->license_limit,
        ];
    }

    /**
     * How many places these installs are at: a domain whose server changed its IP is still one.
     *
     * @param  \Illuminate\Support\Collection<int, covariant Installation|\stdClass>  $installs
     */
    private static function places(\Illuminate\Support\Collection $installs): int
    {
        return $installs->unique(fn (Installation|\stdClass $row): string => $row->license_code.'|'.LicenseHelper::installationPlace($row->installation_domain, $row->installation_ip))->count();
    }

    /**
     * The license whose install limit the order has: the one its key names, else its first (a few
     * old orders carry several).
     *
     * @param  \Illuminate\Support\Collection<int, License>  $licenses  the order's, oldest first
     */
    private static function licenseFor(\Illuminate\Support\Collection $licenses, ?string $serialKey): ?License
    {
        return $licenses->firstWhere('license_code', $serialKey) ?? $licenses->first();
    }

    /**
     * Numbers of the orders whose every install slot is taken, by the same count as the Installs
     * column: installs on the order's own product, against its license's limit (0 = no limit).
     * Two grouped queries rather than a per-order subquery: orders.number is a number and
     * licenses.license_order_number text, so the join can't use its index.
     *
     * @return list<string>
     */
    public static function ordersWithAllInstallsUsed(): array
    {
        $used = \Illuminate\Support\Facades\DB::table('installations as i')
            ->join('licenses as l', 'l.license_code', '=', 'i.license_code')
            ->join('orders as o', fn ($join) => $join->on('o.number', '=', 'l.license_order_number')->on('o.product', '=', 'i.product_id'))
            ->get(['o.number', 'i.license_code', 'i.installation_domain', 'i.installation_ip'])
            ->groupBy('number')
            ->map(fn (\Illuminate\Support\Collection $installs): int => self::places($installs));

        $licenses = License::whereIn('license_order_number', $used->keys())
            ->orderBy('id')
            ->get(['license_order_number', 'license_code', 'license_limit'])
            ->groupBy('license_order_number');
        // Only an order with several licenses needs its key (stored encrypted) to tell which one.
        $several = $licenses->filter(fn ($group): bool => $group->count() > 1)->keys();
        $keys = $several->isEmpty() ? collect() : Order::whereIn('number', $several)->get(['number', 'serial_key'])->pluck('serial_key', 'number');

        return array_values($used->filter(function ($count, $number) use ($licenses, $keys): bool {
            $limit = (int) self::licenseFor($licenses->get($number, collect()), $keys->get($number))?->license_limit;

            return $limit > 0 && (int) $count >= $limit;
        })->keys()->map(fn ($number): string => (string) $number)->all());
    }

    /**
     * What the order includes, each as its name and value: number limits first (Agents 10, Storage
     * Unlimited), then features switched on (no value) or set (Region EU), then dates not ended
     * (Updates until …). Final values, as the order page shows them.
     *
     * @return list<array{label: string, value: string|null}>
     */
    public function featureList(Order $order): array
    {
        $owner = OrderFeatures::ownerOf($order);
        if ($owner === null) {
            return [];
        }

        $service = resolve(EntitlementService::class);
        $numbers = [];
        $others = [];
        foreach ($service->rows($owner) as $row) {
            $item = $row['item'];
            $value = $row['value'];
            if ($item->type === 'number' && ($value === null || (int) $value > 0)) {
                $numbers[] = ['label' => (string) $item->label, 'value' => $value === null ? (string) __('message.unlimited') : (string) (int) $value];
            } elseif ($item->type === 'boolean' && $value === true) {
                $others[] = ['label' => (string) $item->label, 'value' => null];
            } elseif (in_array($item->type, ['select', 'text'], true) && $value !== null && $value !== '') {
                $others[] = ['label' => (string) $item->label, 'value' => (string) $value];
            }
        }

        return [...$numbers, ...$others, ...$this->dateList($service, $owner)];
    }

    /**
     * The order's date features that have not ended, each as its name and end.
     *
     * @return list<array{label: string, value: string}>
     */
    private function dateList(EntitlementService $service, License|Subscription $owner): array
    {
        $dates = [];
        $today = today()->toDateString();
        foreach ($service->currentDates($owner) as $code => $end) {
            $day = $end === null ? null : substr($end, 0, 10); // a day: no timezone shift
            if ($day !== null && $day < $today) {
                continue; // ended
            }
            $label = $this->dateLabels()[$code] ?? $code;
            $dates[] = ['label' => $label, 'value' => $day === null ? (string) __('message.order_feature_no_end') : (string) __('message.order_feature_until', ['date' => $day])];
        }

        return $dates;
    }

    /** @return array<string, string> date features' names, by code (read once) */
    private function dateLabels(): array
    {
        return $this->dateLabels ??= Entitlement::where('type', 'date')->pluck('label', 'code')->map(fn ($label): string => (string) $label)->all();
    }
}
