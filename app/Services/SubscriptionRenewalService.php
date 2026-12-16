<?php

namespace App\Services;

use App\Billing\Subscriptions\PeriodAdvancer;
use App\License\Models\License;
use App\License\Services\LicenseService;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Logger;
use Throwable;

class SubscriptionRenewalService
{
    public function __construct(private LicenseService $licenseService)
    {
    }

    /**
     * Renewing onto another plan of the product: the subscription takes it, the order gets that
     * plan's grants (on its license, or on the subscription for a service), and the license code
     * carries the new plan's agents after commit. Call before extendDates() so the dates follow
     * the new plan. Does nothing when the plan is unchanged.
     */
    public function changePlan(Subscription $sub, int $planId): void
    {
        if ($planId === (int) $sub->plan_id) {
            return;
        }
        $sub->plan_id = $planId;
        $sub->save();

        $license = License::where('license_order_number', Order::whereKey($sub->order_id)->value('number'))->first();
        resolve(EntitlementService::class)->grant($license ?? $sub, $planId);
        resolve(AgentCountService::class)->writeAfterCommit((int) $sub->order_id, allowUnlimited: true);
    }

    /**
     * Extend the subscription by the plan's days; each date feature (updates, support, …) then
     * renews as its plan sets it (DateRules). Then sync with the license server.
     *
     * @param  bool  $fromNowIfExpired  true for auto-renewal: if the date has already passed,
     *                                  extend from now() instead of the expired date.
     *                                  false for manual renewal: always extend from the stored date.
     */
    public function extendDates(Subscription $sub, int $days, bool $fromNowIfExpired = false): void
    {
        $licenseExpiry = $this->computeExpiry($sub->ends_at, $days, $fromNowIfExpired);
        $sub->ends_at = $licenseExpiry ? Date::parse($licenseExpiry) : null;

        $dates = [];
        $license = null;
        if ($days > 0) {
            $entitlements = resolve(EntitlementService::class);
            $license = $this->licenseService->findByCode((string) $sub->order?->serial_key);
            $current = [];
            foreach (LegacyDates::COLUMNS as $code => [, $column]) {
                $current[$code] = EntitlementService::day($sub->{$column});
            }
            $current = [...$current, ...$entitlements->currentDates($license instanceof License ? $license : $sub)];
            $dates = $entitlements->dateEnds((int) $sub->plan_id, 'renewal', $licenseExpiry ? Date::parse($licenseExpiry)->toDateTimeString() : null, $current);
            foreach (LegacyDates::forSubscription($dates) as $column => $end) {
                $sub->{$column} = $end !== null ? Date::parse($end) : null;
            }
        }
        $sub->save();

        $this->syncLicenseServer($sub, $licenseExpiry, $sub->update_ends_at, $sub->support_ends_at, $dates);

        // No license to deliver to (a service): the subscription keeps its dates itself.
        if ($dates !== [] && ! $license instanceof License) {
            resolve(EntitlementService::class)->writeDates($sub, $dates);
        }

        // A new period starts: extras the customer reduced or cancelled now take effect. Last,
        // because a changed agent count rewrites the license code the date sync above looks up.
        if ($days > 0) {
            resolve(EntitlementSalesService::class)->applyPendingReductions((int) $sub->order_id);
            // Renewed outside the billing engine: its period follows, so the engine never bills this period again.
            resolve(PeriodAdvancer::class)->followManualRenewal($sub);
        }
    }

    /** A subscription that never ends (no date) stays that way. */
    private function computeExpiry(mixed $currentDate, int $days, bool $fromNowIfExpired): ?string
    {
        if ($days <= 0 || ! $currentDate) {
            return $currentDate;
        }

        $date = Date::parse($currentDate);

        if ($fromNowIfExpired && $date->isPast()) {
            $date = now();
        }

        return $date->addDays($days)->toDateTimeString();
    }

    /** Sets one date (ends_at, update_ends_at or support_ends_at; null = never) from the admin panel and syncs the license. */
    public function setDate(Subscription $sub, string $field, ?string $date): void
    {
        $sub->$field = $date;
        $sub->save();

        $this->syncLicense($sub);
    }

    /**
     * Auto-renewal: the gateway's period end becomes the subscription end. A new period (the end moves later)
     * renews the plan's other dates by their rules and applies pending extra reductions, as a manual renewal
     * does; a resync to the same or an earlier end only moves the dates that followed the subscription end.
     * The license server gets the subscription end plus the grace (the gateway may still be retrying), after commit.
     *
     * @return array<string, array{0: ?string, 1: ?string}> field => [old, new], for what moved
     */
    public function setPeriodEnd(Subscription $sub, CarbonInterface $periodEnd, ?int $licenseGraceDays): array
    {
        $at = fn (string $field): ?string => $sub->{$field} ? Date::parse($sub->{$field})->toDateTimeString() : null;
        $fields = ['ends_at', 'update_ends_at', 'support_ends_at'];
        $before = array_combine($fields, array_map($at, $fields));
        $new = $periodEnd->toDateTimeString();
        $newPeriod = $before['ends_at'] === null || $new > $before['ends_at'];

        $sub->ends_at = Date::parse($new);
        $dates = [];
        $license = $this->licenseService->findByCode((string) $sub->order?->serial_key);
        if ($newPeriod) {
            $entitlements = resolve(EntitlementService::class);
            $current = [];
            foreach (LegacyDates::COLUMNS as $code => [, $column]) {
                $current[$code] = EntitlementService::day($sub->{$column});
            }
            $current = [...$current, ...$entitlements->currentDates($license instanceof License ? $license : $sub)];
            $dates = $entitlements->dateEnds((int) $sub->plan_id, 'renewal', $new, $current);
            foreach (LegacyDates::forSubscription($dates) as $column => $end) {
                $sub->{$column} = $end !== null ? Date::parse($end) : null;
            }
        } else {
            foreach (['update_ends_at', 'support_ends_at'] as $field) {
                if ($before[$field] !== null && $before[$field] === $before['ends_at']) {
                    $sub->{$field} = Date::parse($new);
                }
            }
        }
        $sub->save();

        $moved = [];
        foreach ($fields as $field) {
            if ($at($field) !== $before[$field]) {
                $moved[$field] = [$before[$field], $at($field)];
            }
        }

        // Dates that end with the subscription get the same grace on the license server.
        $licenseDate = fn (?string $date): ?string => $date !== null && $date === $new && $licenseGraceDays !== null
            ? $periodEnd->copy()->addDays($licenseGraceDays)->toDateTimeString()
            : $date;
        $licenseDates = [$licenseDate($new), $licenseDate($at('update_ends_at')), $licenseDate($at('support_ends_at'))];
        $orderId = (int) $sub->order_id;
        DB::afterCommit(function () use ($sub, $licenseDates, $dates, $license, $newPeriod, $orderId): void {
            $this->syncLicenseServer($sub, ...$licenseDates, dates: $dates);
            // No license to deliver to (a service): the subscription keeps its dates itself.
            if ($dates !== [] && ! $license instanceof License) {
                resolve(EntitlementService::class)->writeDates($sub, $dates);
            }
            // Last, as in extendDates(): a changed agent count rewrites the license code the sync above looks up.
            if ($newPeriod) {
                try {
                    resolve(EntitlementSalesService::class)->applyPendingReductions($orderId);
                } catch (Throwable $throwable) {
                    Logger::exception($throwable); // the renewal is paid and recorded; reductions can be applied by hand
                }
            }
        });

        return $moved;
    }

    public function updateInstallationLimit(Subscription $sub, int $limit): void
    {
        /** @var Order $order */
        $order = Order::find($sub->order_id);
        $ipAndDomain = LicenseService::parseIpAndDomain($order->domain);
        $existingLicense = $this->licenseService->findByCode($order->serial_key);

        if (! $existingLicense instanceof License) {
            return;
        }

        $this->licenseService->update($existingLicense->id, [
            'license_order_number' => $order->number,
            'license_domain' => $ipAndDomain['domain'],
            'license_ip' => $ipAndDomain['ip'],
            'license_require_domain' => $ipAndDomain['requireDomain'],
            'license_expire_date' => $sub->ends_at ? Date::parse($sub->ends_at)->format('Y-m-d') : $existingLicense->license_expire_date,
            'license_updates_date' => $sub->update_ends_at ? Date::parse($sub->update_ends_at)->format('Y-m-d') : $existingLicense->license_updates_date,
            'license_support_date' => $sub->support_ends_at ? Date::parse($sub->support_ends_at)->format('Y-m-d') : $existingLicense->license_support_date,
            'license_limit' => $limit,
        ]);
    }

    public function syncLicense(Subscription $sub): void
    {
        $this->syncLicenseServer(
            $sub,
            $sub->ends_at,
            $sub->update_ends_at,
            $sub->support_ends_at
        );
    }

    /**
     * Never lets a failure here propagate — by the time this runs, the caller
     * may have already recorded a real gateway charge (e.g. a renewal invoice
     * marked paid), and a license-server hiccup must not undo that.
     */
    /**
     * @param  array<string, string|null>  $dates  new date feature ends to save as grants
     */
    private function syncLicenseServer(Subscription $sub, mixed $licenseExpiry, mixed $updatesExpiry, mixed $supportExpiry, array $dates = []): void
    {
        try {
            /** @var Order $subOrder */
            $subOrder = $sub->order;
            $licenseCode = $subOrder->serial_key;
            $domain = $subOrder->domain;
            $orderNo = $subOrder->number;
            $ipAndDomain = LicenseService::parseIpAndDomain($domain);
            $existingLicense = $this->licenseService->findByCode($licenseCode);

            if (! $existingLicense instanceof License) {
                return;
            }

            $this->licenseService->update($existingLicense->id, [
                'license_order_number' => $orderNo,
                'license_domain' => $ipAndDomain['domain'],
                'license_ip' => $ipAndDomain['ip'],
                'license_require_domain' => $ipAndDomain['requireDomain'],
                'license_expire_date' => $licenseExpiry ? Date::parse($licenseExpiry)->format('Y-m-d') : null,
                'license_updates_date' => $updatesExpiry ? Date::parse($updatesExpiry)->format('Y-m-d') : null,
                'license_support_date' => $supportExpiry ? Date::parse($supportExpiry)->format('Y-m-d') : null,
            ]);
            if ($dates !== []) {
                resolve(EntitlementService::class)->writeDates($existingLicense, $dates);
            }
        } catch (Throwable $throwable) {
            Logger::exception($throwable);
        }
    }
}
