<?php

declare(strict_types=1);

namespace App\Services\Payment\AutoRenewal;

use App\Http\Controllers\Order\BaseRenewController;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Plugins\Payment\Support\Money;
use App\Services\Payment\ProcessingFee;
use App\Traits\TaxCalculation;
use App\User;

/**
 * The one renewal price: what the gateway charges each period and what the renewal invoice shows.
 * Same order as an invoice: tax on the net price, then the gateway fee on the taxed total.
 */
final readonly class RenewalQuote
{
    public function __construct(
        public float $net,
        public float $taxRate,
        public float $taxAmount,
        public float $feePercent,
        public float $feeAmount,
        public float $total,
        public string $currency,
        public ?int $intervalMonths,
        public string $taxName = 'null',
        public string $taxLabel = '0%',
    ) {
    }

    /** Null when the plan has no price in the customer's currency. */
    public static function for(Order $order, Plan $plan, User $user, string $gateway): ?self
    {
        $details = userCurrencyAndPrice($user->id, $plan);
        if (empty($details['plan'])) {
            return null;
        }

        $tax = new class
        {
            use TaxCalculation;
        };
        $net = (float) (new BaseRenewController)->renewalCost($order->id, $details['plan']);
        $condition = $tax->calculateTax((int) $plan->product, (string) ($user->state ?? ''), (string) ($user->country ?? ''), customer: $user);
        $taxed = (float) rounding($tax->calculateTotal((string) $condition['value'], $net));
        $total = ProcessingFee::addTo($taxed, $gateway);

        return new self(
            net: $net,
            taxRate: $net > 0 ? round(($taxed - $net) / $net * 100, 4) : 0.0,
            taxAmount: round($taxed - $net, 2),
            feePercent: ProcessingFee::percent($gateway),
            feeAmount: round($total - $taxed, 2),
            total: $total,
            currency: (string) $details['currency'],
            intervalMonths: BillingInterval::months((int) $plan->days),
            taxName: (string) $condition['name'],
            taxLabel: (string) $condition['value'],
        );
    }

    public function totalMinor(): int
    {
        return Money::toMinor($this->total, $this->currency);
    }

    /** Stable key for reusing one gateway price per amount, interval and product. */
    public function priceKey(string $productName): string
    {
        return strtolower("{$this->currency}-{$this->totalMinor()}-{$this->intervalMonths}m-".substr(md5($productName), 0, 8));
    }

    /** @return array<string, float|int|string|null> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((float) $a['net'], (float) $a['taxRate'], (float) $a['taxAmount'], (float) $a['feePercent'], (float) $a['feeAmount'],
            (float) $a['total'], (string) $a['currency'], isset($a['intervalMonths']) ? (int) $a['intervalMonths'] : null,
            (string) ($a['taxName'] ?? 'null'), (string) ($a['taxLabel'] ?? '0%'));
    }
}
