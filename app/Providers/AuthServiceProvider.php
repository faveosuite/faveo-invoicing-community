<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Helpdesk\HelpdeskScopes;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Laravel\Passport\Passport;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     */
    protected $policies = [
        //
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // Scopes for Faveo Helpdesk connection tokens. No default scopes: tokens issued without
        // scopes (all existing ones) keep their full access.
        Passport::tokensCan(HelpdeskScopes::descriptions());
    }
}
