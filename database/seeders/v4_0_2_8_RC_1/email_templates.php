<?php

/*
 * Default message of every email in App\Services\EmailCatalog. Only the message: the logo, card,
 * colours and footer come from the shared layout (App\Services\EmailLayout). The blocks
 *   <a class="button">, <div class="code">, <table class="details">
 * are styled by the layout.
 *
 * Each email: say what happened first, give the facts in a details table, one button for the
 * one thing to do, and what to do if it wasn't them. Never a password.
 */

$otp = fn (string $intro): string => <<<HTML
<p>Hi {{name}},</p>
<p>{$intro}</p>
<div class="code">{{otp}}</div>
<p><strong>Don't share this code.</strong> Nobody from {{app_name}} will ever ask you for it.</p>
<p>Didn't ask for this? Someone else may be trying to use your account. Please <a href="{{contact_url}}">tell our support team</a>.</p>
HTML;

$notYou = '<p>Wasn\'t you? <a href="{{website_url}}/password/reset">Reset your password</a> right away and <a href="{{contact_url}}">tell our support team</a>.</p>';

$manager = fn (string $role): string => <<<HTML
<p>Hi {{name}},</p>
<p>I'm {{manager_first_name}} {{manager_last_name}}, your new {$role}. From now on I'm your contact for anything about your account.</p>
<table class="details">
<tr><th>Email</th><td><a href="mailto:{{manager_email}}">{{manager_email}}</a></td></tr>
<tr><th>Mobile</th><td>{{manager_code}} {{manager_mobile}}</td></tr>
<tr><th>Skype</th><td>{{manager_skype}}</td></tr>
</table>
<p>Feel free to get in touch any time.</p>
<p>{{manager_first_name}} {{manager_last_name}}<br>{$role}</p>
HTML;

$form = <<<'HTML'
<p>A form was sent from <a href="{{request_url}}">{{request_url}}</a>.</p>
<table class="details">
<tr><th>Name</th><td>{{name}}</td></tr>
<tr><th>Email</th><td><a href="mailto:{{email}}">{{email}}</a></td></tr>
<tr><th>Mobile</th><td>{{mobile}}</td></tr>
<tr><th>IP address</th><td>{{ip_address}}</td></tr>
</table>
<p><strong>Message</strong><br>{{message}}</p>
<p>Reply to this email to answer them.</p>
HTML;

$order = fn (string $message, string $button = ''): string => "<p>Hi {{name}},</p>\n{$message}"
    .($button === '' ? '' : "\n<p><a class=\"button\" href=\"{{url}}\">{$button}</a></p>");

$expiry = fn (string $message, string $dateLabel): string => <<<HTML
<p>Hi {{name}},</p>
{$message}
<table class="details">
<tr><th>Product</th><td>{{product}}</td></tr>
<tr><th>Order</th><td>{{number}}</td></tr>
<tr><th>{$dateLabel}</th><td>{{expiry}}</td></tr>
<tr><th>{{product_type}}</th><td>{{deletionDate}}</td></tr>
</table>
<p><a class="button" href="{{url}}">Renew now</a></p>
HTML;

return [
    // Account and security
    'verify_email' => $otp('Welcome! Enter this code to verify your email address and finish creating your account:'),
    'welcome' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Welcome to {{app_name}}! Your account is ready.</p>
<p>From your account you can buy and renew products, download them, manage your licenses and see your invoices.</p>
<p><a class="button" href="{{url}}">Go to my account</a></p>
<p>Questions? Just reply to this email.</p>
HTML,
    'account_created_by_admin' => <<<'HTML'
<p>Hi {{name}},</p>
<p>We've created a {{app_name}} account for you. Choose a password to start using it.</p>
<table class="details">
<tr><th>Email</th><td>{{username}}</td></tr>
</table>
<p><a class="button" href="{{url}}">Choose my password</a></p>
<p>The link works once. If it has expired, use "Forgot password" on the sign-in page.</p>
HTML,
    'password_reset' => <<<'HTML'
<p>Hi {{name}},</p>
<p>We received a request to reset your password. The link below works for {{minutes}} minutes.</p>
<p><a class="button" href="{{url}}">Reset my password</a></p>
<p>Didn't ask for this? You can ignore this email: your password stays the same.</p>
HTML,
    'password_changed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>The password of your {{app_name}} account was changed on {{date}}.</p>
HTML."\n".$notYou,
    'verify_new_email' => $otp('Enter this code to verify your new email address:'),
    'confirm_old_email' => $otp('Enter this code to confirm you want to change your email address:'),
    'confirm_mobile_number_change' => $otp('Enter this code to confirm you want to change your mobile number:'),
    'email_changed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>The email address of your {{app_name}} account was changed to <strong>{{new_email}}</strong> on {{date}}. From now on we'll write to the new address.</p>
<p>Wasn't you? Please <a href="{{contact_url}}">tell our support team</a> right away.</p>
HTML,
    'two_factor_changed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Two-step verification was turned <strong>{{state}}</strong> for your {{app_name}} account on {{date}}.</p>
HTML."\n".$notYou,
    'account_locked' => <<<'HTML'
<p>Hi {{name}},</p>
<p>There were too many wrong passwords for your account, so we've paused sign-in for {{minutes}} minutes to keep it safe.</p>
<p>If that was you, wait and try again, or reset your password now:</p>
<p><a class="button" href="{{url}}">Reset my password</a></p>
<p>If it wasn't you, someone may be guessing your password. Resetting it keeps them out.</p>
HTML,
    'account_deleted' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your {{app_name}} account has been closed by our team, so you can no longer sign in.</p>
<p>If you think this is a mistake, please <a href="{{contact_url}}">contact us</a>.</p>
HTML,
    'sales_manager_email' => $manager('Sales Manager'),
    'account_manager_email' => $manager('Account Manager'),
    'new_signup' => <<<'HTML'
<p><strong>A new customer signed up.</strong></p>
{{details}}
<p><a class="button" href="{{url}}">View customer</a></p>
HTML,

    // Orders and subscriptions
    'order_confirmed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Thank you for your purchase. Your order is ready to use.</p>
<table class="details">
<tr><th>Product</th><th>Order</th><th>License code</th><th>Expires</th></tr>
{{orders}}
</table>
<p><a class="button" href="{{url}}">View my order</a></p>
<p>Your invoice {{number}} is in your account: <a href="{{invoiceurl}}">view invoice</a>.</p>
{{knowledge_base}}
HTML,
    'invoice_created' => <<<'HTML'
<p>Hi {{name}},</p>
<p>A new invoice is ready for you. Please pay it to keep your products running.</p>
<table class="details">
<tr><th>Product</th><th>Total</th></tr>
{{content}}
</table>
<p><a class="button" href="{{invoiceurl}}">Pay invoice {{number}}</a></p>
HTML,
    'invoice_overdue' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Invoice {{number}} of <strong>{{total}}</strong>, sent on {{date}}, is still unpaid.</p>
<p><a class="button" href="{{invoiceurl}}">Pay now</a></p>
<p>Already paid? Please ignore this reminder; it can take a little while to show.</p>
HTML,
    'subscription_expiring' => $expiry('<p>Your {{product}} subscription ends on <strong>{{expiry}}</strong>. Renew it to keep getting updates and support without a break.</p>', 'Ends on'),
    'subscription_expired' => $expiry('<p>Your {{product}} subscription ended on <strong>{{expiry}}</strong>. Renew it to get updates and support again.</p>', 'Ended on'),
    'subscription_extended' => $order(
        '<p>Your {{product}} subscription (order {{number}}) was extended. It now runs until <strong>{{expiry}}</strong>.</p>',
        'View my order'
    ),
    'order_cancelled' => $order(
        "<p>Your order {{number}} for {{product}} was cancelled, so its license no longer works.</p>\n<p>If you think this is a mistake, please <a href=\"{{contact_url}}\">contact us</a>.</p>"
    ),
    'license_reissued' => $order(
        "<p>The license of your order {{number}} ({{product}}) was reset by our team. Its installations were removed.</p>\n<p>Activate {{product}} again with your license code where you want to use it.</p>",
        'View my license'
    ),
    'license_suspended' => $order(
        "<p>The license of your order {{number}} ({{product}}) was suspended, so {{product}} won't activate with it for now.</p>\n<p>Please <a href=\"{{contact_url}}\">contact us</a> to sort it out.</p>"
    ),
    'extras_changed' => $order(
        "<p>Your change to order {{number}} ({{product}}) is scheduled for your next renewal on {{date}}:</p>\n{{details}}\n<p>Until then, everything stays as it is.</p>",
        'View my order'
    ),

    // Payments
    'payment_receipt' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Thank you! We received your payment of <strong>{{total}}</strong>.</p>
{{details}}
<p><a class="button" href="{{url}}">View invoice</a></p>
<p>Keep this email as your receipt.</p>
HTML,
    'open_payment_success' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Thank you! We received your payment of <strong>{{amount}}</strong>.</p>
<table class="details">
<tr><th>Amount</th><td>{{amount}}</td></tr>
<tr><th>Paid with</th><td>{{gateway}}</td></tr>
<tr><th>Transaction ID</th><td>{{transaction_id}}</td></tr>
<tr><th>Date</th><td>{{date}}</td></tr>
</table>
<p>Keep this email as your receipt.</p>
HTML,
    'payment_failed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your payment of {{total}} for invoice {{number}} didn't go through: {{exception}}</p>
<p>Nothing was charged. Please try again, with another card if needed.</p>
<p><a class="button" href="{{url}}">Pay invoice {{number}}</a></p>
HTML,
    'payment_under_review' => <<<'HTML'
<p>Hi {{name}},</p>
<p>We received your payment of {{total}} for invoice {{number}}, but our team has to check it before we apply it. For example, the invoice may already be paid, or the amount may differ from what is due.</p>
<p><strong>You don't need to pay again.</strong> We'll apply the payment or refund it, and email you when it's done.</p>
HTML,
    'refund_issued' => <<<'HTML'
<p>Hi {{name}},</p>
<p>We've refunded <strong>{{total}}</strong> to your original payment method. Banks usually take 5 to 10 days to show it.</p>
{{details}}
<p><a class="button" href="{{url}}">View invoice</a></p>
HTML,
    'credit_added' => <<<'HTML'
<p>Hi {{name}},</p>
<p><strong>{{total}}</strong> was added to your account credit: {{reason}}</p>
<p>Your credit balance is now <strong>{{balance}}</strong>. It's used automatically for your next invoices.</p>
<p><a class="button" href="{{url}}">View my credit</a></p>
HTML,
    'admin_payment_alert' => <<<'HTML'
<p><strong>{{heading}}</strong></p>
{{message}}
HTML,
    'payments_health_summary' => <<<'HTML'
<p><strong>Payments that need your attention</strong></p>
{{summary}}
<p>Held payments were emailed to you one by one with their gateway charge ID: refund them from the Stripe or Razorpay dashboard, or apply them by hand.</p>
HTML,

    // Auto-renewal
    'auto_subscription_going_to_end' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your {{product}} subscription renews automatically on <strong>{{expiry}}</strong>. We expect to charge <strong>{{renewPrice}}</strong>; taxes can change the final amount slightly.</p>
<table class="details">
<tr><th>Product</th><td>{{product}}</td></tr>
<tr><th>Order</th><td>{{number}}</td></tr>
<tr><th>Renews on</th><td>{{expiry}}</td></tr>
<tr><th>{{product_type}}</th><td>{{deletionDate}}</td></tr>
</table>
<p>Nothing to do, as long as your card on file is still valid.</p>
HTML,
    'auto_renewal_finish_setup' => $order(
        "<p>Auto-renewal for order {{number}} ({{product}}) isn't on yet: it needs your approval once.</p>\n<p>Nothing is charged now. The first charge of {{total}} is on {{date}}.</p>",
        'Approve auto-renewal'
    ),
    'auto_renewal_on' => $order(
        "<p>Auto-renewal is on for order {{number}} ({{product}}).</p>\n<p>We'll charge {{total}} to {{method}} on {{date}}, and every period after that until you turn it off.</p>\n<p>You can turn it off or change the card any time from <a href=\"{{url}}\">your order</a>.</p>"
    ),
    'auto_renewal_action_required' => $order(
        "<p>Your bank asked you to approve the renewal payment of {{total}} for order {{number}} ({{product}}).</p>\n<p>Please approve it before {{deadline}} so your service isn't interrupted.</p>",
        'Approve the payment'
    ),
    'auto_renewal_payment_failed' => $order(
        "<p>The renewal payment of {{total}} for order {{number}} ({{product}}) didn't go through. {{reason}}</p>\n<p>We'll try again automatically. Your service keeps working until {{deadline}}.</p>\n<p>If your card changed, please update it.</p>",
        'Update my card'
    ),
    'auto_renewal_amount_changed' => $order(
        "<p>The renewal amount for order {{number}} ({{product}}) changed from {{old_total}} to {{total}}.</p>\n<p>The next charge of {{total}} goes to {{method}} on {{date}}. You don't need to do anything.</p>\n<p>You can turn auto-renewal off or change the card any time from <a href=\"{{url}}\">your order</a>.</p>"
    ),
    'auto_renewal_amount_approve' => $order(
        "<p>The renewal amount for order {{number}} ({{product}}) changed from {{old_total}} to {{total}}.</p>\n<p>Razorpay needs you to approve the new amount once. Nothing is charged now; the next charge of {{total}} is on {{date}}.</p>\n<p>Until you approve, auto-renewal stays on at {{old_total}}.</p>",
        'Approve the new amount'
    ),
    'auto_renewal_cancelled' => $order(
        "<p>Auto-renewal for order {{number}} ({{product}}) is now off. {{reason}}</p>\n<p>Your service stays active until {{date}}. You can renew it or turn auto-renewal back on from <a href=\"{{url}}\">your order</a>.</p>"
    ),

    // Cloud
    'cloud_created' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your {{product}} instance is ready.</p>
{{details}}
<p><a class="button" href="{{url}}">Open {{product}}</a></p>
<p>Questions? Just reply to this email.</p>
HTML,
    'cloud_failed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your payment for {{product}} (order {{number}}) went through, but we couldn't finish setting up your instance automatically.</p>
<p>Our team has been told and is on it. We'll email you as soon as it's ready; you don't need to do anything or pay again.</p>
HTML,
    'cloud_plan_changed' => $order(
        "<p>Your {{product}} plan was changed. The new order is {{number}}.</p>\n{{details}}",
        'View my order'
    ),
    'cloud_domain_changed' => $order(
        '<p>The address of your {{product}} instance (order {{number}}) is now <strong>{{domain}}</strong>. Please use it from now on and update any bookmarks.</p>',
        'Open {{product}}'
    ),
    'cloud_deleted' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your {{product}} instance (order {{number}}) and its data were deleted. {{reason}}</p>
<p>If you'd like to use {{product}} again, you can start a new order any time from your account.</p>
HTML,

    // Contact
    'contact_us' => $form,
    'demo_request' => '<p><strong>Demo request for {{product}}</strong></p>'."\n".$form,
    'contact_received' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Thanks for writing to us. We received your message and will reply soon, usually within one working day.</p>
<p>Need to add something? Just reply to this email.</p>
HTML,

    // Admin and system
    'report_ready' => <<<'HTML'
<p>Hi {{name}},</p>
<p>Your {{report}} report is ready.</p>
<p><a class="button" href="{{url}}">Download report</a></p>
<p>The link expires in 6 hours.</p>
HTML,
    'report_failed' => <<<'HTML'
<p>Hi {{name}},</p>
<p>We couldn't create your {{report}} report: {{reason}}</p>
<p>Please change the filters and try again from the reports page.</p>
HTML,
    'system_alert' => <<<'HTML'
<p><strong>{{heading}}</strong></p>
{{message}}
HTML,
];
