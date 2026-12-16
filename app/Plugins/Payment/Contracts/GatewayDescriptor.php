<?php

declare(strict_types=1);

namespace App\Plugins\Payment\Contracts;

/**
 * How a gateway differs from the others where the application has to care: how its checkout
 * opens in the browser and how its webhooks are signed and identified. The application asks
 * the gateway instead of comparing gateway names.
 */
interface GatewayDescriptor
{
    /** 'card_element' (card fields in our page, confirmed with a client secret) or 'hosted_checkout' (the gateway's own popup/page). */
    public function checkoutFlow(): string;

    /** The request header carrying the webhook signature. */
    public function webhookSignatureHeader(): string;

    /** The request header carrying the event id, or null when the id is in the payload. */
    public function webhookEventIdHeader(): ?string;

    /**
     * The id the gateway gives this webhook event ('' when it has none; the caller then uses a hash of the body).
     *
     * @param  array<mixed>  $payload
     */
    public function webhookEventId(array $payload, ?string $headerValue): string;
}
