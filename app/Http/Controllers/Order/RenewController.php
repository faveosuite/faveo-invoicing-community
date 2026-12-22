<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderAbility;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\AgentCountService;
use App\Services\Payment\PaymentReceipt;
use App\Services\Payment\PostPaymentService;
use App\Services\SubscriptionRenewalService;
use App\Traits\TaxCalculation;
use App\User;
use Auth;
use Exception;
use GuzzleHttp\Client;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Session;

class RenewController extends BaseRenewController
{
    use TaxCalculation;

    protected Subscription $sub;

    protected Plan $plan;

    protected Order $order;

    protected Invoice $invoice;

    protected InvoiceItem $item;

    protected Product $product;

    protected User $user;

    public function __construct()
    {
        $sub = new Subscription;
        $this->sub = $sub;

        $plan = new Plan;
        $this->plan = $plan;

        $order = new Order;
        $this->order = $order;

        $invoice = new Invoice;
        $this->invoice = $invoice;

        $item = new InvoiceItem;
        $this->item = $item;

        $product = new Product;
        $this->product = $product;

        $user = new User;
        $this->user = $user;
    }

    public function renew(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'plan' => ['required', 'integer'],
            'payment_method' => ['required', 'string'],
            'cost' => ['required', 'numeric'],
        ]);

        try {
            // Locked, so two admins renewing the same order go one after the other.
            return DB::transaction(function () use ($id, $request): JsonResponse {
                $sub = Subscription::where('order_id', $id)->lockForUpdate()->firstOrFail();
                $order = Order::findOrFail($id);

                // Same rule as the admin Renew button — see OrderPolicy::adminRenew.
                $access = Gate::inspect(OrderAbility::AdminRenew, $order);
                if ($access->denied()) {
                    return deniedResponse($access);
                }

                // Renewing twice can be right (a customer two years late), so the admin is asked, not refused.
                $recent = $request->boolean('renew_again') ? null : $order->renewedInLastDay();
                if ($recent instanceof Invoice) {
                    return errorResponse(__('message.renewed_recently', [
                        'number' => $recent->number,
                        'date' => $sub->termEndsAt()?->translatedFormat('M j, Y') ?? '—',
                    ]), 409, ['confirm_renew_again' => true]);
                }

                $this->renewBySubId(
                    $sub->id,
                    (int) $request->input('plan'),
                    $request->input('payment_method'),
                    (float) $request->input('cost'),
                    (string) $request->input('code', ''),
                );

                return successResponse(__('message.renewed_successfully'));
            });
        } catch (Exception $exception) {
            return errorResponse([$exception->getMessage()]);
        }
    }

    // Renew From admin panel
    public function renewBySubId(int $id, int $planid, string $payment_method, float|int $cost, string $code, bool $isAgentIncrease = true, ?int $agents = null): Subscription|InvoiceItem
    {
        try {
            /** @var Plan $plan */
            $plan = $this->plan->find($planid);
            $days = $plan->days;
            /** @var Subscription $sub */
            $sub = $this->sub->find($id);
            $currency = userCurrencyAndPrice($sub->user_id, $plan)['currency'];

            // All or nothing: dates extended with no invoice behind them (invoice creation
            // failed) would be extended again by a retry.
            return DB::transaction(function () use ($sub, $days, $id, $planid, $cost, $currency, $agents, $isAgentIncrease, $payment_method): Subscription|InvoiceItem {
                if ($isAgentIncrease) {
                    resolve(SubscriptionRenewalService::class)->changePlan($sub, $planid); // renewed onto another plan
                    resolve(SubscriptionRenewalService::class)->extendDates($sub, $days); // @phpstan-ignore argument.type
                }

                $invoice = $this->invoiceBySubscriptionId($id, $planid, $cost, $currency, $agents);

                if ($isAgentIncrease) {
                    if (! $invoice instanceof InvoiceItem || ! $invoice->invoice) {
                        throw new Exception(__('message.something_went_wrong'));
                    }

                    // Admin renew has already extended the dates above, so its invoice is settled
                    // here with the method the admin chose. Left pending, paying it later would run
                    // successRenew() and extend the dates a second time.
                    $payment = resolve(PostPaymentService::class)->recordPayment($invoice->invoice, $payment_method);
                    $payment && PaymentReceipt::send($payment);

                    return $sub;
                }

                return $invoice; // @phpstan-ignore return.type
            });
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    // Renewal from ClienT Panel
    public function successRenew(Invoice $invoice): void
    {
        try {
            $invoice->status = 'success';
            $invoice->save();

            $orderId = OrderInvoiceRelation::where('invoice_id', $invoice->id)->value('order_id');

            $newPlanId = InvoiceItem::where('invoice_id', $invoice->id)->value('plan_id');

            $sub = Subscription::where('order_id', $orderId)->firstOrFail();

            if ($newPlanId) {
                resolve(SubscriptionRenewalService::class)->changePlan($sub, (int) $newPlanId);
            }

            $days = Plan::findOrFail($sub->plan_id)->days;

            resolve(SubscriptionRenewalService::class)->extendDates($sub, (int) $days);
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    // Tuesday, June 13, 2017 08:06 AM

    public function getProductById(int $id): ?Product
    {
        try {
            $product = $this->product->where('id', $id)->first();
            if ($product) {
                return $product;
            }
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }

        return null;
    }

    public function getUserById(int $id): ?User
    {
        try {
            $user = $this->user->where('id', $id)->first();
            if ($user) {
                return $user;
            }
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }

        return null;
    }

    public function createOrderInvoiceRelation(int $orderid, int $invoiceid): void
    {
        try {
            $relation = new OrderInvoiceRelation;
            $relation->create([
                'order_id' => $orderid,
                'invoice_id' => $invoiceid,
            ]);
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function renewByClient(int $id, Request $request): JsonResponse
    {
        try {
            $request->validate(
                ['plan' => ['required']],
                ['plan.required' => __('validation.plan_renewal.plan_required')]
            );

            $planId = (int) $request->input('plan');
            $sub = Subscription::findOrFail($id);
            $order = Order::find($sub->order_id);
            if (! $order instanceof Order) {
                return errorResponse(__('message.unauthorized_action'), 403);
            }

            // Ownership, terminated order, deleted cloud instance, nothing to renew — see OrderPolicy::renew.
            $access = Gate::inspect(OrderAbility::Renew, $order);
            if ($access->denied()) {
                return deniedResponse($access);
            }

            // Only a plan the renew popup offers: same product, active, not a trial, priced in
            // the client's currency, same one-time/recurring kind. Any other id (another product's
            // cheap or free plan) would renew this license at that plan's price.
            /** @var User $authUser */
            $authUser = Auth::user();
            $oneTime = (bool) $sub->plan?->isOneTime();
            $plan = Plan::renewableFor((int) $order->product, $oneTime, getCurrencyForClient($authUser->country))->find($planId);
            if (! $plan instanceof Plan) {
                return errorResponse(__('message.renew_plan_not_allowed'), 422);
            }

            // Locked, so two requests at the same moment can't both find no unpaid invoice and each make one.
            return DB::transaction(function () use ($sub, $order, $plan, $planId, $authUser, $id, $request): JsonResponse {
                Subscription::whereKey($sub->id)->lockForUpdate()->first();

                // Already asked to renew on this plan and not paid yet — send them to that invoice.
                $existingUnpaidInvoice = $this->checkExistingUnpaidInvoice($sub, $planId);
                if ($existingUnpaidInvoice instanceof InvoiceItem) {
                    $this->saveAutoRenewChoice($request, (int) $existingUnpaidInvoice->invoice_id);

                    return successResponse(trans('message.existings_invoice'), ['invoice_id' => $existingUnpaidInvoice->invoice_id]);
                }

                // Any other unpaid invoice on the order (a renewal on another plan, an agent change)
                // must be settled or cancelled first — the same rule as admin renew. Otherwise plan A
                // then plan B left two renewal invoices, and paying both extended the dates twice.
                $unpaid = $order->latestUnpaidInvoice();
                if ($unpaid instanceof Invoice) {
                    return errorResponse(__('message.renew_blocked_unpaid_invoice', ['number' => $unpaid->number]));
                }

                $planDetails = userCurrencyAndPrice($authUser->id, $plan);
                $currency = $planDetails['currency'];
                $agents = resolve(AgentCountService::class)->total($order);
                $cost = $this->renewalCost((int) $sub->order_id, $planDetails['plan']);

                $items = $this->invoiceBySubscriptionId($id, $planId, $cost, $currency, $agents);
                $invoiceid = $items->invoice_id; // @phpstan-ignore property.notFound

                $this->saveAutoRenewChoice($request, (int) $invoiceid);

                return successResponse('', ['invoice_id' => $invoiceid]);
            });
        } catch (Exception $exception) {
            return errorResponse($exception->getMessage());
        }
    }

    /** "Turn on auto-renewal" in the renew pop-up, ticked or not this time: paying the invoice acts on it. */
    private function saveAutoRenewChoice(Request $request, int $invoiceId): void
    {
        if ($request->has('auto_renew_opt_in')) {
            $invoice = Invoice::findOrFail($invoiceId);
            $invoice->metadata = [...(array) $invoice->metadata, 'auto_renew_opt_in' => $request->boolean('auto_renew_opt_in')];
            $invoice->save();
        }
    }

    /**
     * The order's latest invoice when it is a still-pending RENEWAL on this plan. Agent-change
     * invoices also carry is_renewed=1 (metadata.type = agent_alteration) — handing one back here
     * made paying "the renewal" change agents instead.
     */
    private function checkExistingUnpaidInvoice(Subscription $subscription, int $planId): ?InvoiceItem
    {
        $invoiceId = Order::find($subscription->order_id)?->planInvoices()->where('invoices.status', '!=', 'void')->latest('invoices.id')->value('invoices.id');

        return InvoiceItem::where('invoice_id', $invoiceId)
            ->where('plan_id', $planId)
            ->whereHas('invoice', fn (Builder $query) => $query
                ->where('is_renewed', 1)
                ->where('status', 'pending')
                ->whereNull('metadata->type'))
            ->latest('id')
            ->first();
    }

    public function setSession(int $sub_id, int $planid): void
    {
        Session::put('subscription_id', $sub_id);
        Session::put('plan_id', $planid);
    }
}
