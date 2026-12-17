<?php

namespace Tests\Concerns;

use App\Model\Product\Grant;
use App\Model\Product\Subscription;

/** Date features (updates, support, …) live in grants: tests give an order its dates here. */
trait GrantsFeatureDates
{
    /** @param  array<string, mixed>  $ends  code => end (null = never) */
    protected function featureDates(Subscription|int $subscription, array $ends): void
    {
        $id = $subscription instanceof Subscription ? $subscription->id : $subscription;
        foreach ($ends as $code => $end) {
            Grant::updateOrCreate(['subscription_id' => $id, 'license_id' => null, 'code' => $code, 'source' => Grant::DATE], ['ends_at' => $end]);
        }
    }
}
