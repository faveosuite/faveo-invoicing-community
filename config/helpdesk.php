<?php

/*
|--------------------------------------------------------------------------
| Faveo Helpdesk integration
|--------------------------------------------------------------------------
| Settings for the Helpdesk connection API (/v3/helpdesk/*, /v3/organizations*),
| organisations and outbound webhooks.
*/

return [
    // Requests per minute for each scoped Helpdesk token.
    'rate_limit_per_minute' => (int) env('HELPDESK_RATE_LIMIT', 300),

    // Agents may cancel a subscription with immediate effect (when=now).
    'allow_immediate_cancel' => (bool) env('HELPDESK_ALLOW_IMMEDIATE_CANCEL', false),

    // Largest extension an agent may give in one call.
    'max_extend_days' => (int) env('HELPDESK_MAX_EXTEND_DAYS', 90),

    // Signed guest payment links.
    'payment_links' => [
        'enabled' => (bool) env('HELPDESK_PAYMENT_LINKS', true),
        'default_hours' => 72,
        'max_hours' => 720,
    ],

    // Resend-invoice throttle: sends per invoice per hour.
    'invoice_send_per_hour' => 3,

    // Idempotency keys are kept this long.
    'idempotency_ttl_hours' => 24,

    // Outbound webhooks.
    'webhooks' => [
        // Allow http:// and private/loopback targets (local development and tests only).
        'allow_private' => (bool) env('WEBHOOKS_ALLOW_PRIVATE', false),
        'timeout' => 10,
        // Minutes to wait before attempt 2, 3, ... (7 attempts in total).
        'backoff_minutes' => [1, 5, 30, 120, 360, 720],
        'disable_after_failures' => 50,
        'retention_days' => 30,
        'expiring_thresholds' => [30, 7, 1],
    ],

    // Free-mail domains never become organisation domains and never match organisations.
    'free_mail_domains' => [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.in', 'yahoo.co.uk', 'ymail.com', 'outlook.com',
        'hotmail.com', 'hotmail.co.uk', 'live.com', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com',
        'proton.me', 'protonmail.com', 'gmx.com', 'gmx.de', 'mail.com', 'yandex.com', 'yandex.ru', 'zoho.com',
        'zohomail.com', 'rediffmail.com', 'qq.com', '163.com', '126.com', 'web.de', 'mail.ru', 'inbox.com',
        'fastmail.com', 'tutanota.com', 'hey.com', 'example.com',
        // Disposable / test inboxes.
        'mailinator.com', 'yopmail.com', 'guerrillamail.com', 'sharklasers.com', '10minutemail.com',
        'temp-mail.org', 'tempmail.com', 'trashmail.com', 'maildrop.cc', 'dispostable.com', 'getnada.com',
        'mailnesia.com', 'mohmal.com', 'emailondeck.com',
    ],
];
