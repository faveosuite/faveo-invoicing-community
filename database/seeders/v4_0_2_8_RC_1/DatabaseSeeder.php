<?php

declare(strict_types=1);

namespace Database\Seeders\v4_0_2_8_RC_1;

use App\Services\Payment\AutoRenewal\LegacyAutoRenewalMover;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->paymentUnderReviewEmailTemplate();
        $this->paymentsHealthSummaryEmailTemplate();
        $this->autoRenewalEmailTemplates();
        $this->moveLegacyAutoRenewals(); // after the templates: it sends auto-renewal emails
    }

    /**
     * The old auto-renewal engine is gone in this release: move its customers onto the new one (Stripe and Razorpay
     * calls, some customer emails), then drop its columns. Runs here, not in a migration, because the update runs
     * every migration before any seeder and the move needs the old columns. Safe to run again.
     */
    public function moveLegacyAutoRenewals(): void
    {
        if (! Schema::hasColumn('auto_renewals', 'payment_method')) {
            return;
        }

        $report = resolve(LegacyAutoRenewalMover::class)->run();
        Log::info('Moved legacy auto-renewals to the new engine', ['orders' => $report]);
        $this->command->table(['Order', 'Before', 'Done', 'Dates'], $report);

        $this->dropLegacyAutoRenewalColumns();
    }

    public function dropLegacyAutoRenewalColumns(): void
    {
        $deleted = DB::table('auto_renewals')->whereNull('status')->orWhereNull('gateway')->delete();
        $this->command->info("Deleted {$deleted} old auto-renewal row(s) that were never in use.");

        // The table rebuild re-checks foreign keys, and production has rows whose user was deleted.
        Schema::disableForeignKeyConstraints();
        Schema::table('auto_renewals', function (Blueprint $table) {
            $table->dropUnique('auto_renewals_order_gateway_unique');
        });
        Schema::table('auto_renewals', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'customer_id', 'payment_intent_id', 'invoice_number']);
            $table->string('gateway', 20)->nullable(false)->change();
        });
        Schema::enableForeignKeyConstraints();

        if (Schema::hasColumn('subscriptions', 'subscribe_id')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->dropIndex('subscriptions_subscribe_id_index');
                $table->dropColumn(['autoRenew_status', 'rzp_subscription', 'subscribe_id']);
            });
        }
        if (Schema::hasColumn('status_settings', 'stripe_auto_renewal_engine')) {
            Schema::table('status_settings', function (Blueprint $table) {
                $table->dropColumn(['stripe_auto_renewal_engine', 'razorpay_auto_renewal_engine']);
            });
        }
    }

    /** Sent to the customer when a payment was received but has to be checked by hand (duplicate, wrong amount...). */
    public function paymentUnderReviewEmailTemplate(): void
    {
        if (! DB::table('template_types')->where('name', 'payment_under_review')->exists()) {
            DB::table('template_types')->insert(['name' => 'payment_under_review', 'selected_template_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        $typeId = DB::table('template_types')->where('name', 'payment_under_review')->value('id');

        $this->seedTemplate('We received your payment and are checking it', $typeId, '
<table style="background: #f2f2f2; width: 700px;" border="0" cellspacing="0" cellpadding="0">
   <tbody>
   <tr>
   <td style="width: 30px;">&nbsp;</td>
   <td style="width: 640px; padding-top: 30px;">
   <h2 style="color: #333; font-family: Arial, sans-serif; font-size: 18px; font-weight: bold; padding: 0; margin: 0;">{{logo}}</h2>
   </td>
   <td style="width: 30px;">&nbsp;</td>
   </tr>
   <tr>
   <td style="width: 30px;">&nbsp;</td>
   <td style="width: 640px; padding-top: 30px;">
   <table style="width: 640px; border-bottom: 1px solid #ccc;" border="0" cellspacing="0" cellpadding="0">
   <tbody>
   <tr>
   <td style="background: #fff; border-left: 1px solid #ccc; border-top: 1px solid #ccc; width: 40px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   <td style="background: #fff; border-top: 1px solid #ccc; padding: 40px 0 10px 0; width: 560px;" align="left">Dear {{name}},<br /><br />
   <h1 style="color: #0088cc; font-family: Arial, sans-serif; font-size: 24px; font-weight: bold; padding: 0; margin: 0;">We received your payment and are checking it</h1>
   </td>
   <td style="background: #fff; border-right: 1px solid #ccc; border-top: 1px solid #ccc; width: 40px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   </tr>
   <tr>
   <td style="background: #fff; border-left: 1px solid #ccc; width: 40px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   <td style="background: #fff; padding: 0 0 40px 0; width: 560px;" align="left">
   <p style="color: #333; font-family: Arial, sans-serif; font-size: 14px; line-height: 20px; text-align: left;">We received your payment of {{total}} for invoice {{number}}, but it needs a quick check by our team before we apply it. For example, the invoice may already be paid, or the amount may differ from what is due.</p>
   <p style="color: #333; font-family: Arial, sans-serif; font-size: 14px; line-height: 20px; text-align: left;"><strong>You do not need to pay again.</strong> We will apply the payment or refund it, and email you when it is done.</p>
   </td>
   <td style="background: #fff; border-right: 1px solid #ccc; width: 40px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   </tr>
   </tbody>
   </table>
   </td>
   <td style="width: 30px;">&nbsp;</td>
   </tr>
   <tr>
   <td style="width: 30px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   <td style="padding: 20px 0 10px 0; width: 640px;" align="left">{{contact}}</td>
   <td style="width: 30px; padding-top: 10px; padding-bottom: 10px;">&nbsp;</td>
   </tr>
   </tbody>
   </table>
   <p>&nbsp;</p>');
    }

    /** Daily admin email listing payment problems (sent only when there is something to report). */
    public function paymentsHealthSummaryEmailTemplate(): void
    {
        if (! DB::table('template_types')->where('name', 'payments_health_summary')->exists()) {
            DB::table('template_types')->insert(['name' => 'payments_health_summary', 'selected_template_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        $typeId = DB::table('template_types')->where('name', 'payments_health_summary')->value('id');

        $this->seedTemplate('Payments that need your attention', $typeId, '
<div style="font-family: Arial, sans-serif; font-size: 14px; color: #333;">
   <h2 style="font-size: 18px;">Payments that need your attention</h2>
   {{summary}}
   <p>Held payments were emailed to you one by one with their gateway charge id: refund them from the Stripe or Razorpay dashboard, or apply them by hand.</p>
</div>');
    }

    /** Customer emails for each auto-renewal state change (design 8). */
    public function autoRenewalEmailTemplates(): void
    {
        $templates = [
            'auto_renewal_finish_setup' => ['Finish turning on auto-renewal', [
                'Auto-renewal for order {{number}} ({{product}}) is not on yet: it needs your approval once.',
                'Nothing is charged now. The first charge of {{total}} happens on {{date}}.',
                '<a href="{{url}}">Approve auto-renewal</a>',
            ]],
            'auto_renewal_on' => ['Auto-renewal is on', [
                'Auto-renewal is on for order {{number}} ({{product}}).',
                'We will charge {{total}} to {{method}} on {{date}}, and every period after that until you turn it off.',
                'You can turn it off or change the payment method any time from <a href="{{url}}">your order</a>.',
            ]],
            'auto_renewal_action_required' => ['Your bank needs you to approve this payment', [
                'Your bank asked you to approve the renewal payment of {{total}} for order {{number}} ({{product}}).',
                'Please approve it before {{deadline}} so your service is not interrupted.',
                '<a href="{{url}}">Approve the payment</a>',
            ]],
            'auto_renewal_payment_failed' => ['Your payment didn\'t go through, we\'ll try again', [
                'The renewal payment of {{total}} for order {{number}} ({{product}}) did not go through. {{reason}}',
                'We will try again automatically. Your service keeps working until {{deadline}}.',
                'If your card changed, <a href="{{url}}">update the payment method</a>.',
            ]],
            'auto_renewal_amount_changed' => ['Your renewal amount has changed', [
                'The renewal amount for order {{number}} ({{product}}) has changed from {{old_total}} to {{total}}.',
                'The next charge of {{total}} goes to {{method}} on {{date}}. You don\'t need to do anything.',
                'You can turn auto-renewal off or change the payment method any time from <a href="{{url}}">your order</a>.',
            ]],
            'auto_renewal_amount_approve' => ['Please approve your new renewal amount', [
                'The renewal amount for order {{number}} ({{product}}) has changed from {{old_total}} to {{total}}.',
                'Razorpay needs you to approve the new amount once. Nothing is charged now; the next charge of {{total}} is on {{date}}.',
                'Until you approve, auto-renewal stays on at {{old_total}}. <a href="{{url}}">Approve the new amount</a>',
            ]],
            'auto_renewal_cancelled' => ['Auto-renewal is off', [
                'Auto-renewal for order {{number}} ({{product}}) is now off. {{reason}}',
                'Your service stays active until {{date}}. You can renew it or turn auto-renewal on again from <a href="{{url}}">your order</a>.',
            ]],
        ];

        foreach ($templates as $type => [$title, $paragraphs]) {
            if (! DB::table('template_types')->where('name', $type)->exists()) {
                DB::table('template_types')->insert(['name' => $type, 'selected_template_id' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->seedTemplate($title, (int) DB::table('template_types')->where('name', $type)->value('id'), $this->frame($title, $paragraphs));
        }
    }

    /** @param list<string> $paragraphs */
    private function frame(string $title, array $paragraphs): string
    {
        $body = implode('', array_map(fn (string $p): string => '<p style="color: #333; font-family: Arial, sans-serif; font-size: 14px; line-height: 20px; text-align: left;">'.$p.'</p>', $paragraphs));

        return '
<table style="background: #f2f2f2; width: 700px;" border="0" cellspacing="0" cellpadding="0"><tbody>
<tr><td style="width: 30px;">&nbsp;</td><td style="width: 640px; padding-top: 30px;"><h2 style="color: #333; font-family: Arial, sans-serif; font-size: 18px; font-weight: bold; padding: 0; margin: 0;">{{logo}}</h2></td><td style="width: 30px;">&nbsp;</td></tr>
<tr><td style="width: 30px;">&nbsp;</td><td style="width: 640px; padding-top: 30px;">
<table style="width: 640px; border-bottom: 1px solid #ccc;" border="0" cellspacing="0" cellpadding="0"><tbody>
<tr><td style="background: #fff; border-left: 1px solid #ccc; border-top: 1px solid #ccc; width: 40px;">&nbsp;</td>
<td style="background: #fff; border-top: 1px solid #ccc; padding: 40px 0 10px 0; width: 560px;" align="left">Dear {{name}},<br /><br /><h1 style="color: #0088cc; font-family: Arial, sans-serif; font-size: 24px; font-weight: bold; padding: 0; margin: 0;">'.$title.'</h1></td>
<td style="background: #fff; border-right: 1px solid #ccc; border-top: 1px solid #ccc; width: 40px;">&nbsp;</td></tr>
<tr><td style="background: #fff; border-left: 1px solid #ccc; width: 40px;">&nbsp;</td><td style="background: #fff; padding: 0 0 40px 0; width: 560px;" align="left">'.$body.'</td><td style="background: #fff; border-right: 1px solid #ccc; width: 40px;">&nbsp;</td></tr>
</tbody></table></td><td style="width: 30px;">&nbsp;</td></tr>
<tr><td style="width: 30px;">&nbsp;</td><td style="padding: 20px 0 10px 0; width: 640px;" align="left">{{contact}}</td><td style="width: 30px;">&nbsp;</td></tr>
</tbody></table>
<p>&nbsp;</p>';
    }

    private function seedTemplate(string $name, int $typeId, string $html): void
    {
        DB::table('templates')->updateOrInsert(
            ['name' => $name],
            ['type' => $typeId, 'url' => '', 'data' => trim($html), 'created_at' => now(), 'updated_at' => now()]
        );
        $id = DB::table('templates')->where('name', $name)->value('id');

        DB::table('template_types')->where('id', $typeId)->update(['selected_template_id' => $id, 'updated_at' => now()]);
    }
}
