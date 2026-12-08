<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\UserRegisteredEvent;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\MergeGuestCartOnLogin;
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
    ];

    /**
     * Register any events for your application.
     */
    #[Override]
    public function boot(): void
    {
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
