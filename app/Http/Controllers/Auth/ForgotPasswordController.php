<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\Honeypot;
use App\Services\Notifier;
use App\User;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
    */

    use SendsPasswordResetEmails;

    /**
     * Send a reset link to the given user.
     *
     * Laravel's password broker creates and stores the (hashed) token, throttles repeat
     * requests per email and evens out response timing; we only send our own mail template.
     * The reply is the same whether or not the account exists (no account enumeration).
     * Per-IP limit: the 'forgot-password' throttle on the route.
     */
    public function sendResetLinkEmail(Request $request): JsonResponse
    {
        // No `exists` rule: the reply must not reveal whether an account exists.
        $this->validate($request,
            ['email' => 'required|email',
                'honeypot' => [new Honeypot],
            ],
            [
                'email.required' => __('validation.custom_email.required'),
                'email.email' => __('validation.custom_email.email'),
            ]);

        try {
            // A required email: it goes out even when email sending is switched off.
            Password::broker()->sendResetLink(['email' => $request->input('email')], function (User $user, string $token): void {
                $this->mailResetLink($user, $token);
            });
        } catch (\Throwable $throwable) {
            \Logger::exception($throwable);
        }

        return successResponse(__('validation.forgot_email_validation'));
    }

    private function mailResetLink(User $user, string $token): void
    {
        // Email in the link: tokens are stored hashed, so they're looked up by email.
        $url = route('password.reset', ['token' => $token, 'email' => $user->email]);

        Notifier::send('password_reset', $user, ['url' => $url, 'minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60)]);
    }
}
