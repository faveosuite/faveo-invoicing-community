<?php

declare(strict_types=1);

namespace App\Billing\Invoicing;

use App\Model\Payment\PlanPrice;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Support\Money;
use App\Services\EntitlementSalesService;
use App\Services\Payment\ProcessingFee;
use App\Traits\TaxCalculation;
use App\User;

/**
 * The one renewal price: what reminders show, what the renewal invoice says and what is charged.
 * Net = the plan's renewal price plus each extra that renews; tax on the net for the order's
 * owner; the gateway's processing fee on the taxed total (none when no gateway is known yet).
 */
class RenewalPricer
{
    public function __construct(private readonly EntitlementSalesService $sales)
    {
    }

    public function price(Subscription $sub, ?string $gateway): RenewalPrice
    {
        $user = User::find($sub->user_id) ?? throw new NoRenewalPrice('The subscription has no customer.');
        $details = userCurrencyAndPrice($user->id, $sub->plan);
        $planPrice = $details['plan'] ?? null;
        if (! $planPrice instanceof PlanPrice) {
            throw new NoRenewalPrice('The plan has no price in the customer\'s currency.');
        }
        $currency = (string) $details['currency'];

        $net = self::net((int) $sub->order_id, $planPrice);
        $tax = new class
        {
            use TaxCalculation;
        };
        $condition = $tax->calculateTax((int) $sub->product_id, (string) ($user->state ?? ''), (string) ($user->country ?? ''), customer: $user);
        $taxed = (float) rounding($tax->calculateTotal((string) $condition['value'], $net));
        $total = ProcessingFee::addTo($taxed, $gateway);

        $lines = [['label' => (string) $sub->plan?->name, 'quantity' => 1, 'amount_minor' => Money::toMinor($this->sales->planPrice($planPrice, 'renewal'), $currency)]];
        foreach ($this->sales->renewalExtras((int) $sub->order_id, $currency, $planPrice->plan) as $extra) {
            $lines[] = ['label' => (string) $extra['label'], 'quantity' => (int) $extra['quantity'],
                'amount_minor' => Money::toMinor($extra['unit_price'] * $extra['quantity'], $currency)];
        }

        $netMinor = Money::toMinor($net, $currency);
        $taxedMinor = Money::toMinor($taxed, $currency);
        $totalMinor = Money::toMinor($total, $currency);

        return new RenewalPrice(
            netMinor: $netMinor,
            taxMinor: $taxedMinor - $netMinor,
            feeMinor: $totalMinor - $taxedMinor,
            totalMinor: $totalMinor,
            currency: $currency,
            tax: ['name' => (string) $condition['name'], 'rate' => (string) $condition['value']],
            lines: $lines,
            feePercent: ProcessingFee::percent($gateway),
        );
    }

    /** Net renewal amount for an order at a plan price: plan renewal price plus renewing extras, never below 0. */
    public static function net(int $orderId, PlanPrice $planPrice): float
    {
        $sales = resolve(EntitlementSalesService::class);

        return max(0.0, $sales->planPrice($planPrice, 'renewal') + $sales->renewalCost($orderId, $planPrice->currency, $planPrice->plan));
    }
}
