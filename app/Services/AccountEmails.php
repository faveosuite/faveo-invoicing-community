<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\UserRegisteredEvent;
use App\Model\Common\Country;
use App\Model\Common\StatusSetting;
use App\User;

/** The account and security emails, sent from the one place each change goes through. */
final class AccountEmails
{
    /** After a user row is saved: tell them when their password, email or two-step verification changed. */
    public static function changed(User $user): void
    {
        $date = getTimeInLoggedInUserTimeZone(now()->toDateTimeString(), systemDateTimeFormat().' T');

        if ($user->wasChanged('password') && $user->getOriginal('password')) {
            Notifier::send('password_changed', $user, ['date' => $date]);
        }

        $oldEmail = (string) $user->getOriginal('email');
        if ($user->wasChanged('email') && $oldEmail !== '') {
            // to the old address: if someone else changed it, that's where the owner still reads mail
            Notifier::send('email_changed', $oldEmail, [
                'name' => e(trim($user->first_name.' '.$user->last_name)),
                'new_email' => e((string) $user->email),
                'date' => $date,
            ], ['language' => $user->language, 'to_name' => trim($user->first_name.' '.$user->last_name)]);
        }

        if ($user->wasChanged('is_2fa_enabled')) {
            Notifier::send('two_factor_changed', $user, ['state' => $user->is_2fa_enabled ? 'on' : 'off', 'date' => $date]);
        }
    }

    /**
     * A new sign-up (trigger "register") or a sign-up that just finished verifying ("verify"):
     * the admin hears about the sign-up, the customer gets the welcome once the account is ready.
     */
    public static function registered(UserRegisteredEvent $event): void
    {
        $user = $event->user;

        if ($event->trigger === 'register') {
            Notifier::send('new_signup', null, [
                'email' => e((string) $user->email),
                'details' => EmailLayout::details([
                    __('message.name') => trim($user->first_name.' '.$user->last_name),
                    __('message.email') => $user->email,
                    __('message.company') => $user->company,
                    __('message.country') => Country::where('country_code_char2', $user->country)->value('country_name') ?? $user->country,
                ]),
                'url' => url('admin/users/'.$user->id),
            ]);
        }

        if ($event->trigger === 'verify' || self::verified($user)) {
            Notifier::send('welcome', $user, ['url' => url('my-orders')]);
        }
    }

    private static function verified(User $user): bool
    {
        $setting = StatusSetting::first();

        return (! $setting?->emailverification_status || $user->email_verified)
            && (! $setting?->mobileVerificationEnabled() || $user->mobile_verified);
    }
}
