<?php

namespace App\Model\Payment;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property string $name
 * @property string $days
 * @property string $kind recurring|one_time|trial
 * @property int|null $interval_months
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Plan> $plans
 * @property-read int|null $plans_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period whereDays($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Period whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Period extends Model
{
    protected $table = 'periods';

    public const string RECURRING = 'recurring';

    /** Bought once: its days are only the updates window. */
    public const string ONE_TIME = 'one_time';

    public const string TRIAL = 'trial';

    protected $fillable = ['name', 'days', 'kind', 'interval_months'];

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['interval_months' => 'integer'];
    }

    /** How many months each renewal covers; null when the period does not renew. */
    public function intervalMonths(): ?int
    {
        return $this->kind === self::RECURRING ? ($this->interval_months ?? \App\Billing\Subscriptions\BillingPeriod::intervalMonths((int) $this->days)) : null;
    }

    public function plans(): mixed
    {
        return $this->belongstoMany(Plan::class, 'plans_periods_relation')->withTimestamps();
    }

    #[Override]
    public function delete(): bool
    {
        $this->plans()->detach();

        return (bool) parent::delete();
    }
}
