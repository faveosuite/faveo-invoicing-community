<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\Model\Helpdesk\InvoicePaymentLink;
use App\Model\Order\Invoice;
use App\Services\Payment\InvoicePaymentService;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Signed, expiring guest payment links for an invoice: the client opens
 * /pay/invoice/{id}?link=…&expires=…&signature=… and pays without logging in.
 *
 * A link is valid only while all of these hold: the signature matches, it has not expired, the
 * nonce matches a stored link for this invoice, and staff have not revoked it.
 */
final class PaymentLinkService
{
    public function __construct(private readonly InvoicePaymentService $payments)
    {
    }

    /**
     * @return array{link: InvoicePaymentLink, url: string}
     */
    public function create(Invoice $invoice, int $hours, ?User $creator): array
    {
        if (! config('helpdesk.payment_links.enabled', true)) {
            throw new HelpdeskActionException('payment_links_disabled', __('helpdesk.payment_links_disabled'));
        }
        if ($this->payments->outstanding($invoice) <= 0) {
            throw new HelpdeskActionException('invoice_already_paid', __('helpdesk.invoice_already_paid'));
        }

        $nonce = Str::random(40);
        $expiresAt = now()->addHours($hours)->startOfSecond();

        $link = InvoicePaymentLink::create([
            'invoice_id' => $invoice->id,
            'nonce_hash' => hash('sha256', $nonce),
            'expires_at' => $expiresAt,
            'created_by' => $creator?->id,
            'source' => 'helpdesk',
        ]);

        return ['link' => $link, 'url' => SignedLink::make(self::path($invoice->id), ['link' => $nonce], $expiresAt)];
    }

    /**
     * The link a guest request carries (link, expires, signature as query or body fields), or null
     * when it is missing, tampered with, expired, revoked or for another invoice.
     */
    public function resolve(Request $request, int $invoiceId): ?InvoicePaymentLink
    {
        $nonce = (string) $request->input('link', '');
        $expires = (string) $request->input('expires', '');
        $signature = (string) $request->input('signature', '');

        if ($nonce === '' || ! ctype_digit($expires)
            || ! SignedLink::verify(self::path($invoiceId), ['link' => $nonce, 'expires' => $expires], $signature)) {
            return null;
        }

        $link = InvoicePaymentLink::where('nonce_hash', hash('sha256', $nonce))->first();

        return $link instanceof InvoicePaymentLink && $link->invoice_id === $invoiceId && $link->isUsable() ? $link : null;
    }

    public function markUsed(InvoicePaymentLink $link): void
    {
        if ($link->used_at === null) {
            $link->forceFill(['used_at' => now()])->save();
        }
    }

    public function revoke(InvoicePaymentLink $link, ?User $by): void
    {
        if ($link->revoked_at === null) {
            $link->forceFill(['revoked_at' => now(), 'revoked_by' => $by?->id])->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(InvoicePaymentLink $link): array
    {
        return [
            'id' => $link->id,
            'invoice_id' => $link->invoice_id,
            'status' => $link->status(),
            'expires_at' => self::iso($link->expires_at),
            'created_at' => self::iso($link->created_at),
            'created_by' => $link->created_by,
            'used_at' => self::iso($link->used_at),
            'revoked_at' => self::iso($link->revoked_at),
        ];
    }

    public static function path(int $invoiceId): string
    {
        return 'pay/invoice/'.$invoiceId;
    }

    private static function iso(?Carbon $date): ?string
    {
        return $date?->toJSON();
    }
}
