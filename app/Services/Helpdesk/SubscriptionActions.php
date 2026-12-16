<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Enums\OrderAbility;
use App\Http\Controllers\License\LicensePermissionsController;
use App\Http\Controllers\Order\ExtendedOrderController;
use App\Model\Order\Order;
use App\Model\Product\Subscription;
use App\Services\Payment\AutoRenewalActivationService;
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

    private const PERMISSION_MAP = [
        'ends_at' => 'generateLicenseExpiryDate',
        'update_ends_at' => 'generateUpdatesxpiryDate',
        'support_ends_at' => 'generateSupportExpiryDate',
    ];

    public function __construct(
        private readonly AutoRenewalActivationService $autoRenewal,
        private readonly SubscriptionRenewalService $renewal,
    ) {
    }

    /**
     * Stops renewal: auto-renewal off and the gateway subscription cancelled. "end_of_term" keeps
     * access until the current end date; "now" also ends the licence today, which needs
     * helpdesk.allow_immediate_cancel.
     *
     * @return array{was_auto_renewing: bool, access_until: ?string}
     */
    public function cancel(Order $order, string $when): array
    {
        $subscription = $this->subscription($order);

        if ($when === 'now' && ! config('helpdesk.allow_immediate_cancel')) {
            throw new HelpdeskActionException('immediate_cancel_disabled', __('helpdesk.immediate_cancel_disabled'));
        }

        $autoRenewing = $subscription->autoRenewState() !== 'inactive';
        $endsAt = $subscription->ends_at ? Date::parse($subscription->ends_at) : null;
        $alreadyEnded = $endsAt === null || $endsAt->isPast();

        if (! $autoRenewing && ($when === 'end_of_term' || $alreadyEnded)) {
            throw new HelpdeskActionException('already_cancelled', __('helpdesk.already_cancelled'));
        }

        DB::transaction(function () use ($subscription, $autoRenewing, $when, $alreadyEnded): void {
            if ($autoRenewing) {
                $this->autoRenewal->deactivate($subscription, cancelAtGateway: true);
            }
            if ($when === 'now' && ! $alreadyEnded) {
                $fresh = $subscription->fresh() ?? $subscription;
                $fresh->ends_at = now();
                $fresh->save();
                $this->renewal->syncLicense($fresh);
            }
        });

        $fresh = $subscription->fresh() ?? $subscription;

        return ['was_auto_renewing' => $autoRenewing, 'access_until' => $this->iso($fresh->ends_at)];
    }

    /**
     * Pushes the chosen end dates out by $days, only for dates the product's licence type lets
     * staff set (the same check as "update-license-details").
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
                $date = Date::parse($subscription->$field)->addDays($days)->toDateTimeString();
                $this->renewal->setDate($subscription, $field, $date);
            }
        });

        $fresh = $subscription->fresh() ?? $subscription;
        $result = [];
        foreach ($fields as $field) {
            $result[$field] = $this->iso($fresh->$field);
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
     * The end dates staff may push out on this subscription: those its product's licence type lets
     * them set (as "update-license-details" checks) and that are set at all. The helpdesk offers
     * only these. Each product's permissions are read once per request.
     *
     * @return list<string>
     */
    public static function extendable(Subscription $subscription): array
    {
        $productId = (int) $subscription->product_id;
        $permissions = once(fn (): array => LicensePermissionsController::getPermissionsForProduct($productId));

        return array_values(array_filter(self::DATE_FIELDS, fn (string $field): bool => ($permissions[self::PERMISSION_MAP[$field]] ?? false) && ! blank($subscription->$field)));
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
