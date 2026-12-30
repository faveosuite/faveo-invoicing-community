<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Billing\Subscriptions\SubscriptionActions as BillingActions;
use App\Enums\OrderAbility;
use App\Http\Controllers\Order\ExtendedOrderController;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\SubscriptionRenewalService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Subscription and licence actions for Helpdesk agents. Thin wrappers over the code paths the
 * admin panel already uses, with the limits the integration sets (config/helpdesk.php).
 */
final class SubscriptionActions
{
    public const DATE_FIELDS = ['ends_at', 'update_ends_at', 'support_ends_at'];

    /** The helpdesk's name for each date => the code SubscriptionRenewalService::setDate() knows it by. */
    private const DATE_CODES = ['ends_at' => 'license', 'update_ends_at' => 'updates', 'support_ends_at' => 'support'];

    public function __construct(
        private readonly BillingActions $billing,
        private readonly SubscriptionRenewalService $renewal,
    ) {
    }

    /**
     * Stops renewal. "end_of_term" turns auto-renewal off (the switch customers and admins have) and
     * keeps access until the current end date; "now" also ends the licence today and closes billing,
     * which needs helpdesk.allow_immediate_cancel.
     *
     * @return array{was_auto_renewing: bool, access_until: ?string}
     */
    public function cancel(Order $order, string $when): array
    {
        $subscription = $this->subscription($order);

        if ($when === 'now' && ! config('helpdesk.allow_immediate_cancel')) {
            throw new HelpdeskActionException('immediate_cancel_disabled', __('helpdesk.immediate_cancel_disabled'));
        }

        $autoRenewing = $subscription->collection === 'auto';
        $endsAt = $subscription->ends_at ? Date::parse($subscription->ends_at) : null;
        $alreadyEnded = $endsAt === null || $endsAt->isPast();

        if (! $autoRenewing && ($when === 'end_of_term' || $alreadyEnded)) {
            throw new HelpdeskActionException('already_cancelled', __('helpdesk.already_cancelled'));
        }

        DB::transaction(function () use ($order, $subscription, $autoRenewing, $when, $alreadyEnded): void {
            if ($autoRenewing) {
                $this->billing->disableAuto($subscription, 'helpdesk');
            }
            if ($when === 'now' && ! $alreadyEnded) {
                $fresh = $subscription->fresh() ?? $subscription;
                $fresh->ends_at = now();
                $fresh->save();
                $this->renewal->syncLicense($fresh);
                $this->billing->closeForOrder($order); // no renewal invoice or charge for an ended subscription
            }
        });

        $fresh = $subscription->fresh() ?? $subscription;

        return ['was_auto_renewing' => $autoRenewing, 'access_until' => $this->iso($fresh->ends_at)];
    }

    /**
     * Pushes the chosen end dates out by $days, only for dates the order has
     * (one that never ends has nothing to push out).
     *
     * @param  list<string>  $fields
     * @return array<string, ?string> field => new date
     */
    public function extend(Order $order, int $days, array $fields): array
    {
        $max = (int) config('helpdesk.max_extend_days', 90);
        if ($days < 1 || $days > $max) {
            throw new HelpdeskActionException('days_out_of_range', __('helpdesk.extend_days_range', ['max' => $max]), 412);
        }

        $subscription = $this->subscription($order);
        $extendable = self::extendable($subscription);

        $blocked = array_values(array_diff($fields, $extendable));
        if ($blocked !== []) {
            throw new HelpdeskActionException('field_not_permitted', __('helpdesk.extend_field_not_permitted', ['fields' => implode(', ', $blocked)]), 422, ['fields' => $blocked]);
        }

        DB::transaction(function () use ($subscription, $fields, $days): void {
            foreach ($fields as $field) {
                $date = Date::parse(self::date($subscription, $field))->addDays($days)->toDateTimeString();
                $this->renewal->setDate($subscription, self::DATE_CODES[$field], $date);
            }
        });

        $fresh = $subscription->fresh() ?? $subscription;
        $result = [];
        foreach ($fields as $field) {
            $result[$field] = $this->iso(self::date($fresh, $field));
        }

        return $result;
    }

    /**
     * Frees the licence for a new domain or server (policy "reissue": never for cloud orders).
     */
    public function reissue(Order $order): void
    {
        $access = Gate::inspect(OrderAbility::Reissue, $order);
        if ($access->denied()) {
            throw new HelpdeskActionException('reissue_not_allowed', (string) ($access->message() ?: __('message.no_permission_for_action')));
        }

        $response = resolve(ExtendedOrderController::class)->reissueLicense(new Request(['id' => $order->id]));
        if (($response->getData(true)['success'] ?? false) !== true) {
            throw new HelpdeskActionException('reissue_failed', __('message.sorry_something_wrong'), 500);
        }
    }

    /**
     * The end dates staff may push out on this subscription: those that are set. The helpdesk offers only these.
     *
     * @return list<string>
     */
    public static function extendable(Subscription $subscription): array
    {
        return array_values(array_filter(self::DATE_FIELDS, fn (string $field): bool => self::date($subscription, $field) !== null));
    }

    /** One of DATE_FIELDS: the subscription's own end, or when its updates / support feature ends. */
    public static function date(Subscription $subscription, string $field): ?Carbon
    {
        return $field === 'ends_at' ? $subscription->ends_at : $subscription->featureEnd(self::DATE_CODES[$field]);
    }

    /** active = charged by itself; pending = the bank has not confirmed the mandate; enabled = on, but paused by an admin switch. */
    public static function autoRenewState(Subscription $subscription): string
    {
        return match (true) {
            $subscription->collection !== 'auto' => 'inactive',
            $subscription->autoCollectionPaused() => 'enabled',
            $subscription->paymentMethod()?->mandate_status === 'pending' => 'pending',
            default => 'active',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function subscriptionSnapshot(Order $order): ?array
    {
        $subscription = $order->subscription()->first();

        return $subscription instanceof Subscription ? RecordPresenter::subscription($subscription) : null;
    }

    private function subscription(Order $order): Subscription
    {
        $subscription = $order->subscription()->first();
        if (! $subscription instanceof Subscription) {
            throw new HelpdeskActionException('no_subscription', __('message.no_order_exists_invoice'));
        }

        return $subscription;
    }

    private function iso(mixed $date): ?string
    {
        return blank($date) ? null : Carbon::parse($date)->toJSON();
    }
}
