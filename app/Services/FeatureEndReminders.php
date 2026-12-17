<?php

declare(strict_types=1);

namespace App\Services;

use App\Model\Product\Entitlement;
use App\Model\Product\Grant;
use App\Model\Product\Subscription;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an order loses on a given day: the subscription itself, or any of its date features
 * (updates, support, or whatever the admin defined). Orders the billing engine renews are left
 * out: it sends their renewal reminders itself.
 */
final class FeatureEndReminders
{
    /** @return array<int, list<string>> subscription id => labels of what ends on $date */
    public function endingOn(string $date): array
    {
        $ending = [];
        foreach ($this->eligible()->whereDate('ends_at', $date)->pluck('id') as $id) {
            $ending[(int) $id][] = __('message.email_subscription_access');
        }

        $labels = Entitlement::where('type', 'date')->pluck('label', 'code');
        $entitlements = resolve(EntitlementService::class);
        $planOf = $this->eligible()->pluck('plan_id', 'id');
        $rules = [];
        Grant::where('source', Grant::DATE)->whereDate('ends_at', $date)
            ->whereIn('subscription_id', $this->eligible()->select('id'))
            ->get(['subscription_id', 'code'])
            ->each(function (Grant $grant) use (&$ending, &$rules, $labels, $entitlements, $planOf): void {
                // A fixed date stays the same on renewal: there is nothing to renew, so no reminder.
                $planId = (int) ($planOf[$grant->subscription_id] ?? 0);
                $rule = ($rules[$planId] ??= $entitlements->dateRules($planId ?: null))[$grant->code] ?? null;
                if (($rule['ends'] ?? null) === 'fixed') {
                    return;
                }
                $label = (string) ($labels[$grant->code] ?? $grant->code);
                if (! in_array($label, $ending[(int) $grant->subscription_id] ?? [], true)) {
                    $ending[(int) $grant->subscription_id][] = $label; // a license copy and the order's own grant say the same thing once
                }
            });

        return $ending;
    }

    /** @return Builder<Subscription> live orders not renewed by the billing engine or an old gateway subscription */
    private function eligible(): Builder
    {
        return Subscription::query()->whereNull('current_period_end')->where('is_deleted', 0)
            ->where(fn ($q) => $q->whereNull('is_subscribed')->orWhere('is_subscribed', 0))
            ->whereHas('order', fn ($q) => $q->where('order_status', 'executed'));
    }
}
