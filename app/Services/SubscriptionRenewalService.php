<?php

namespace App\Services;

use App\Billing\Subscriptions\PeriodAdvancer;
use App\License\Models\License;
use App\License\Services\LicenseService;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\Webhooks\HelpdeskWebhooks;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            $current = $entitlements->currentDates($license instanceof License ? $license : $sub);
            $dates = $entitlements->dateEnds((int) $sub->plan_id, 'renewal', $licenseExpiry ? Date::parse($licenseExpiry)->toDateTimeString() : null, $current);
        }
        $sub->save();

        $this->syncLicenseServer($sub, $licenseExpiry, $dates);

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

        resolve(HelpdeskWebhooks::class)->subscriptionRenewed($sub);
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

    /**
     * Sets one date from the admin panel (null = never): 'license' is the subscription end, anything else a
     * date feature's code (updates, support, …). The license follows.
     */
    public function setDate(Subscription $sub, string $code, ?string $date): void
    {
        if ($code === 'license') {
            $sub->ends_at = $date !== null ? Date::parse($date) : null;
            $sub->save();
            $this->syncLicense($sub);
            // The billing period follows, or the engine would charge for time the admin already gave.
            resolve(PeriodAdvancer::class)->followManualRenewal($sub);

            return;
        }
        $license = License::where('license_order_number', Order::whereKey($sub->order_id)->value('number'))->first();
        resolve(EntitlementService::class)->setDate($license ?? $sub, $code, $date); // just this one: the others stay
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
        $oldEndsAt = $sub->ends_at;
        $oldEnd = $sub->ends_at ? Date::parse($sub->ends_at)->toDateString() : null;
        $new = $periodEnd->toDateTimeString();
        $newPeriod = $oldEnd === null || $periodEnd->toDateString() > $oldEnd;

        $license = $this->licenseService->findByCode((string) $sub->order?->serial_key);
        $entitlements = resolve(EntitlementService::class);
        $current = $entitlements->currentDates($license instanceof License ? $license : $sub);
        $dates = $newPeriod
            ? $entitlements->dateEnds((int) $sub->plan_id, 'renewal', $new, $current)
            // A resync to the same or an earlier end: only the dates that ended with the subscription follow it.
            : array_map(fn (): string => $new, array_filter($current, fn (?string $end): bool => $end !== null && $end === $oldEnd));
        $sub->ends_at = Date::parse($new);
        $sub->save();

        $moved = $oldEnd !== $periodEnd->toDateString() ? ['ends_at' => [$oldEnd, $periodEnd->toDateString()]] : [];
        $moved = array_replace($moved, $this->movedDates($current, $dates));

        // Dates that end with the subscription get the same grace on the license server.
        $graced = $licenseGraceDays !== null ? $periodEnd->copy()->addDays($licenseGraceDays)->toDateTimeString() : $new;
        $orderId = (int) $sub->order_id;
        DB::afterCommit(function () use ($sub, $graced, $dates, $license, $newPeriod, $orderId, $oldEndsAt): void {
            try {
                $this->syncLicenseServer($sub, $graced, $dates, strict: true);
            } catch (Throwable $throwable) {
                // Back to the old end, so the next try sees a new period again and does all of this.
                $sub->update(['ends_at' => $oldEndsAt]);

                throw $throwable;
            }
            // No license to deliver to (a service): the subscription keeps its dates itself.
            if ($dates !== [] && ! $license instanceof License) {
                resolve(EntitlementService::class)->writeDates($sub, $dates);
            }
            // Last, as in extendDates(): a changed agent count rewrites the license code the sync above looks up.
            if ($newPeriod) {
                $this->applyPendingReductions($orderId);
            }
        });

        return $moved;
    }

    /**
     * @param  array<string, string|null>  $current
     * @param  array<string, string|null>  $dates
     * @return array<string, array{0: ?string, 1: ?string}> code => [old, new], for the dates that change
     */
    private function movedDates(array $current, array $dates): array
    {
        $moved = [];
        foreach ($dates as $code => $end) {
            if (EntitlementService::day($end) !== ($current[$code] ?? null)) {
                $moved[$code] = [$current[$code] ?? null, EntitlementService::day($end)];
            }
        }

        return $moved;
    }

    private function applyPendingReductions(int $orderId): void
    {
        try {
            resolve(EntitlementSalesService::class)->applyPendingReductions($orderId);
        } catch (Throwable $throwable) {
            Logger::exception($throwable); // the renewal is paid and recorded; reductions can be applied by hand
        }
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
            'license_limit' => $limit,
        ]);
    }

    public function syncLicense(Subscription $sub, bool $strict = false): void
    {
        $this->syncLicenseServer($sub, $sub->ends_at, strict: $strict);
    }

    /**
     * A failure here is only logged by default: the caller may have just recorded a real gateway
     * charge (e.g. a renewal invoice marked paid), and a license problem must not undo that. The
     * billing events pass $strict: they are tried again, so for them the failure must show.
     *
     * @param  array<string, string|null>  $dates  new date feature ends to save as grants
     */
    private function syncLicenseServer(Subscription $sub, mixed $licenseExpiry, array $dates = [], bool $strict = false): void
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
                if ($subOrder->kind() !== 'service') {
                    Log::error('An order has no license to update', ['order' => $orderNo]);
                }

                return;
            }

            $this->licenseService->update($existingLicense->id, [
                'license_order_number' => $orderNo,
                'license_domain' => $ipAndDomain['domain'],
                'license_ip' => $ipAndDomain['ip'],
                'license_require_domain' => $ipAndDomain['requireDomain'],
                'license_expire_date' => $licenseExpiry ? Date::parse($licenseExpiry)->format('Y-m-d') : null,
            ]);
            if ($dates !== []) {
                resolve(EntitlementService::class)->writeDates($existingLicense, $dates);
            }
        } catch (Throwable $throwable) {
            Logger::exception($throwable);
            if ($strict) {
                throw $throwable;
            }
        }
    }
}
