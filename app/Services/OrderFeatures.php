<?php

namespace App\Services;

use App\License\Models\License;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Each order's final features, saved in order_features so the admin order list can filter by them.
 *
 * Only a copy for searching: the grants stay the real data, and every value here is worked out by
 * EntitlementService, as the order page and the list's feature columns show it. Rebuilt for an
 * order whenever its grants change, and for every order nightly (`orders:refresh-features`), which
 * also catches what changes with time alone: an admin change running out, a plugin installed on the
 * same website.
 */
class OrderFeatures
{
    public function __construct(private readonly EntitlementService $entitlements)
    {
    }

    /** Whose features an order has: its license, or its subscription when it has none. */
    public static function ownerOf(Order $order): License|Subscription|null
    {
        // As text, like the column: MySQL can't use its index for a number.
        return License::where('license_order_number', (string) $order->number)->orderBy('id')->first() ?? $order->subscription;
    }

    /**
     * Rebuilds the order the grants of this license or subscription belong to. Never fails the
     * change that called it: the copy is only for searching, and the nightly run mends it.
     */
    public function refreshFor(License|Subscription $owner): void
    {
        try {
            $order = match (true) {
                $owner instanceof Subscription => Order::find($owner->order_id),
                $owner->license_order_number !== null => Order::where('number', $owner->license_order_number)->first(),
                default => null,
            };
            if ($order !== null) {
                $this->refresh($order);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Rewrites one order's rows from its current features. */
    public function refresh(Order $order): void
    {
        $owner = self::ownerOf($order);
        $rows = $owner === null ? [] : $this->rowsFor($owner);

        DB::transaction(function () use ($order, $rows): void {
            DB::table('order_features')->where('order_id', $order->id)->delete();
            $now = now();
            DB::table('order_features')->insert(array_map(fn (array $row): array => [
                'order_id' => $order->id, ...$row, 'created_at' => $now, 'updated_at' => $now,
            ], $rows));
        });
    }

    /** Rebuilds every order. Returns how many were done. */
    public function refreshAll(): int
    {
        $count = 0;
        Order::query()->with('subscription')->chunkById(200, function ($orders) use (&$count): void {
            foreach ($orders as $order) {
                try {
                    $this->refresh($order);
                    $count++;
                } catch (Throwable $e) {
                    report($e); // one bad order doesn't stop the rest
                }
            }
        });

        return $count;
    }

    /**
     * @return list<array{code: string, value: string|null, number: int|null, has: bool, ends_at: string|null}>
     */
    private function rowsFor(License|Subscription $owner): array
    {
        $rows = [];
        foreach ($this->entitlements->rows($owner) as $row) {
            if ($row['item']->type === 'date') {
                continue; // dates come from the date grants, below
            }
            $value = $row['value'];
            $rows[] = [
                'code' => (string) $row['item']->code,
                'value' => match (true) {
                    $value === null => null,
                    is_bool($value) => $value ? '1' : '0',
                    default => mb_substr((string) $value, 0, 255),
                },
                'number' => $row['item']->type === 'number' && $value !== null ? max(0, (int) $value) : null,
                // On; more than 0 or unlimited (null); any value.
                'has' => match ($row['item']->type) {
                    'boolean' => $value === true,
                    'number' => $value === null || (int) $value > 0,
                    default => $value !== null && $value !== '',
                },
                'ends_at' => null,
            ];
        }
        // Date features: whether one has ended is read against today when searching.
        foreach ($this->entitlements->currentDates($owner) as $code => $end) {
            $rows[] = ['code' => (string) $code, 'value' => $end, 'number' => null, 'has' => true, 'ends_at' => $end];
        }

        return $rows;
    }
}
