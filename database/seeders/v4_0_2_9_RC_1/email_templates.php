<?php

/*
 * Message content for EmailCatalog. No heading in the body: the subject already says what
 * happened. Customer emails open with a greeting, then the main fact, the details, one button,
 * and help only where it is useful. The layout adds the logo, the card and the footer.
 */

$customer = fn (string $body): string => '<p class="email-greeting">{{greeting}}</p>'."\n".$body;
$support = '<a href="{{contact_url}}">contact our support team</a>';
$alreadyPaid = '<p>Already paid? Thank you, you can ignore this email. Some bank and UPI payments take up to a day to show.</p>';
$button = fn (string $text, string $url = '{{url}}'): string => '<p><a class="button" href="'.$url.'">'.$text.'</a></p>';
$otp = fn (string $intro, string $unexpected): string => $customer(<<<HTML
<p class="lead">{$intro}</p>
<div class="code">{{otp}}</div>
<p>This code expires in 10 minutes. For your security, don’t share it with anyone, including our team.</p>
<p>{$unexpected}</p>
HTML);
$secureAccount = <<<HTML
<h2>Didn’t make this change?</h2>
<p><a href="{{website_url}}/password/reset">Reset your password</a> right away and {$support} so we can help secure your account.</p>
HTML;
$manager = fn (string $role, string $scope): string => $customer(<<<HTML
<p class="lead">I’m <strong>{{manager_first_name}} {{manager_last_name}}</strong>, your {$role} at {{app_name}}. {$scope}</p>
<p>Feel free to reach out at any time. Mentioning your order or product helps me get you an answer faster.</p>
{$button('Email {{manager_first_name}}', 'mailto:{{manager_email}}')}
<p>Best regards,<br>{{manager_first_name}} {{manager_last_name}}<br>{{app_name}}</p>
HTML);
$form = fn (string $intro): string => <<<HTML
<p class="lead">{$intro}</p>
{{details}}
<h2>Message</h2>
<p>{{message}}</p>
<p>Reply to this email to respond to the visitor directly.</p>
HTML;

return [
    // Account and security
    'verify_email' => $otp(
        'Enter this code on the verification screen to finish creating your {{app_name}} account.',
        'If you didn’t create an account, you can safely ignore this email.'
    ),
    'welcome' => $customer(<<<HTML
<p class="lead">Your account is ready. Everything about your purchases is in one place.</p>
<ul>
    <li><strong>Orders</strong>: licenses, downloads and cloud access details.</li>
    <li><strong>Renewals</strong>: renewal options and auto-renewal settings.</li>
    <li><strong>Billing</strong>: invoices, receipts and payment history.</li>
</ul>
{$button('Go to my account')}
<p>Questions about getting started? {$support} and we’ll be happy to help.</p>
HTML),
    'account_created_by_admin' => $customer(<<<HTML
<p class="lead">We’ve created an account for you. Choose a password to sign in as <strong>{{username}}</strong>.</p>
{$button('Set my password')}
<p>If the link has expired, choose <strong>Forgot password</strong> on the sign-in page to get a new one. Not expecting this account? Please {$support}.</p>
HTML),
    'password_reset' => $customer(<<<HTML
<p class="lead">We received a request to reset the password for your {{app_name}} account. This link is valid for <strong>{{minutes}} minutes</strong>.</p>
{$button('Reset my password')}
<p>If you didn’t request this, you can ignore this email. Your password won’t change.</p>
HTML),
    'password_changed' => $customer(<<<HTML
<p class="lead">The password for your {{app_name}} account was changed on <strong>{{date}}</strong>. If you made this change, no action is needed.</p>
{$secureAccount}
HTML),
    'verify_new_email' => $otp(
        'Enter this code on the email change screen to confirm you can receive email at this address.',
        'If you didn’t request this change, you can safely ignore this email.'
    ),
    'confirm_old_email' => $otp(
        'Someone asked to change the email address on your {{app_name}} account. Enter this code to approve the change.',
        'If this wasn’t you, don’t enter the code, and please '.$support.'.'
    ),
    'confirm_mobile_number_change' => $otp(
        'Enter this code on the confirmation screen to update the mobile number on your {{app_name}} account.',
        'If you didn’t request this change, please '.$support.'.'
    ),
    'email_changed' => $customer(<<<HTML
<p class="lead">On <strong>{{date}}</strong>, the email address for your {{app_name}} account was changed to <strong>{{new_email}}</strong>. From now on, sign in and receive notifications at the new address.</p>
<h2>Didn’t make this change?</h2>
<p>Please {$support} right away and include this email address, so we can find and secure your account.</p>
HTML),
    'two_factor_changed' => $customer(<<<HTML
<p class="lead">Two-step verification for your {{app_name}} account was turned <strong>{{state}}</strong> on <strong>{{date}}</strong>. If you made this change, no action is needed.</p>
{$secureAccount}
HTML),
    'account_locked' => $customer(<<<HTML
<p class="lead">After several unsuccessful sign-in attempts, we paused sign-in to your account for <strong>{{minutes}} minutes</strong> to protect it.</p>
<p>If it was you, wait and try again, or reset your password now.</p>
{$button('Reset my password')}
<p>Don’t recognise these attempts? Reset your password and {$support}.</p>
HTML),
    'account_deleted' => $customer(<<<HTML
<p class="lead">Your {{app_name}} account has been closed, and you can no longer sign in.</p>
<p>If you need a copy of a past invoice or think this was a mistake, please {$support} and include the email address on your account.</p>
HTML),
    'sales_manager_email' => $manager('sales manager', 'I can help you compare plans, prepare a quote and find the right fit for your team.'),
    'account_manager_email' => $manager('account manager', 'I’m your point of contact for account questions, renewals and anything that needs extra attention.'),
    'new_signup' => <<<'HTML'
<p class="lead">A new customer has registered.</p>
{{details}}
<p><a class="button" href="{{url}}">View customer</a></p>
HTML,

    // Orders and subscriptions
    'order_confirmed' => $customer(<<<HTML
<p class="lead">Your order is confirmed and ready to use.</p>
{{order_details}}
<p>Open your order for your license, downloads and setup steps. If you ordered a cloud workspace, you’ll receive its sign-in details in a separate email.</p>
{$button('View my order')}
<p><a href="{{invoiceurl}}">View invoice {{number}}</a></p>
{{knowledge_base}}
HTML),
    'invoice_created' => $customer(<<<HTML
<p class="lead">A new invoice for <strong>{{total}}</strong> is ready for you.</p>
<table class="details">
<thead><tr><th scope="col">Item</th><th scope="col">Amount</th></tr></thead>
<tbody>{{content}}</tbody>
</table>
{$button('View and pay invoice', '{{invoiceurl}}')}
<p>Questions about this invoice? Please {$support} before paying.</p>
HTML),
    'invoice_overdue' => $customer(<<<HTML
<p class="lead">This is a friendly reminder that invoice <strong>{{number}}</strong> has an outstanding balance of <strong>{{total}}</strong>.</p>
<table class="details">
<tr><th scope="row">Invoice</th><td>{{number}}</td></tr>
<tr><th scope="row">Issued</th><td>{{date}}</td></tr>
<tr><th scope="row">Balance due</th><td>{{total}}</td></tr>
</table>
{$button('Pay invoice', '{{invoiceurl}}')}
<p>Already paid? Thank you. You can ignore this reminder. If the payment doesn’t show on the invoice within a day, please {$support} with your payment reference.</p>
HTML),
    'subscription_expiring' => $customer(<<<HTML
<p class="lead">Your coverage for <strong>{{product}}</strong> ends on <strong>{{expiry}}</strong>. Renew before then to continue without interruption.</p>
{{details}}
{$button('Renew now')}
HTML),
    'subscription_expired' => $customer(<<<HTML
<p class="lead">Your coverage for <strong>{{product}}</strong> ended on <strong>{{expiry}}</strong>. You can renew it at any time from your order.</p>
{{details}}
{$button('Renew now')}
<p>Need a different plan or have a question? Please {$support}.</p>
HTML),
    'subscription_extended' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> (order {{number}}) is renewed and covered until <strong>{{expiry}}</strong>.</p>
{$button('View my order')}
HTML),
    'order_cancelled' => $customer(<<<HTML
<p class="lead">Order <strong>{{number}}</strong> for <strong>{{product}}</strong> has been cancelled, and its license is no longer active.</p>
<p>If you didn’t expect this, or have a question about a payment or refund, please {$support} and mention the order number.</p>
HTML),
    'license_reissued' => $customer(<<<HTML
<p class="lead">We’ve reset the activations for your <strong>{{product}}</strong> license on order <strong>{{number}}</strong>. Please activate your installation again using the license in your order.</p>
{$button('View my license')}
<p>Didn’t expect this, or need help reactivating? Please {$support}.</p>
HTML),
    'license_suspended' => $customer(<<<HTML
<p class="lead">The license on order <strong>{{number}}</strong> for <strong>{{product}}</strong> has been suspended and can’t be activated for now.</p>
<p>Please contact us and mention the order number. We’ll explain why and what’s needed to restore it.</p>
{$button('Contact support', '{{contact_url}}')}
HTML),
    'extras_changed' => $customer(<<<HTML
<p class="lead">Your change to order <strong>{{number}}</strong> ({{product}}) takes effect at your next renewal on <strong>{{date}}</strong>. Until then, nothing changes.</p>
{{details}}
{$button('View my order')}
HTML),

    // Payments
    'payment_receipt' => $customer(<<<HTML
<p class="lead">Thank you. We’ve received your payment of <strong>{{total}}</strong>.</p>
{{details}}
{$button('View invoice')}
<p>Please keep this email as your receipt.</p>
HTML),
    'open_payment_success' => $customer(<<<HTML
<p class="lead">Thank you. We’ve received your payment of <strong>{{amount}}</strong>.</p>
{{details}}
<p>Please keep this email as your receipt. If you have a question about this payment, {$support} and mention the reference.</p>
HTML),
    'payment_failed' => $customer(<<<HTML
<p class="lead">We couldn’t complete your payment for invoice <strong>{{number}}</strong>. The outstanding balance is <strong>{{total}}</strong>.</p>
<table class="details">
<tr><th scope="row">Reason</th><td>{{exception}}</td></tr>
</table>
<p>You can try again with the same or a different payment method.</p>
{$button('Pay invoice')}
<p>If your bank shows a charge for this payment, please {$support} before trying again.</p>
HTML),
    'payment_under_review' => $customer(<<<HTML
<p class="lead">We’ve received your payment of <strong>{{total}}</strong> for invoice <strong>{{number}}</strong>. We need to review it before we apply it to the invoice.</p>
<p>The invoice may still show a balance during the review. Please don’t pay again. We’ll be in touch if we need anything from you.</p>
{$button('View invoice')}
HTML),
    'refund_issued' => $customer(<<<HTML
<p class="lead">We’ve refunded <strong>{{total}}</strong> to your original payment method.</p>
{{details}}
<p>Depending on your bank or card provider, it can take a few business days to appear on your statement.</p>
{$button('View invoice')}
HTML),
    'credit_added' => $customer(<<<HTML
<p class="lead">We’ve added <strong>{{total}}</strong> to your account credit. {{reason}}</p>
<table class="details">
<tr><th scope="row">Credit added</th><td>{{total}}</td></tr>
<tr><th scope="row">Available balance</th><td>{{balance}}</td></tr>
</table>
<p>Your credit can be used to pay invoices in the same currency.</p>
{$button('View billing')}
HTML),
    'admin_payment_alert' => <<<'HTML'
{{message}}
HTML,
    'payments_health_summary' => <<<'HTML'
<p class="lead">Here’s today’s summary of payments that may need your attention.</p>
{{summary}}
<p>Start with payments needing review and auto-renewals waiting for action.</p>
HTML,

    // Renewals (billing engine)
    'renewal_upcoming' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> subscription (order {{number}}) renews on <strong>{{date}}</strong> for <strong>{{total}}</strong>.</p>
{{details}}
<p>{{note}}</p>
<p>To change your payment method or turn off auto-renewal, visit your order before {{date}}.</p>
{$button('Manage renewal')}
HTML),
    'renewal_pay_manually' => $customer(<<<HTML
<p class="lead">We couldn’t take the <strong>{{total}}</strong> renewal for <strong>{{product}}</strong> (order {{number}}) automatically.</p>
<p>{{reason}}</p>
{$button('Pay now')}
{$alreadyPaid}
HTML),
    'renewal_payment_failed' => $customer(<<<HTML
<p class="lead">We couldn’t charge <strong>{{total}}</strong> for the renewal of <strong>{{product}}</strong> (order {{number}}).</p>
<p><strong>Reason:</strong> {{reason}}</p>
{{details}}
<p>{{next_retry}}</p>
{$button('Pay now')}
<p>Card expired or changed? <a href="{{update_url}}">Update your payment method</a> and we’ll try again right away.</p>
{$alreadyPaid}
HTML),
    'renewal_action_required' => $customer(<<<HTML
<p class="lead">Your bank needs you to approve the <strong>{{total}}</strong> renewal payment for <strong>{{product}}</strong> (order {{number}}).</p>
{{details}}
{$button('Approve payment')}
<p>Please approve it by <strong>{{deadline}}</strong> to keep your service running.</p>
HTML),
    'payment_method_expiring' => $customer(<<<HTML
<p class="lead">Your <strong>{{method}}</strong> stops working on <strong>{{date}}</strong>, before your next renewal.</p>
<p>Add a new card or mandate now so your renewal goes through without interruption.</p>
{$button('Update payment method')}
HTML),
    'payment_method_invalid' => $customer(<<<HTML
<p class="lead">We can no longer charge your <strong>{{method}}</strong> ({{reason}}).</p>
<p>Renewals that used it will need a new payment method. Add one now to keep auto-renewal working.</p>
{$button('Add payment method')}
HTML),
    'subscription_past_due' => $customer(<<<HTML
<p class="lead">The <strong>{{total}}</strong> renewal for <strong>{{product}}</strong> (order {{number}}) is overdue.</p>
<p>Your service continues for now. Please pay before <strong>{{date}}</strong> to avoid a suspension.</p>
{$button('Pay now')}
{$alreadyPaid}
HTML),
    'subscription_suspended' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> service (order {{number}}) is suspended because the <strong>{{total}}</strong> renewal is unpaid.</p>
<p>{{note}} Pay now and it is restored straight away.</p>
{$button('Pay now')}
{$alreadyPaid}
HTML),
    'subscription_cancel_scheduled' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> subscription (order {{number}}) will end on <strong>{{date}}</strong>. It won’t be renewed or charged again.</p>
<p>Changed your mind? You can keep it from your order any time before that date.</p>
{$button('Keep my subscription')}
HTML),
    'subscription_cancel_undone' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> subscription (order {{number}}) will continue and renew as usual after <strong>{{date}}</strong>.</p>
{$button('View my order')}
HTML),
    'subscription_cancelled' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> subscription (order {{number}}) has ended. {{reason}}</p>
<p>You can renew it from your order whenever you need it again.</p>
{$button('View my order')}
HTML),
    'auto_renewal_on' => $customer(<<<HTML
<p class="lead">Auto-renewal is now on for <strong>{{product}}</strong> (order {{number}}). We’ll charge your <strong>{{method}}</strong> when it renews on <strong>{{date}}</strong>.</p>
<p>You can change the payment method or turn off auto-renewal from your order at any time.</p>
{$button('Manage auto-renewal')}
HTML),
    'auto_renewal_off' => $customer(<<<HTML
<p class="lead">Auto-renewal is now off for <strong>{{product}}</strong> (order {{number}}). {{reason}}</p>
<p>Your current coverage stays active until <strong>{{date}}</strong>. You can pay the renewal yourself or turn auto-renewal back on from your order.</p>
{$button('View my order')}
HTML),

    // Cloud
    'cloud_created' => $customer(<<<HTML
<p class="lead">Your workspace has been set up and is ready to use.</p>
{{details}}
<p>Signing in for the first time? Choose <strong>Forgot password</strong> on the sign-in page to set your password.</p>
{$button('Open my workspace')}
HTML),
    'cloud_failed' => $customer(<<<HTML
<p class="lead">{{status}}</p>
<p>Your payment is safe and you don’t need to order again. Our team has been notified and is working on it, and we’ll be in touch shortly.</p>
<p>For an update in the meantime, please {$support} and mention order <strong>{{number}}</strong>.</p>
HTML),
    'cloud_plan_changed' => $customer(<<<HTML
<p class="lead">Your plan change is complete. Your workspace is now on the new plan under order <strong>{{number}}</strong>.</p>
{{details}}
{$button('View my order')}
HTML),
    'cloud_domain_changed' => $customer(<<<HTML
<p class="lead">Your <strong>{{product}}</strong> workspace is now available at <strong>{{domain}}</strong>. Please use this address from now on and share it with your team.</p>
{$button('Open my workspace')}
HTML),
    'cloud_deleted' => $customer(<<<HTML
<p class="lead">The workspace on order <strong>{{number}}</strong> and its data have been deleted.</p>
{{details}}
<p>You’re welcome back at any time. You can start a new workspace from your account. Questions? Please {$support}.</p>
HTML),

    // Contact
    'contact_us' => $form('You’ve received a new message from the contact form.'),
    'demo_request' => $form('A visitor has requested a demo of <strong>{{product}}</strong>.'),
    'contact_received' => $customer(<<<'HTML'
<p class="lead">Thank you for reaching out. {{guidance}}</p>
<p>If you have anything to add, simply reply to this email.</p>
HTML),

    // Admin and system
    'report_ready' => <<<HTML
<p class="lead">Your export is ready to download. The link is valid for 6 hours.</p>
{$button('Download report')}
HTML,
    'report_failed' => <<<'HTML'
<p class="lead">We couldn’t create your export.</p>
<table class="details">
<tr><th scope="row">Reason</th><td>{{reason}}</td></tr>
</table>
<p>Please check your filters and try again from Reports.</p>
HTML,
    'system_alert' => <<<'HTML'
{{message}}
<p>Please check the details above and take action if needed.</p>
HTML,
];
