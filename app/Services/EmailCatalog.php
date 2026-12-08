<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Every email the app sends, in one place: its page group, who gets it, whether it can be
 * turned off, its default subject and the placeholders it offers. The seeder builds the
 * templates from this list; Notifier reads "required" from it.
 *
 * to: customer = the person the code passes; admin = the company address (or the admin passed).
 * required: security and money emails; they go out even when sending or the email is switched off.
 */
final class EmailCatalog
{
    /** @var array<string, array{group: string, to: 'customer'|'admin', required: bool, subject: string, placeholders: list<string>}> */
    public const array EMAILS = [
        // Account and security
        'verify_email' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Verify your email address', 'placeholders' => ['otp']],
        'welcome' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Welcome to {{app_name}}', 'placeholders' => ['url']],
        'account_created_by_admin' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{app_name}} account is ready', 'placeholders' => ['url']],
        'password_reset' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Reset your password', 'placeholders' => ['url', 'minutes']],
        'password_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Your password was changed', 'placeholders' => ['date']],
        'verify_new_email' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Verify your new email address', 'placeholders' => ['otp']],
        'confirm_old_email' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Confirm your email address change', 'placeholders' => ['otp']],
        'confirm_mobile_number_change' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Confirm your mobile number change', 'placeholders' => ['otp']],
        'email_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Your email address was changed', 'placeholders' => ['new_email', 'date']],
        'two_factor_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Two-step verification was turned {{state}}', 'placeholders' => ['state', 'date']],
        'account_locked' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Sign-in to your account is paused', 'placeholders' => ['minutes', 'url']],
        'account_deleted' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{app_name}} account was closed', 'placeholders' => []],
        'sales_manager_email' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Meet your new sales manager', 'placeholders' => ['manager_first_name', 'manager_last_name', 'manager_email', 'manager_code', 'manager_mobile', 'manager_skype']],
        'account_manager_email' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Meet your new account manager', 'placeholders' => ['manager_first_name', 'manager_last_name', 'manager_email', 'manager_code', 'manager_mobile', 'manager_skype']],
        'new_signup' => ['group' => 'account', 'to' => 'admin', 'required' => false, 'subject' => 'New sign-up: {{email}}', 'placeholders' => ['email', 'details', 'url']],

        // Orders and subscriptions
        'order_confirmed' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your order is ready', 'placeholders' => ['orders', 'url', 'invoiceurl', 'number', 'knowledge_base']],
        'invoice_created' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Invoice {{number}} is ready to pay', 'placeholders' => ['number', 'total', 'content', 'invoiceurl']],
        'invoice_overdue' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Reminder: invoice {{number}} is unpaid', 'placeholders' => ['number', 'total', 'date', 'invoiceurl']],
        'subscription_expiring' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription ends on {{expiry}}', 'placeholders' => ['number', 'product', 'expiry', 'url', 'product_type', 'deletionDate']],
        'subscription_expired' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription has ended', 'placeholders' => ['number', 'product', 'expiry', 'url', 'product_type', 'deletionDate']],
        'subscription_extended' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription was extended', 'placeholders' => ['number', 'product', 'expiry', 'url']],
        'order_cancelled' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your order {{number}} was cancelled', 'placeholders' => ['number', 'product']],
        'license_reissued' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} license was reset', 'placeholders' => ['number', 'product', 'url']],
        'license_suspended' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} license was suspended', 'placeholders' => ['number', 'product']],
        'extras_changed' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your change to order {{number}} is scheduled', 'placeholders' => ['number', 'product', 'details', 'date', 'url']],

        // Payments
        'payment_receipt' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Payment received: {{total}}', 'placeholders' => ['total', 'details', 'url']],
        'open_payment_success' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Payment received: {{amount}}', 'placeholders' => ['amount', 'gateway', 'transaction_id', 'date']],
        'payment_failed' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'Your payment didn\'t go through', 'placeholders' => ['number', 'total', 'exception', 'url']],
        'payment_under_review' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'We received your payment and are checking it', 'placeholders' => ['number', 'total']],
        'refund_issued' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Refund of {{total}} issued', 'placeholders' => ['total', 'details', 'url']],
        'credit_added' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => '{{total}} was added to your account credit', 'placeholders' => ['total', 'reason', 'balance', 'url']],
        'admin_payment_alert' => ['group' => 'payments', 'to' => 'admin', 'required' => false, 'subject' => '{{heading}}', 'placeholders' => ['heading', 'message']],
        'payments_health_summary' => ['group' => 'payments', 'to' => 'admin', 'required' => false, 'subject' => 'Payments that need your attention', 'placeholders' => ['summary']],

        // Auto-renewal
        'auto_subscription_going_to_end' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription renews on {{expiry}}', 'placeholders' => ['number', 'product', 'expiry', 'renewPrice', 'product_type', 'deletionDate']],
        'auto_renewal_finish_setup' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Finish turning on auto-renewal', 'placeholders' => ['number', 'product', 'total', 'date', 'url']],
        'auto_renewal_on' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Auto-renewal is on', 'placeholders' => ['number', 'product', 'total', 'method', 'date', 'url']],
        'auto_renewal_action_required' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your bank needs you to approve this payment', 'placeholders' => ['number', 'product', 'total', 'deadline', 'url']],
        'auto_renewal_payment_failed' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your renewal payment didn\'t go through', 'placeholders' => ['number', 'product', 'total', 'reason', 'deadline', 'url']],
        'auto_renewal_amount_changed' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your renewal amount has changed', 'placeholders' => ['number', 'product', 'old_total', 'total', 'method', 'date', 'url']],
        'auto_renewal_amount_approve' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Please approve your new renewal amount', 'placeholders' => ['number', 'product', 'old_total', 'total', 'date', 'url']],
        'auto_renewal_cancelled' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Auto-renewal is off', 'placeholders' => ['number', 'product', 'reason', 'date', 'url']],

        // Cloud
        'cloud_created' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} instance is ready', 'placeholders' => ['product', 'domain', 'url', 'details']],
        'cloud_failed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'We\'re finishing your {{product}} setup', 'placeholders' => ['product', 'number']],
        'cloud_plan_changed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} plan was changed', 'placeholders' => ['product', 'number', 'details', 'url']],
        'cloud_domain_changed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} address was changed', 'placeholders' => ['product', 'number', 'domain', 'url']],
        'cloud_deleted' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} instance was deleted', 'placeholders' => ['product', 'number', 'reason']],

        // Contact
        'contact_us' => ['group' => 'contact', 'to' => 'admin', 'required' => false, 'subject' => 'New message from the contact form', 'placeholders' => ['message', 'email', 'mobile', 'ip_address', 'request_url']],
        'demo_request' => ['group' => 'contact', 'to' => 'admin', 'required' => false, 'subject' => 'Demo request for {{product}}', 'placeholders' => ['message', 'email', 'mobile', 'ip_address', 'request_url', 'product']],
        'contact_received' => ['group' => 'contact', 'to' => 'customer', 'required' => false, 'subject' => 'We received your message', 'placeholders' => []], // never echoes the message: the form must not relay text to any address

        // Admin and system
        'report_ready' => ['group' => 'system', 'to' => 'admin', 'required' => false, 'subject' => 'Your {{report}} report is ready', 'placeholders' => ['report', 'url']],
        'report_failed' => ['group' => 'system', 'to' => 'admin', 'required' => false, 'subject' => 'Your {{report}} report couldn\'t be created', 'placeholders' => ['report', 'reason']],
        'system_alert' => ['group' => 'system', 'to' => 'admin', 'required' => false, 'subject' => '{{heading}}', 'placeholders' => ['heading', 'message']],
    ];

    /** Old keys and the email they became; the seeder moves admins' edits across. */
    public const array RENAMED = [
        'welcome_mail' => 'verify_email',
        'registration_mail' => 'account_created_by_admin',
        'forgot_password_mail' => 'password_reset',
        'order_mail' => 'order_confirmed',
        'invoice_mail' => 'invoice_created',
        'subscription_going_to_end_mail' => 'subscription_expiring',
        'subscription_over_mail' => 'subscription_expired',
    ];

    /** Emails no longer sent: merged into another one, or never sent by anything. */
    public const array RETIRED = [
        'payment_successfull', 'open_payment_failed', 'open_payment_admin_success',
        'open_payment_admin_failed', 'stripe_subscription_authentication', 'razorpay_autorenew_setup',
    ];

    /** Emails that start switched off. */
    public const array OFF_BY_DEFAULT = ['new_signup'];

    public static function isRequired(string $key): bool
    {
        return self::EMAILS[$key]['required'] ?? false;
    }
}
