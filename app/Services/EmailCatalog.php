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
        'account_created_by_admin' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Set up your {{app_name}} account', 'placeholders' => ['url']],
        'password_reset' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Reset your {{app_name}} password', 'placeholders' => ['url', 'minutes']],
        'password_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Your password was changed', 'placeholders' => ['date']],
        'verify_new_email' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Verify your new email address', 'placeholders' => ['otp']],
        'confirm_old_email' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Confirm your email address change', 'placeholders' => ['otp']],
        'confirm_mobile_number_change' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Confirm your mobile number change', 'placeholders' => ['otp']],
        'email_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Your email address was changed', 'placeholders' => ['new_email', 'date']],
        'two_factor_changed' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Two-step verification was turned {{state}}', 'placeholders' => ['state', 'date']],
        'account_locked' => ['group' => 'account', 'to' => 'customer', 'required' => true, 'subject' => 'Sign-in to your account is paused', 'placeholders' => ['minutes', 'url']],
        'account_deleted' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{app_name}} account was closed', 'placeholders' => []],
        'sales_manager_email' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Meet your {{app_name}} sales manager', 'placeholders' => ['manager_first_name', 'manager_last_name', 'manager_email', 'manager_code', 'manager_mobile', 'manager_skype', 'manager_teams']],
        'account_manager_email' => ['group' => 'account', 'to' => 'customer', 'required' => false, 'subject' => 'Meet your {{app_name}} account manager', 'placeholders' => ['manager_first_name', 'manager_last_name', 'manager_email', 'manager_code', 'manager_mobile', 'manager_skype', 'manager_teams']],
        'new_signup' => ['group' => 'account', 'to' => 'admin', 'required' => false, 'subject' => 'New registration for {{app_name}}', 'placeholders' => ['email', 'details', 'url']],

        // Orders and licenses
        'order_confirmed' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{app_name}} order is confirmed', 'placeholders' => ['orders', 'url', 'invoiceurl', 'number', 'knowledge_base', 'order_details']],
        'subscription_expiring' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => '{{product}} coverage ends on {{expiry}}', 'placeholders' => ['number', 'product', 'expiry', 'url', 'product_type', 'deletionDate', 'details']],
        'subscription_expired' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => '{{product}} coverage ended on {{expiry}}', 'placeholders' => ['number', 'product', 'expiry', 'url', 'product_type', 'deletionDate', 'details']],
        'order_cancelled' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your order {{number}} was cancelled', 'placeholders' => ['number', 'product']],
        'license_reissued' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'The activations for your {{product}} license were reset', 'placeholders' => ['number', 'product', 'url']],
        'license_suspended' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} license was suspended', 'placeholders' => ['number', 'product']],
        'extras_changed' => ['group' => 'orders', 'to' => 'customer', 'required' => false, 'subject' => 'An add-on change is scheduled for order {{number}}', 'placeholders' => ['number', 'product', 'details', 'date', 'url']],

        // Invoices and payments
        'invoice_created' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'Invoice {{number}} is ready', 'placeholders' => ['number', 'total', 'content', 'invoiceurl']],
        'invoice_overdue' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'Invoice reminder for {{number}}', 'placeholders' => ['number', 'total', 'date', 'invoiceurl']],
        'payment_receipt' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Payment receipt for {{total}}', 'placeholders' => ['total', 'details', 'url']],
        'open_payment_success' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Payment receipt for {{amount}}', 'placeholders' => ['amount', 'gateway', 'transaction_id', 'date', 'details']],
        'payment_failed' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'Payment for invoice {{number}} could not be completed', 'placeholders' => ['number', 'total', 'exception', 'url']],
        'payment_under_review' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => 'We are reviewing your payment for invoice {{number}}', 'placeholders' => ['number', 'total', 'url']],
        'refund_issued' => ['group' => 'payments', 'to' => 'customer', 'required' => true, 'subject' => 'Refund of {{total}} issued', 'placeholders' => ['total', 'details', 'url']],
        'credit_added' => ['group' => 'payments', 'to' => 'customer', 'required' => false, 'subject' => '{{total}} was added to your account credit', 'placeholders' => ['total', 'reason', 'balance', 'url']],
        'admin_payment_alert' => ['group' => 'payments', 'to' => 'admin', 'required' => false, 'subject' => '{{heading}}', 'placeholders' => ['heading', 'message']],
        'payments_health_summary' => ['group' => 'payments', 'to' => 'admin', 'required' => false, 'subject' => 'Daily payments review for {{app_name}}', 'placeholders' => ['summary']],

        // Renewals (billing engine)
        'renewal_upcoming' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} renews on {{date}}', 'placeholders' => ['number', 'product', 'date', 'total', 'method', 'note', 'details', 'url']],
        'subscription_extended' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} coverage was extended', 'placeholders' => ['number', 'product', 'expiry', 'url']],
        'renewal_pay_manually' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Please pay your {{product}} renewal', 'placeholders' => ['number', 'product', 'total', 'reason', 'url']],
        'renewal_payment_failed' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Your {{product}} renewal payment could not be completed', 'placeholders' => ['number', 'product', 'total', 'reason', 'next_retry', 'details', 'url', 'update_url']],
        'renewal_action_required' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Approve your {{product}} renewal payment', 'placeholders' => ['number', 'product', 'total', 'deadline', 'details', 'url']],
        'payment_method_expiring' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{method}} expires before your next renewal', 'placeholders' => ['method', 'date', 'url']],
        'payment_method_invalid' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Your {{method}} can no longer be charged', 'placeholders' => ['method', 'reason', 'url']],
        'subscription_past_due' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Your {{product}} renewal is overdue', 'placeholders' => ['number', 'product', 'total', 'date', 'url']],
        'subscription_suspended' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => true, 'subject' => 'Your {{product}} service is suspended', 'placeholders' => ['number', 'product', 'total', 'url', 'note']],
        'subscription_cancel_scheduled' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription will end on {{date}}', 'placeholders' => ['number', 'product', 'date', 'url']],
        'subscription_cancel_undone' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription will continue', 'placeholders' => ['number', 'product', 'date', 'url']],
        'subscription_cancelled' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} subscription has ended', 'placeholders' => ['number', 'product', 'reason', 'url']],
        'auto_renewal_on' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Auto-renewal is on for {{product}}', 'placeholders' => ['number', 'product', 'method', 'date', 'url']],
        'auto_renewal_off' => ['group' => 'auto_renewal', 'to' => 'customer', 'required' => false, 'subject' => 'Auto-renewal is off for {{product}}', 'placeholders' => ['number', 'product', 'reason', 'url', 'date']],

        // Cloud
        'cloud_created' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} workspace is ready', 'placeholders' => ['product', 'domain', 'url', 'details']],
        'cloud_failed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'There is an issue with your {{product}} workspace', 'placeholders' => ['product', 'number', 'status']],
        'cloud_plan_changed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your new {{product}} plan is active', 'placeholders' => ['product', 'number', 'details', 'url']],
        'cloud_domain_changed' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} workspace has a new address', 'placeholders' => ['product', 'number', 'domain', 'url']],
        'cloud_deleted' => ['group' => 'cloud', 'to' => 'customer', 'required' => false, 'subject' => 'Your {{product}} workspace was deleted', 'placeholders' => ['product', 'number', 'reason', 'details']],

        // Contact
        'contact_us' => ['group' => 'contact', 'to' => 'admin', 'required' => false, 'subject' => 'New contact form submission', 'placeholders' => ['message', 'email', 'mobile', 'ip_address', 'request_url', 'details']],
        'demo_request' => ['group' => 'contact', 'to' => 'admin', 'required' => false, 'subject' => 'Demo request for {{product}}', 'placeholders' => ['message', 'email', 'mobile', 'ip_address', 'request_url', 'product', 'details']],
        'contact_received' => ['group' => 'contact', 'to' => 'customer', 'required' => false, 'subject' => 'We received your {{request_type}}', 'placeholders' => ['request_type', 'guidance']], // never echoes the message: the form must not relay text to any address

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
        // Auto-renewal through gateway subscriptions, replaced by the billing engine's renewal emails.
        'auto_subscription_going_to_end', 'auto_renewal_finish_setup', 'auto_renewal_action_required', 'auto_renewal_payment_failed',
        'auto_renewal_amount_changed', 'auto_renewal_amount_approve', 'auto_renewal_cancelled',
    ];

    /** Emails that start switched off. */
    public const array OFF_BY_DEFAULT = ['new_signup'];

    public static function isRequired(string $key): bool
    {
        return self::EMAILS[$key]['required'] ?? false;
    }
}
