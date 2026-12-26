<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Organization\OrganizationChanged;
use App\Events\OrderPlacedEvent;
use App\Services\Webhooks\HelpdeskWebhooks;

/**
 * order.created and organization.* webhooks from the existing domain events.
 */
class QueueHelpdeskWebhooks
{
    public function __construct(private readonly HelpdeskWebhooks $webhooks)
    {
    }

    public function handleOrderPlaced(OrderPlacedEvent $event): void
    {
        $this->webhooks->ordersPlaced($event->invoice);
    }

    public function handleOrganizationChanged(OrganizationChanged $event): void
    {
        $this->webhooks->organization($event);
    }
}
