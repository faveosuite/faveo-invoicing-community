<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Providers\RouteServiceProvider;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

/**
 * Registers the /v3 route mirror (normally only built when the request URL contains "v3/")
 * and issues Passport personal access tokens for tests.
 */
trait InteractsWithV3Api
{
    protected function registerV3Routes(): void
    {
        if (! file_exists(Passport::keyPath('oauth-private.key'))) {
            Artisan::call('passport:keys', ['--force' => true]);
        }

        (new RouteServiceProvider($this->app))->mapV3ApiRoutes();

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * @param  list<string>  $scopes
     */
    protected function issueToken(User $user, array $scopes = [], string $name = 'Billing'): string
    {
        return $user->createToken($name, $scopes)->accessToken;
    }

    /**
     * @return array<string, string>
     */
    protected function bearer(string $token): array
    {
        // A fresh guard per request, so the user/token resolved for an earlier request is not reused.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}
