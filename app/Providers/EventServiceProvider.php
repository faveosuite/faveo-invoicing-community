<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\Organization\OrganizationChanged;
use App\Events\OrderPlacedEvent;
use App\Events\UserRegisteredEvent;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\MergeGuestCartOnLogin;
use App\Listeners\QueueHelpdeskWebhooks;
use App\Model\Order\Invoice;
use App\Observers\WebhookInvoiceObserver;
use App\Observers\WebhookUserObserver;
use App\Services\Webhooks\WebhookDispatcher;
use App\User;
use App\Listeners\SyncUserToPipedrive;
use App\Services\AccountEmails;
use App\Services\JobFailedAlert;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Override;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     */
    protected $listen = [
        Login::class => [
            MergeGuestCartOnLogin::class,
            LogSuccessfulLogin::class,
        ],
        UserRegisteredEvent::class => [
            SyncUserToPipedrive::class,
        ],
        // Outbound webhooks (Helpdesk integration).
        OrderPlacedEvent::class => [
            QueueHelpdeskWebhooks::class.'@handleOrderPlaced',
        ],
        OrganizationChanged::class => [
            QueueHelpdeskWebhooks::class.'@handleOrganizationChanged',
        ],
    ];

    /**
     * Register any events for your application.
     */
    #[Override]
    public function boot(): void
    {
        $this->app->singleton(WebhookDispatcher::class);

        Invoice::observe(WebhookInvoiceObserver::class);
        User::observe(WebhookUserObserver::class);

        Event::listen(UserRegisteredEvent::class, [AccountEmails::class, 'registered']);
        Event::listen(JobFailed::class, [JobFailedAlert::class, 'handle']);
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     *
     * @return bool
     */
    #[Override]
    public function shouldDiscoverEvents()
    {
        return false;
    }
}
