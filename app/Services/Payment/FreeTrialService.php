<?php

namespace App\Services\Payment;

use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\Http\Controllers\Tenancy\TenantController;
use App\Model\Common\FaveoCloud;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Services\EntitlementService;
use App\User;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The free trial, one flow for every product. The product's trial plan (pricing page) says whether
 * it has one and for how many days. Starting it places a free order the usual way, so the license
 * or cloud site, the expiry emails and the move to a paid option all work as for any order. A cloud
 * product also gets its site, on the domain the customer chose. One trial per customer and product.
 */
class FreeTrialService
{
    /**
     * @throws RuntimeException
     */
    public function trialPlan(Product $product): Plan
    {
        return Plan::query()->activeTrial()->where('product', $product->id)->first()
            ?? throw new RuntimeException(__('message.cannot_find_product'));
    }

    /**
     * @throws RuntimeException
     */
    public function checkEligibility(User $user, Product $product): void
    {
        if (self::used($user->id, $product->id)) {
            throw new RuntimeException(__('message.limit_is_up'));
        }
    }

    public static function used(int $userId, int $productId): bool
    {
        return DB::table('free_trial_allowed')->where('user_id', $userId)->where('product_id', $productId)->exists();
    }

    /**
     * @return array{order_id: int, cloud: array<string, mixed>|null}
     *
     * @throws RuntimeException
     */
    public function start(User $user, Product $product, ?string $domain = null): array
    {
        $plan = $this->trialPlan($product);
        $this->checkEligibility($user, $product);

        $cloud = in_array($product->id, cloudPopupProducts());
        $domain = $cloud ? $this->freeDomain((string) $domain) : '';

        // Committed before the site is made: the new tenant calls back to check its license from
        // another connection and can't see uncommitted rows. The trial is claimed in the same
        // transaction, under a lock on the customer, so two submits can't both pass the check.
        $order = DB::transaction(function () use ($user, $product, $plan, $domain): Order {
            User::whereKey($user->id)->lockForUpdate()->first();
            $this->checkEligibility($user, $product);
            DB::table('free_trial_allowed')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'domain' => $domain]);

            $unused = $domain === '' ? null : $this->unusedOrder($user, $plan);
            if ($unused instanceof Order) {
                $unused->invoices()->update(['cloud_domain' => $domain]);

                return $unused;
            }

            $invoice = Invoice::create([
                'user_id' => $user->id,
                'number' => random_int(11111111, 99999999),
                'date' => Date::now(),
                'grand_total' => 0,
                'status' => 'success',
                'currency' => getCurrencyForClient($user->country),
                'cloud_domain' => $domain !== '' ? $domain : null,
            ]);
            $this->createInvoiceItem($invoice, $product, $plan);

            // The cloud welcome email follows from the site; a download gets the order email.
            $order = (new OrderController)->executeOrder($invoice->id, notify: $domain === '')->firstWhere('product', $product->id);

            return $order instanceof Order ? $order : throw new RuntimeException(__('message.cannot_generate_freetrial_cloud_instance'));
        });

        $result = null;
        if ($cloud) {
            try {
                $result = $this->createSite($order, $domain);
            } catch (Throwable $e) {
                // No site: the customer may try again
                DB::table('free_trial_allowed')->where('user_id', $user->id)->where('product_id', $product->id)->delete();

                throw $e;
            }
            DB::table('free_trial_allowed')->where('user_id', $user->id)->where('product_id', $product->id)
                ->update(['domain' => $result['Free_trial_domain'] ?? $domain]);
        }

        return ['order_id' => $order->id, 'cloud' => $result];
    }

    /**
     * The name the customer chose for the cloud site, tidied; refused when empty or taken.
     *
     * @throws RuntimeException
     */
    private function freeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            throw new RuntimeException(__('message.domain_required'));
        }
        if (! new CloudExtraActivities(new Client, new FaveoCloud)->checkDomain($domain.'.'.cloudSubDomain())) {
            throw new RuntimeException(__('message.domain_taken'));
        }

        return $domain;
    }

    /** Its site failed a moment ago: the customer tries again on that order, instead of adding one more each time. */
    private function unusedOrder(User $user, Plan $plan): ?Order
    {
        return Order::where('client', $user->id)->where('product', $plan->product)->where('created_at', '>', now()->subDay())
            ->whereHas('subscription', fn ($q) => $q->where('plan_id', $plan->id)->where('is_deleted', 0))->latest('id')->get()
            ->first(fn (Order $o): bool => $o->installedDomains()->isEmpty());
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    private function createSite(Order $order, string $domain): array
    {
        $body = new TenantController(new Client, new FaveoCloud)
            ->createTenant(new Request(['orderNo' => $order->number, 'domain' => $domain]))
            ->getData(assoc: true);

        if (! ($body['success'] ?? false)) {
            $message = $body['message'] ?? '';
            throw new RuntimeException(is_string($message) && $message !== '' ? $message : __('message.cannot_generate_freetrial_cloud_instance'));
        }

        return $body['data'] ?? [];
    }

    private function createInvoiceItem(Invoice $invoice, Product $product, Plan $plan): InvoiceItem
    {
        $agents = EntitlementService::includedAgents($plan);
        $agents = $agents === null ? null : max(1, $agents); // 0 included would read as unlimited

        return InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'product_name' => $product->name,
            'product_id' => $product->id,
            'regular_price' => 0,
            'quantity' => 1,
            'tax_name' => 'null',
            'tax_percentage' => $plan->allow_tax,
            'subtotal' => 0,
            // No domain: a cloud site's name lives on invoice cloud_domain. On the item it would become
            // the license's domain lock and block moving the site to a custom domain later.
            'domain' => '',
            'plan_id' => $plan->id,
            'agents' => $agents,
        ]);
    }
}
