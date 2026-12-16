<?php

namespace Tests\Unit\Backend\Services;

use App\Services\DateRules;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DateRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-19 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_each_option_at_purchase(): void
    {
        $sub = '2027-11-19 10:00:00';
        $this->assertSame($sub, DateRules::ends(['ends' => 'subscription'], 'purchase', null, $sub));
        $this->assertSame('2027-02-19', DateRules::ends(['ends' => 'custom', 'every' => 3, 'unit' => 'month'], 'purchase', null, $sub));
        $this->assertSame('2027-03-31', DateRules::ends(['ends' => 'fixed', 'date' => '2027-03-31'], 'purchase', null, $sub));
        $this->assertNull(DateRules::ends(['ends' => 'never'], 'purchase', null, $sub));
    }

    public function test_a_custom_length_is_given_once_and_renewals_keep_it(): void
    {
        // A monthly plan with 1 year of updates: monthly renewals must not add a year each
        $year = ['ends' => 'custom', 'every' => 1, 'unit' => 'year'];
        $this->assertSame('2027-11-19', DateRules::ends($year, 'purchase', null, '2026-12-19 10:00:00'));
        $this->assertSame('2027-11-19', DateRules::ends($year, 'renewal', '2027-11-19', '2027-01-19 10:00:00'));
        $this->assertSame('2026-10-01', DateRules::ends($year, 'renewal', '2026-10-01', null)); // ended stays ended
        $this->assertSame('2027-11-19', DateRules::ends($year, 'renewal', null, null)); // never given: given now
        $this->assertSame('2027-11-19', DateRules::ends($year, 'change', '2027-06-01', null)); // a plan change starts it again
        // Same as subscription follows every renewal
        $this->assertSame('2027-01-19 10:00:00', DateRules::ends(['ends' => 'subscription'], 'renewal', '2026-12-19', '2027-01-19 10:00:00'));
    }

    public function test_a_one_time_plan_renewal_extends_a_custom_length(): void
    {
        $rule = ['ends' => 'custom', 'every' => 365, 'unit' => 'day'];

        $this->assertSame('2028-01-01', DateRules::ends($rule, 'renewal', '2027-01-01', null, renewalExtends: true));
        $this->assertSame('2027-11-19', DateRules::ends($rule, 'renewal', '2025-01-01', null, renewalExtends: true), 'lapsed: from today');
        $this->assertSame('2026-11-19', DateRules::ends($rule, 'renewal', '2026-11-19', null), 'a recurring plan keeps it');
    }

    public function test_options_are_validated(): void
    {
        $this->assertSame('{"ends":"custom","every":90,"unit":"day"}', DateRules::normalize(['ends' => 'custom', 'every' => '90', 'unit' => 'day', 'x' => 1]));
        $this->assertNull(DateRules::normalize(null));
        $this->assertFalse(DateRules::normalize(['ends' => 'custom', 'every' => 0, 'unit' => 'day']));
        $this->assertFalse(DateRules::normalize(['ends' => 'fixed', 'date' => 'soon']));
        $this->assertFalse(DateRules::normalize('{"ends":"weekly"}'));
        $this->assertFalse(DateRules::normalize(['ends' => 'month_end'])); // removed option
        $this->assertSame(['ends' => 'subscription'], DateRules::decode(null));
    }
}
