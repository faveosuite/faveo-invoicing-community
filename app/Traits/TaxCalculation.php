<?php

namespace App\Traits;

use App\Model\Payment\TaxOption;
use App\Services\Tax\TaxService;
use Auth;
use Exception;
use Throwable;

/**
 * Backward-compatible adapter over the generic tax engine
 * (App\Services\Tax\*). The methods keep their original signatures and return
 * shapes so existing callers (cart, invoice, renewal, post-payment) work
 * unchanged, but all calculation now flows through TaxService / TaxEngine —
 * no India/GST hardcoding, real compound + inclusive support, and no integer
 * truncation of money.
 *
 * New code should depend on App\Services\Tax\TaxService directly.
 */
trait TaxCalculation
{
    /**
     * Resolve the tax condition for a product + customer location. Pass $customer whenever the customer is not the
     * logged-in user (cron, webhooks, admin): their zip, city and tax exemption come from it.
     *
     * @return array{name:string, type?:string, value:string}
     */
    public function calculateTax(int $productid, string $user_state = '', string $user_country = '', bool $taxCaluculationFromAdminPanel = false, ?object $customer = null): array
    {
        try {
            $user = $this->taxUserFromLocation($user_state, $user_country, $customer);

            return resolve(TaxService::class)->legacyCondition($productid, $user, $taxCaluculationFromAdminPanel); // @phpstan-ignore return.type
        } catch (Throwable $throwable) {
            resolve('log')->warning('calculateTax failed: '.$throwable->getMessage());

            return $taxCaluculationFromAdminPanel
                ? ['name' => 'null', 'value' => '0%']
                : ['name' => 'null', 'type' => 'tax', 'value' => '0%'];
        }
    }

    /**
     * Add tax to a total given a percentage label (e.g. "18%" or "9%,9%").
     * Honours the global "prices entered with tax" (inclusive) setting and,
     * unlike the old implementation, never truncates the amount to an integer.
     */
    public function calculateTotal(string $rate, int|float $total): float
    {
        try {
            $total = (float) $total;
            $option = TaxOption::find(1);

            // Prices already include tax — nothing to add on top.
            if ($option && (int) $option->inclusive === 1) {
                return $total;
            }

            $percent = $this->sumPercent($rate);

            return $total + ($total * $percent / 100);
        } catch (Throwable $throwable) {
            resolve('log')->warning($throwable->getMessage());

            throw new Exception($throwable->getMessage(), $throwable->getCode(), $throwable);
        }
    }

    /**
     * Tax amount for a single rate against a price. Retained for invoice
     * display helpers.
     */
    public static function taxValue(string $rate, int|float $price): int|float
    {
        try {
            if (! $rate || ! is_numeric($price)) { // @phpstan-ignore function.alreadyNarrowedType
                return 0;
            }

            $rate = floatval(str_replace('%', '', $rate));

            return $price * ($rate / 100);
        } catch (Throwable) {
            return 0;
        }
    }

    /** Sum a comma-separated percentage label into a single float. */
    private function sumPercent(string $rate): float
    {
        $percent = 0.0;
        foreach (explode(',', $rate) as $part) {
            $part = trim(str_replace('%', '', $part));
            if ($part !== '' && is_numeric($part)) {
                $percent += (float) $part;
            }
        }

        return $percent;
    }

    /**
     * Build the lightweight customer object the tax engine needs from a
     * state/country pair, with zip, city and exemption from $customer, else
     * the authenticated user.
     */
    private function taxUserFromLocation(string $state, string $country, ?object $customer = null): object
    {
        $customer ??= Auth::user();

        return (object) [
            'country' => $country,
            'state' => $state,
            'zip' => $customer->zip ?? '',
            'city' => $customer->city ?? $customer->town ?? '', // users keep their city in `town`
            'is_tax_exempt' => (bool) ($customer->is_tax_exempt ?? false),
        ];
    }
}
