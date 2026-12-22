<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

/**
 * Events an endpoint can subscribe to ("*" subscribes to all of them).
 */
final class WebhookEvents
{
    public const INVOICE_CREATED = 'invoice.created';

    public const INVOICE_PAID = 'invoice.paid';

    public const INVOICE_PARTIALLY_PAID = 'invoice.partially_paid';

    public const PAYMENT_FAILED = 'payment.failed';

    public const SUBSCRIPTION_EXPIRING = 'subscription.expiring';

    public const SUBSCRIPTION_RENEWED = 'subscription.renewed';

    public const SUBSCRIPTION_EXPIRED = 'subscription.expired';

    public const SUBSCRIPTION_CANCELLED = 'subscription.cancelled';

    public const ORDER_CREATED = 'order.created';

    public const CLIENT_CREATED = 'client.created';

    public const CLIENT_UPDATED = 'client.updated';

    public const ORGANIZATION_CREATED = 'organization.created';

    public const ORGANIZATION_UPDATED = 'organization.updated';

    public const ORGANIZATION_DELETED = 'organization.deleted';

    public const ORGANIZATION_MEMBER_ADDED = 'organization.member_added';

    public const ORGANIZATION_MEMBER_REMOVED = 'organization.member_removed';

    /** Sent by "Send test"; not subscribable. */
    public const PING = 'ping';

    /**
     * @return array<string, string> event => description
     */
    public static function descriptions(): array
    {
        return [
            self::INVOICE_CREATED => 'An unpaid invoice was created',
            self::INVOICE_PAID => 'An invoice was paid in full',
            self::INVOICE_PARTIALLY_PAID => 'A payment covered part of an invoice',
            self::PAYMENT_FAILED => 'A gateway payment attempt failed',
            self::SUBSCRIPTION_EXPIRING => 'A subscription ends in 30, 7 or 1 days',
            self::SUBSCRIPTION_RENEWED => 'A subscription was renewed',
            self::SUBSCRIPTION_EXPIRED => 'A subscription ended',
            self::SUBSCRIPTION_CANCELLED => 'Renewal of a subscription was cancelled',
            self::ORDER_CREATED => 'An order was placed and paid',
            self::CLIENT_CREATED => 'A client account was created',
            self::CLIENT_UPDATED => 'A client\'s name, e-mail, company, phone or country changed',
            self::ORGANIZATION_CREATED => 'An organisation was created',
            self::ORGANIZATION_UPDATED => 'An organisation was updated',
            self::ORGANIZATION_DELETED => 'An organisation was deleted',
            self::ORGANIZATION_MEMBER_ADDED => 'A client was added to an organisation',
            self::ORGANIZATION_MEMBER_REMOVED => 'A client was removed from an organisation',
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::descriptions());
    }
}
