<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Model\Common\StatusSetting;
use App\Model\User\AccountActivate;
use App\Services\Notifier;
use App\User;
use Exception;

class BaseAuthController extends Controller
{
    public function sendActivation(mixed $email, mixed $method): void
    {
        $user = User::where('email', $email)->first();
        if (! $user) {
            throw new Exception(__('message.activation_link_sent'));
        }

        try {
            // One code per email: every send replaces the last, so the code emailed is always the one checked.
            $token = random_int(100000, 999999);
            AccountActivate::where('email', $email)->delete();
            AccountActivate::create(['email' => $email, 'token' => $token]);

            Notifier::send('verify_email', $user, ['otp' => $token]);
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    protected function userNeedVerified(User $user): bool
    {
        /** @var StatusSetting $setting */
        $setting = StatusSetting::first(['emailverification_status', 'msg91_status', 'mobileverification_status']);

        if ($setting->emailverification_status == 1 && $user->email_verified != 1) {
            return false;
        }

        if ($setting->mobileVerificationEnabled() && $user->mobile_verified != 1) {
            return false;
        }

        return $user->active == 1;
    }
}
