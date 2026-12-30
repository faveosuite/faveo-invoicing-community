<?php

declare(strict_types=1);

namespace App\Billing\Payments;

use Illuminate\Support\Facades\Cache;
use App\Billing\Events\BillingEventType;
use App\Billing\Events\Recorder;
use App\Model\Order\Invoice;
use App\Model\Payment\PaymentAttempt;
use App\Model\Product\Subscription;
use App\Plugins\Payment\Contracts\RecurringPaymentGateway;
use App\Plugins\Payment\Dto\Customer;
use App\Plugins\Payment\Dto\SavedMethod;
use App\Plugins\Payment\Dto\SetupOptions;
use App\Plugins\Payment\Dto\SetupSession;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Services\Payment\PaymentService;
use App\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Saving, choosing and removing the cards and mandates billing charges renewals to. */
class PaymentMethodService
{
    public function __construct(private readonly PaymentService $payments, private readonly Recorder $events)
    {
    }

    public function start(User $user, string $gateway, SetupOptions $options): SetupSession
    {
        $session = $this->gateway($gateway)->startMethodSetup(self::customerOf($user), $this->customerRef($user, $gateway), $options);
        // Remember whose gateway customer this setup is for: complete() only accepts methods saved on it.
        if (isset($session->clientData['customer_ref'])) {
            Cache::put($this->setupKey($user, $gateway), (string) $session->clientData['customer_ref'], now()->addDay());
        }

        return $session;
    }

    /**
     * Saves what the customer just approved. The same method saved again is the same row.
     * $fromOwnCheckout: the reference is the customer's own checkout payment (server-side, already
     * verified for their invoice), so it needs no setup started here.
     */
    public function complete(User $user, string $gateway, string $reference, bool $fromOwnCheckout = false): PaymentMethod
    {
        $saved = $this->gateway($gateway)->completeMethodSetup($reference);
        $own = array_filter([Cache::get($this->setupKey($user, $gateway)), ...PaymentMethod::where('user_id', $user->id)
            ->where('gateway', strtolower($gateway))->pluck('gateway_customer_ref')->all()]);
        if (! $fromOwnCheckout && ! in_array($saved->customerRef, $own, true)) {
            throw new PaymentException('This payment method was not set up from your account.');
        }
        $method = $this->save($user, $gateway, $saved);
        // A failed renewal waiting for its next try is tried again with the new method now, not the one that failed.
        if (! $fromOwnCheckout && $method->off_session_capable) {
            $failed = Invoice::where('user_id', $user->id)->where('billing_reason', 'renewal')->owed()
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('payment_attempts')->whereColumn('payment_attempts.payable_id', 'invoices.id')
                    ->where('payment_attempts.payable_type', Invoice::class)->whereNotNull('payment_attempts.trigger')->where('payment_attempts.status', PaymentAttempt::FAILED));
            Subscription::where('user_id', $user->id)->where('collection', 'auto')->whereIn('id', $failed->select('subscription_id'))
                ->update(['payment_method_id' => $method->id]);
        }
        resolve(\App\Billing\Collections\RetryPolicy::class)->retryNowFor($user);

        return $method;
    }

    /**
     * The most a renewal mandate lets us charge at once: twice the renewal (room for price
     * and agent changes), rounded up to the 5 table at its second digit (₹92,835 → ₹95,000), at least the
     * ₹15,000 India charges without approval, at most ₹1 crore. Each gateway caps it further.
     */
    public static function mandateMaxFor(int $renewalMinor, string $currency): int
    {
        $unit = 10 ** \App\Plugins\Payment\Support\Money::decimals($currency);
        $major = 2 * $renewalMinor / $unit;
        $step = $major >= 100 ? 5 * 10 ** ((int) floor(log10($major)) - 1) : 5;
        $rounded = (int) round(ceil($major / $step - 1e-9) * $step * $unit);

        return min(1_000_000_000, max(strtoupper($currency) === 'INR' ? 1500000 : 0, $rounded));
    }

    /** Stores a method the gateway keeps for $user (one default per customer). */
    public function save(User $user, string $gateway, SavedMethod $saved): PaymentMethod
    {
        $key = strtolower($gateway);

        return DB::transaction(function () use ($user, $saved, $key): PaymentMethod {
            $taken = PaymentMethod::where('gateway', $key)->where('gateway_method_ref', $saved->methodRef)->where('user_id', '!=', $user->id)->exists();
            if ($taken) {
                throw new PaymentException('This payment method belongs to another account.');
            }
            $hasDefault = PaymentMethod::where('user_id', $user->id)->where('status', PaymentMethod::ACTIVE)->where('is_default', true)->lockForUpdate()->exists();
            $method = PaymentMethod::updateOrCreate(['gateway' => $key, 'gateway_method_ref' => $saved->methodRef], [
                'user_id' => $user->id,
                'type' => $saved->type,
                'gateway_customer_ref' => $saved->customerRef,
                'brand' => $saved->brand,
                'last4' => $saved->last4,
                'exp_month' => $saved->expMonth,
                'exp_year' => $saved->expYear,
                'mandate_ref' => $saved->mandateRef,
                'mandate_max_minor' => $saved->mandateMaxMinor,
                'mandate_currency' => $saved->mandateCurrency,
                'mandate_status' => $saved->mandateStatus,
                'mandate_expires_at' => $saved->mandateExpiresAt?->toDateString(),
                'off_session_capable' => $saved->offSessionCapable,
                'fingerprint' => $saved->fingerprint,
                'status' => PaymentMethod::ACTIVE,
            ]);
            $replacedDefault = $this->replaceCopies($method);
            if (! $hasDefault || $replacedDefault) {
                $method->update(['is_default' => true]);
            }

            return $method;
        });
    }

    /**
     * The same card saved again: its newer copy (latest expiry, fresh mandate) takes the old copies'
     * orders and they are dropped here only — a charge already sent on one still completes at the gateway.
     * Returns whether one of them was the default.
     */
    private function replaceCopies(PaymentMethod $method): bool
    {
        if ($method->fingerprint === null) {
            return false;
        }
        $copies = PaymentMethod::where('user_id', $method->user_id)->where('gateway', $method->gateway)->where('fingerprint', $method->fingerprint)
            ->whereKeyNot($method->id)->where('status', '!=', PaymentMethod::REMOVED)->lockForUpdate()->get();
        if ($copies->isEmpty()) {
            return false;
        }
        Subscription::whereIn('payment_method_id', $copies->modelKeys())->update(['payment_method_id' => $method->id]);
        PaymentMethod::whereKey($copies->modelKeys())->update(['status' => PaymentMethod::REMOVED, 'is_default' => false]);

        return $copies->contains('is_default', true);
    }

    public function setDefault(PaymentMethod $method): void
    {
        DB::transaction(function () use ($method): void {
            PaymentMethod::where('user_id', $method->user_id)->where('id', '!=', $method->id)->update(['is_default' => false]);
            $method->update(['is_default' => true]);
        });
    }

    /**
     * Forgets the method at the gateway and here. Subscriptions that charged it go back to manual
     * payment (pay link) until another method is chosen.
     */
    public function remove(PaymentMethod $method): void
    {
        try {
            $this->gateway($method->gateway)->removeMethod($method->gateway_customer_ref, $method->gateway_method_ref);
        } catch (PaymentException $e) {
            // Already gone there (removed in the gateway's dashboard): only our side is left to clean.
            if (! preg_match('/no such|not attached|does not exist|not found|deleted/i', $e->getMessage())) {
                throw $e;
            }
        }

        DB::transaction(function () use ($method): void {
            $method->update(['status' => PaymentMethod::REMOVED, 'is_default' => false]);
            $this->detachFromSubscriptions($method, 'method_removed');
        });
    }

    /** The gateway says the method can no longer be charged (expired card, mandate cancelled at the bank). */
    public function invalidate(string $gateway, string $methodRef, string $reason): void
    {
        DB::transaction(function () use ($gateway, $methodRef, $reason): void {
            $method = PaymentMethod::where('gateway', strtolower($gateway))->where('gateway_method_ref', $methodRef)->lockForUpdate()->first();
            if (! $method instanceof PaymentMethod || $method->status !== PaymentMethod::ACTIVE) {
                return;
            }
            $method->update(['status' => PaymentMethod::INVALID]);
            $this->events->record(BillingEventType::PaymentMethodInvalid, $method, ['reason' => $reason, 'label' => $method->label()]);
        });
    }

    /** @return Collection<int, PaymentMethod> active methods that stop working before $date */
    public function expiringBefore(CarbonInterface $date): Collection
    {
        return PaymentMethod::where('status', PaymentMethod::ACTIVE)->get()
            ->filter(fn (PaymentMethod $m): bool => ($until = $m->usableUntil()) !== null && $until->lt($date))
            ->values();
    }

    public static function customerOf(User $user): Customer
    {
        return new Customer(
            name: trim($user->first_name.' '.$user->last_name) ?: null,
            email: $user->email ?: null,
            phone: trim($user->mobile_code.$user->mobile) ?: null,
            line1: $user->address ?: null,
            city: $user->town ?: null,
            state: $user->state ?: null,
            postalCode: $user->zip ?: null,
            country: $user->country ?: null,
        );
    }

    private function detachFromSubscriptions(PaymentMethod $method, string $reason): void
    {
        Subscription::where('payment_method_id', $method->id)->lockForUpdate()->get()->each(function (Subscription $sub) use ($reason): void {
            $wasAuto = $sub->collection === 'auto';
            $sub->update(['payment_method_id' => null, 'collection' => 'manual']);
            if ($wasAuto) {
                $this->events->record(BillingEventType::AutoCollectDisabled, $sub, ['reason' => $reason]);
            }
        });
    }

    private function setupKey(User $user, string $gateway): string
    {
        return 'billing:setup-customer:'.$user->id.':'.strtolower($gateway);
    }

    /** The customer's existing reference at this gateway, so every saved method lives on one gateway customer. */
    private function customerRef(User $user, string $gateway): ?string
    {
        return PaymentMethod::where('user_id', $user->id)->where('gateway', strtolower($gateway))->latest('id')->value('gateway_customer_ref');
    }

    private function gateway(string $name): RecurringPaymentGateway
    {
        $gateway = $this->payments->manager()->gateway($name);
        if (! $gateway instanceof RecurringPaymentGateway) {
            throw new PaymentException("{$name} cannot keep payment methods.");
        }

        return $gateway;
    }
}
