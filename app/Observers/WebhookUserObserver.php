<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\Webhooks\HelpdeskWebhooks;
use App\Services\Webhooks\WebhookEvents;
use App\User;

/**
 * client.created / client.updated, so a connected helpdesk can keep its contacts and
 * organisation matching fresh. Staff accounts never produce these events.
 */
class WebhookUserObserver
{
    public function __construct(private readonly HelpdeskWebhooks $webhooks)
    {
    }

    public function created(User $user): void
    {
        $this->webhooks->client($user, WebhookEvents::CLIENT_CREATED);
    }

    public function updated(User $user): void
    {
        $changed = array_values(array_intersect(HelpdeskWebhooks::CLIENT_FIELDS, array_keys($user->getChanges())));
        if ($changed !== []) {
            $this->webhooks->client($user, WebhookEvents::CLIENT_UPDATED, $changed);
        }
    }
}
