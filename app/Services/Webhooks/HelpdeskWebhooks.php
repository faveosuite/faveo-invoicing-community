<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Events\Organization\OrganizationChanged;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Product\Subscription;
use App\Model\Organization\Organization;
use App\Services\Organization\OrganizationPresenter;
use App\User;
use Illuminate\Support\Str;

/**
 * Builds the payload of each outbound event and hands it to the dispatcher. Called from model
 * observers, event listeners and the few business code paths that have no event of their own.
 * Payload builders run only when an endpoint listens to the event.
 */
class HelpdeskWebhooks
{
    /** Client fields whose change sends client.updated. */
    public const CLIENT_FIELDS = ['email', 'first_name', 'last_name', 'company', 'mobile', 'mobile_code', 'country'];

    public function __construct(private readonly WebhookDispatcher $dispatcher)
    {
    }

    public function invoiceCreated(Invoice $invoice): void
    {
        if (strtolower((string) $invoice->status) === 'success') {
            return;
        }

        $this->dispatcher->dispatch(WebhookEvents::INVOICE_CREATED, fn (): array => [
            'invoice' => WebhookPayloads::invoice($invoice),
        ] + WebhookPayloads::owner($invoice->user_id));
    }

    /**
     * invoice.paid once per invoice when it is fully paid; invoice.partially_paid on each move
     * into the partially paid state.
     */
    public function invoiceStatusChanged(Invoice $invoice): void
    {
        $status = strtolower((string) $invoice->status);

        if ($status === 'success') {
            if (! $this->listening(WebhookEvents::INVOICE_PAID) || ! $this->dispatcher->once('invoice.paid:'.$invoice->id)) {
                return;
            }

            $this->dispatcher->dispatch(WebhookEvents::INVOICE_PAID, function () use ($invoice): array {
                $payment = $invoice->payments()->latest('payments.id')->first();

                return [
                    'invoice' => WebhookPayloads::invoice($invoice),
                    'payment' => $payment ? WebhookPayloads::payment($payment) : null,
                ] + WebhookPayloads::owner($invoice->user_id);
            });

            return;
        }

        if ($status === 'partially paid') {
            $this->dispatcher->dispatch(WebhookEvents::INVOICE_PARTIALLY_PAID, fn (): array => [
                'invoice' => WebhookPayloads::invoice($invoice),
            ] + WebhookPayloads::owner($invoice->user_id));
        }
    }

    public function paymentFailed(?Invoice $invoice, ?Subscription $subscription, string $gateway, string $reason): void
    {
        $this->dispatcher->dispatch(WebhookEvents::PAYMENT_FAILED, function () use ($invoice, $subscription, $gateway, $reason): array {
            $order = $subscription?->order;
            $userId = $invoice->user_id ?? $subscription->user_id ?? $order->client ?? null;

            return [
                'invoice' => $invoice ? WebhookPayloads::invoice($invoice) : null,
                'order' => $order instanceof Order ? WebhookPayloads::order($order) : null,
                'gateway' => strtolower($gateway) ?: null,
                'reason' => Str::limit($reason, 255, ''),
            ] + WebhookPayloads::owner($userId);
        });
    }

    public function subscriptionRenewed(Subscription $subscription): void
    {
        $this->subscriptionEvent(WebhookEvents::SUBSCRIPTION_RENEWED, $subscription);
    }

    public function subscriptionCancelled(Subscription $subscription, string $cancelledBy, ?string $reason = null): void
    {
        $this->subscriptionEvent(WebhookEvents::SUBSCRIPTION_CANCELLED, $subscription, ['cancelled_by' => $cancelledBy, 'reason' => $reason]);
    }

    public function subscriptionExpiring(Subscription $subscription, int $threshold): bool
    {
        if (! $this->listening(WebhookEvents::SUBSCRIPTION_EXPIRING)
            || ! $this->dispatcher->once('subscription.expiring:'.$subscription->order_id.':'.$threshold.':'.substr((string) $subscription->ends_at, 0, 10))) {
            return false;
        }

        $this->subscriptionEvent(WebhookEvents::SUBSCRIPTION_EXPIRING, $subscription, ['threshold' => $threshold]);

        return true;
    }

    public function subscriptionExpired(Subscription $subscription): bool
    {
        if (! $this->listening(WebhookEvents::SUBSCRIPTION_EXPIRED)
            || ! $this->dispatcher->once('subscription.expired:'.$subscription->order_id.':'.substr((string) $subscription->ends_at, 0, 10))) {
            return false;
        }

        $this->subscriptionEvent(WebhookEvents::SUBSCRIPTION_EXPIRED, $subscription);

        return true;
    }

    public function ordersPlaced(Invoice $invoice): void
    {
        $orderIds = OrderInvoiceRelation::where('invoice_id', $invoice->id)->pluck('order_id');
        foreach (Order::whereIn('id', $orderIds)->get() as $order) {
            $this->dispatcher->dispatch(WebhookEvents::ORDER_CREATED, fn (): array => [
                'order' => WebhookPayloads::order($order),
                'subscription' => WebhookPayloads::subscription($order->subscription),
                'invoice' => WebhookPayloads::invoice($invoice),
            ] + WebhookPayloads::owner($order->client));
        }
    }

    /**
     * @param  list<string>  $changed
     */
    public function client(User $user, string $event, array $changed = []): void
    {
        if ($user->role === 'admin') {
            return;
        }

        $this->dispatcher->dispatch($event, fn (): array => [
            'client' => WebhookPayloads::client($user),
            'organizations' => WebhookPayloads::organizations($user),
            'changed' => $changed,
        ]);
    }

    public function organization(OrganizationChanged $change): void
    {
        $this->dispatcher->dispatch($change->type, function () use ($change): array {
            $org = $change->organization;
            $org->loadMissing(['domains', 'externalRefs']);
            // Loaded again: an update may have just changed who it is.
            $org->load(OrganizationPresenter::SALES_MANAGER);

            return [
                'organization' => [
                    'id' => $org->id,
                    'name' => $org->name,
                    'domains' => $org->domains->pluck('domain')->values()->all(),
                    'external_refs' => OrganizationPresenter::externalRefMap($org),
                    'sales_manager' => OrganizationPresenter::staff($org->salesManager),
                    'deleted' => $change->type === OrganizationChanged::DELETED,
                ],
                'member' => $change->member,
                'changed' => $change->changed,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function subscriptionEvent(string $event, Subscription $subscription, array $extra = []): void
    {
        $this->dispatcher->dispatch($event, function () use ($subscription, $extra): array {
            $order = Order::find($subscription->order_id);
            $fresh = $subscription->fresh() ?? $subscription;

            return [
                'order' => $order ? WebhookPayloads::order($order) : null,
                'subscription' => WebhookPayloads::subscription($fresh),
                ...array_filter($extra, fn ($v): bool => $v !== null),
            ] + WebhookPayloads::owner($order->client ?? $subscription->user_id);
        });
    }

    private function listening(string $event): bool
    {
        return $this->dispatcher->hasListeners($event);
    }
}
