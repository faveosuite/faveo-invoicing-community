<?php

namespace App\Policies;

use App\Enums\AutoRenewalStatus;
use App\Enums\OrderAbility;
use App\Model\Common\Setting;
use App\Model\Order\Order;
use App\Model\Payment\AutoRenewal;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\EntitlementService;
use App\Services\Payment\AutoRenewal\AutoRenewalManager;
use App\User;
use Illuminate\Auth\Access\Response;

/**
 * The one place that decides what a customer may do with an order. Order pages
 * show or hide their action buttons from these rules, and the endpoints behind
 * those buttons enforce the same rules — so a hidden button is also a refused request.
 * Call it through Gate with an {@see OrderAbility} case; each case names a method here.
 */
class OrderPolicy
{
    /** Refusal code on adminRenew: the order is renewable, just not right now — show the reason. */
    public const RENEW_BLOCKED = 'renew_blocked';

    public function renew(User $user, Order $order): Response
    {
        $subscription = $order->subscription;

        return match (true) {
            ! $this->owns($user, $order) => Response::denyWithStatus(403, __('message.unauthorized_action')),
            $this->isTerminated($order) => Response::deny(__('message.plan_change_order_terminated')),
            ! $subscription instanceof Subscription || ! $subscription->canRenew() => Response::deny(__('message.no_permission_for_action')),
            (bool) $subscription->is_deleted => Response::deny(__('message.cloud_instance_deleted_no_renew')),
            AutoRenewal::liveV2For($order->id) => Response::deny(AutoRenewal::LIVE_V2_MESSAGE),
            default => Response::allow(),
        };
    }

    /**
     * Admin renew. A terminated order (renewed on its replacement) or one where nothing
     * expires is simply not renewable; a deleted instance or an unpaid invoice blocks it for
     * now, with {@see RENEW_BLOCKED} so the admin pages show the reason instead of hiding it.
     */
    public function adminRenew(User $user, Order $order): Response
    {
        $subscription = $order->subscription;

        if ($user->role !== 'admin') {
            return Response::denyWithStatus(403, __('message.unauthorized_action'));
        }

        if ($this->isTerminated($order) || ! $subscription instanceof Subscription || ! $subscription->canRenew()) {
            return Response::deny(__('message.no_permission_for_action'));
        }

        $reason = $order->renewBlockedReason();

        return $reason === null ? Response::allow() : Response::deny($reason, self::RENEW_BLOCKED);
    }

    /**
     * Turn on auto-renewal: the renew rule, with a gateway this customer is actually offered. A setup still
     * waiting for the customer's approval ("Finish turning on") is let through: only a live one blocks it.
     */
    public function enableAutoRenew(User $user, Order $order, string $gateway): Response
    {
        $renew = $this->renew($user, $order);
        $waitingForApproval = $renew->message() === AutoRenewal::LIVE_V2_MESSAGE
            && AutoRenewal::where('order_id', $order->id)->where('status', AutoRenewalStatus::SettingUp->value)->exists()
            && ! AutoRenewal::where('order_id', $order->id)->live()->exists();
        if ($renew->denied() && ! $waitingForApproval) {
            return $renew;
        }

        if (! in_array($gateway, AutoRenewalManager::gatewaysFor((string) $user->country), true)) {
            return Response::deny(__('message.no_permission_for_action'));
        }

        $eligibility = resolve(AutoRenewalManager::class)->eligibility($order, $gateway);

        return $eligibility->allowed ? Response::allow() : Response::denyWithStatus(422, (string) $eligibility->reason);
    }

    /** Downloads for the order as a whole; which releases fall inside them is {@see downloadVersion}. */
    public function download(User $user, Order $order): Response
    {
        $product = $order->productRelation;

        return match (true) {
            ! $this->owns($user, $order) && $user->role !== 'admin' => Response::denyWithStatus(403, __('message.no_permission_for_action')),
            $this->isTerminated($order) => Response::deny(__('message.no_permission_for_action')),
            // Cloud is hosted for the client; the self-hosted build is never theirs to download,
            // whatever the product's Downloadable setting says.
            $this->isCloud($order) => Response::deny(__('message.no_permission_for_action')),
            ! $product?->downloadable => Response::deny(__('message.no_permission_for_action')),
            ! $order->subscription instanceof Subscription => Response::deny(__('message.no_order_exists_invoice')),
            // "Keep old downloads" off: everything stops once the updates period is over.
            $this->updatesEnded($order) && ! $product->keep_old_downloads => Response::deny(__('message.renew_subscription_download')),
            default => Response::allow(),
        };
    }

    /** One release: only those that came out before the updates period ended. */
    public function downloadVersion(User $user, Order $order, ?string $releasedAt): Response
    {
        $download = $this->download($user, $order);
        if ($download->denied()) {
            return $download;
        }

        $updatesEnd = $this->updatesEnd($order);

        return $updatesEnd === null || ($releasedAt && strtotime($releasedAt) < strtotime($updatesEnd))
            ? Response::allow()
            : Response::deny(__('message.renew_subscription_download'));
    }

    /** Deploy hands out the same files as download, so it never allows more. */
    public function deploy(User $user, Order $order): Response
    {
        if (! Setting::where('id', 1)->value('deployment_enabled')) {
            return Response::deny(__('message.no_permission_for_action'));
        }

        // A plugin isn't a standalone app — it goes on top of an install, so there's nothing to deploy.
        if ($order->productRelation?->product_type === 'addon') {
            return Response::deny(__('message.no_permission_for_action'));
        }

        return $this->download($user, $order);
    }

    public function deleteCloud(User $user, Order $order): Response
    {
        return match (true) {
            ! $this->owns($user, $order) => Response::denyWithStatus(403, __('message.unauthorized_action')),
            ! $this->isCloud($order) => Response::deny(__('message.no_permission_for_action')),
            $this->isTerminated($order) => Response::deny(__('message.no_permission_for_action')),
            (bool) $order->subscription?->is_deleted => Response::deny(__('message.no_permission_for_action')),
            default => Response::allow(),
        };
    }

    /**
     * Reissue the license (frees it for a new domain/server). Never for cloud — the license is
     * bound to the cloud instance, so moving it would cut the instance off — nor for a service
     * order, which has no license to free. Otherwise admins
     * may for any order; a customer only for their own live order.
     */
    public function reissue(User $user, Order $order): Response
    {
        $admin = $user->role === 'admin';

        return match (true) {
            ! $admin && ! $this->owns($user, $order) => Response::denyWithStatus(403, __('message.reissue_license_invalid_modification_data')),
            $order->kind() !== 'self_hosted', ! $admin && $this->isTerminated($order) => Response::deny(__('message.no_permission_for_action')),
            default => Response::allow(),
        };
    }

    /**
     * The offline license file — download, server binding, add-on files. Only for licensed
     * self-hosted orders set to file mode; the owner (not once terminated) or an admin acting for them.
     */
    public function useLicenseFile(User $user, Order $order): Response
    {
        $admin = $user->role === 'admin';

        return match (true) {
            ! $admin && ! $this->owns($user, $order) => Response::denyWithStatus(403, __('message.access_denied')),
            $order->license_mode !== 'File', $order->kind() !== 'self_hosted' => Response::deny(__('message.no_permission_for_action')),
            ! $admin && $this->isTerminated($order) => Response::deny(__('message.no_permission_for_action')),
            default => Response::allow(),
        };
    }

    /** Base rule for every cloud setting: the customer's own live cloud instance. */
    public function manageCloud(User $user, Order $order): Response
    {
        return match (true) {
            ! $this->owns($user, $order) => Response::denyWithStatus(403, __('message.unauthorized_action')),
            ! $this->isCloud($order) => Response::deny(__('message.no_permission_for_action')),
            $this->isTerminated($order) => Response::deny(__('message.plan_change_order_terminated')),
            ! $order->subscription instanceof Subscription || (bool) $order->subscription->is_deleted => Response::deny(__('message.no_permission_for_action')),
            default => Response::allow(),
        };
    }

    /** Switch to another plan — only one the client's plan list offers ({@see Plan::cloudPlanChangeOptions}). */
    public function changeCloudPlan(User $user, Order $order, int $planId): Response
    {
        $base = $this->changeCloud($user, $order);
        if ($base->denied()) {
            return $base;
        }

        $product = $order->productRelation;

        return $product instanceof Product && Plan::query()->cloudPlanChangeOptions($product)->whereKey($planId)->exists()
            ? Response::allow()
            : Response::deny(__('message.no_permission_for_action'));
    }

    /** A live cloud order with no unpaid change invoice — one change at a time. */
    public function changeCloud(User $user, Order $order): Response
    {
        $base = $this->manageCloud($user, $order);
        if ($base->denied()) {
            return $base;
        }

        $pending = $order->pendingCloudChangeInvoice();
        if ($pending !== null) {
            return Response::deny(__('message.order_change_invoice_pending', ['number' => $pending]));
        }

        // An unpaid renewal paid after the change would land on the replaced order.
        $unpaid = $order->latestUnpaidInvoice();

        return $unpaid === null
            ? Response::allow()
            : Response::deny(__('message.order_renewal_invoice_pending', ['number' => $unpaid->number]));
    }

    private function owns(User $user, Order $order): bool
    {
        return (int) $order->client === (int) $user->id;
    }

    private function isCloud(Order $order): bool
    {
        return in_array($order->getRawOriginal('product'), cloudPopupProducts());
    }

    private function isTerminated(Order $order): bool
    {
        return strcasecmp((string) $order->order_status, 'Terminated') === 0;
    }

    /** @var \WeakMap<Order, string|null>|null downloads end per loaded order: a release list checks the same order once per row */
    private static ?\WeakMap $updatesEnds = null;

    /** When downloads stop (the end of the date the product limits them by), or null for no limit or while in the auto-renewal grace. */
    private function updatesEnd(Order $order): ?string
    {
        self::$updatesEnds ??= new \WeakMap;
        if (! self::$updatesEnds->offsetExists($order)) {
            self::$updatesEnds[$order] = resolve(EntitlementService::class)->downloadsEndAt($order)?->toDateTimeString();
        }
        $end = self::$updatesEnds[$order];

        // Past the date but the auto-renewal charge is on its way: same rule as the other download paths.
        return $end !== null && strtotime($end) < time() && $order->subscription?->inAutoRenewalGrace() ? null : $end;
    }

    private function updatesEnded(Order $order): bool
    {
        $end = $this->updatesEnd($order);

        return $end !== null && strtotime($end) < time();
    }
}
