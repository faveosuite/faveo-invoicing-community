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
        // An endpoint is switched off only after this many failed attempts in a row AND failing
        // for at least disable_after_hours, so a short outage with a backlog never disables it.
        'disable_after_failures' => 50,
        'disable_after_hours' => 24,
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
        'mailnesia.com', 'mohmal.com', 'emailondeck.com', 'mvrht.com', 'mvrht.net', 'eoilup.com',
        'example.net', 'example.org', 'test.com', 'byom.de', 'dayrep.com', 'jourrapide.com', 'armyspy.com',
        'cuvox.de', 'einrot.com', 'fleckens.hu', 'gustr.com', 'rhyta.com', 'superrito.com', 'teleworm.us',
        'mailto.plus',
        // Relay / alias services and common misspellings of large providers.
        'mozmail.com', 'duck.com', 'pm.me', 'privaterelay.appleid.com', 'simplelogin.com', 'anonaddy.me',
        'addy.io', 'gmai.com', 'gamil.com', 'gmial.com', 'gmal.com', 'hotmial.com', 'yahooo.com', 'narod.ru',
        // Regional and ISP mailboxes that do not follow a provider-name pattern.
        'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it', 'tin.it', 'free.fr', 'orange.fr', 'wanadoo.fr',
        'laposte.net', 'sfr.fr', 'neuf.fr', 't-online.de', 'freenet.de', 'arcor.de', 'seznam.cz', 'wp.pl',
        'o2.pl', 'interia.pl', 'onet.pl', 'op.pl', 'inbox.ru', 'list.ru', 'bk.ru', 'rambler.ru', 'abv.bg',
        'ukr.net', 'terra.com.br', 'bol.com.br', 'uol.com.br', 'ig.com.br', 'naver.com', 'daum.net',
        'hanmail.net', 'sina.com', 'sina.cn', 'sohu.com', '139.com', 'aliyun.com', 'yeah.net', 'btinternet.com',
        'sky.com', 'comcast.net', 'verizon.net', 'att.net', 'sbcglobal.net', 'bigpond.com', 'optusnet.com.au',
        'shaw.ca', 'rogers.com', 'telus.net', 'mail.ee', 'walla.co.il', 'cox.net', 'earthlink.net',
    ],

    // Mail providers matched under any country domain: "hotmail" covers hotmail.fr, hotmail.co.uk,
    // hotmail.com.br and so on (the provider name followed by a TLD, optionally with a second level).
    'free_mail_providers' => [
        'gmail', 'googlemail', 'yahoo', 'ymail', 'rocketmail', 'hotmail', 'outlook', 'live', 'msn',
        'windowslive', 'aol', 'gmx', 'yandex', 'icloud', 'protonmail', 'proton', 'zoho', 'zohomail',
        'rediffmail', 'mail', 'email', 'tutanota', 'tuta', 'fastmail',
    ],
];
