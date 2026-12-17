<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\License\Models\License;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationDomain;
use App\Services\Organization\DomainNormalizer;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

/**
 * Unified "find anything" for the helpdesk: exact order number, exact invoice number, full
 * licence code (answered masked), exact e-mail, domain, then any word of a name.
 */
class HelpdeskSearch
{
    public const TYPES = ['order', 'invoice', 'client', 'licence', 'organization'];

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    public function search(string $q, array $types, int $limit): array
    {
        $q = trim($q);
        $results = [];
        $want = fn (string $type): bool => in_array($type, $types, true);
        $push = function (array $row) use (&$results): void {
            $results[$row['type'].':'.$row['id']] ??= $row;
        };

        // Order and invoice numbers are shown as "#99000001" everywhere, so they are often typed
        // (or pasted) that way: a leading "#" is not part of the number.
        $number = (string) preg_replace('/^#\s*/', '', $q);

        // orders.number is an integer column: MySQL would read "acme" as 0 and "12ab" as 12.
        if ($want('order') && ctype_digit($number)) {
            foreach (Order::with(['productRelation:id,name', 'user:id,email'])->where('number', $number)->limit($limit)->get() as $order) {
                $push($this->orderRow($order, 'order'));
            }
        }

        if ($want('invoice') && $number !== '') {
            foreach (Invoice::with('user:id,email')->where('number', $number)->limit($limit)->get() as $invoice) {
                $push([
                    'type' => 'invoice',
                    'id' => $invoice->id,
                    // Same words as the invoice page: "₹1,500.00" and "Pending", not "1500.00 INR · pending".
                    'label' => '#'.$invoice->number.' · '.$this->displayAmount($invoice->grand_total, (string) $invoice->currency).' · '.Str::ucfirst(Str::lower((string) $invoice->status)),
                    'client_id' => $invoice->user_id,
                    'client_email' => $invoice->user?->email,
                    'links' => ['admin_url' => RecordPresenter::adminUrl('invoices/'.$invoice->id)],
                ]);
            }
        }

        // A licence code must be typed in full; it is never echoed back.
        if ($want('licence') && strlen($q) >= 12 && ! str_contains($q, '@') && ! str_contains($q, ' ')) {
            // orders.serial_key is stored encrypted; licenses.license_code holds the plain code.
            $numbers = License::where('license_code', $q)->limit($limit)->pluck('license_order_number');
            foreach (Order::with(['productRelation:id,name', 'user:id,email'])->whereIn('number', $numbers)->limit($limit)->get() as $order) {
                $push($this->orderRow($order, 'licence'));
            }
        }

        if (str_contains($q, '@')) {
            if ($want('client')) {
                foreach (User::withTrashed()->where('role', '!=', 'admin')->where(DB::raw('LOWER(email)'), strtolower($q))->limit($limit)->get() as $user) {
                    $push($this->clientRow($user));
                }
            }
            if ($want('organization')) {
                $orgIds = DB::table('organization_user')->join('users', 'users.id', '=', 'organization_user.user_id')
                    ->where(DB::raw('LOWER(users.email)'), strtolower($q))->pluck('organization_user.organization_id');
                foreach (Organization::with('domains')->whereIn('id', $orgIds)->limit($limit)->get() as $org) {
                    $push($this->organizationRow($org));
                }
            }
        }

        $domain = ! str_contains($q, '@') ? DomainNormalizer::normalize($q) : null;
        if ($domain !== null) {
            if ($want('order')) {
                $numbers = License::where('license_domain', $domain)->orWhere('license_domain', 'www.'.$domain)->limit($limit)->pluck('license_order_number');
                $orders = Order::with(['productRelation:id,name', 'user:id,email'])
                    ->where(fn ($w) => $w->whereIn('number', $numbers)->orWhere('domain', $domain)->orWhere('domain', 'like', likePattern('//'.$domain)))
                    ->limit($limit)->get();
                foreach ($orders as $order) {
                    $push($this->orderRow($order, 'order'));
                }
            }
            if ($want('organization')) {
                foreach (OrganizationDomain::with('organization.domains')->where('domain', $domain)->whereHas('organization')->get() as $row) {
                    if ($row->organization instanceof Organization) {
                        $push($this->organizationRow($row->organization));
                    }
                }
            }
        }

        // Any word of a name (at least two characters), only when nothing exact matched: "smith" finds
        // Jane Smith and "widgets" finds Acme Widgets Ltd. Names that start with the text come first.
        if ($results === [] && mb_strlen($q) >= 2 && ! str_contains($q, '@')) {
            $escaped = addcslashes($q, '%_\\');
            $prefix = $escaped.'%';
            $word = '% '.$escaped.'%';
            if ($want('client')) {
                $fullName = "CONCAT(first_name, ' ', last_name)";
                $clients = User::where('role', '!=', 'admin')
                    ->where(fn ($w) => $w->where(DB::raw($fullName), 'like', $prefix)
                        ->orWhere(DB::raw($fullName), 'like', $word)
                        ->orWhere('last_name', 'like', $prefix)
                        ->orWhere('company', 'like', $prefix)
                        ->orWhere('company', 'like', $word)
                        ->orWhere('email', 'like', $prefix))
                    ->orderByRaw("CASE WHEN {$fullName} LIKE ? OR company LIKE ? OR email LIKE ? THEN 0 ELSE 1 END", [$prefix, $prefix, $prefix])
                    ->orderBy('first_name')->limit($limit)->get();
                foreach ($clients as $user) {
                    $push($this->clientRow($user));
                }
            }
            if ($want('organization')) {
                // "acme" finds Acme Ltd by its name or by a domain such as acme.test.
                $orgs = Organization::with('domains')
                    ->where(fn ($w) => $w->where('name', 'like', $prefix)
                        ->orWhere('name', 'like', $word)
                        ->orWhereHas('domains', fn ($d) => $d->where('domain', 'like', strtolower($prefix))))
                    ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', [$prefix])
                    ->orderBy('name')->limit($limit)->get();
                foreach ($orgs as $org) {
                    $push($this->organizationRow($org));
                }
            }
        }

        return array_slice(array_values($results), 0, $limit);
    }

    /**
     * An amount as the admin screens show it ("₹1,500.00"); a code that is not a currency keeps the plain form.
     */
    private function displayAmount(mixed $value, string $currency): string
    {
        try {
            $formatted = $currency !== '' ? Number::currency((float) $value, $currency, 'en') : false;
        } catch (Throwable) {
            $formatted = false;
        }

        return is_string($formatted) && $formatted !== '' ? $formatted : trim($currency.' '.RecordPresenter::money($value));
    }

    /**
     * @return array<string, mixed>
     */
    private function orderRow(Order $order, string $type): array
    {
        return [
            'type' => $type,
            'id' => $order->id,
            'label' => '#'.$order->number.' · '.($order->productRelation->name ?? '').($type === 'licence' ? ' · '.LicenceMask::mask($order->serial_key) : ''),
            'client_id' => (int) $order->client,
            'client_email' => $order->user?->email,
            'links' => ['admin_url' => RecordPresenter::adminUrl('orders/'.$order->id)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clientRow(User $user): array
    {
        return [
            'type' => 'client',
            'id' => $user->id,
            'label' => trim($user->first_name.' '.$user->last_name).' <'.$user->email.'>',
            'client_id' => $user->id,
            'client_email' => $user->email,
            'suspended' => $user->trashed(),
            'links' => ['admin_url' => RecordPresenter::adminUrl(RecordPresenter::clientAdminPath($user))],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function organizationRow(Organization $org): array
    {
        $domains = $org->domains->pluck('domain')->all();

        return [
            'type' => 'organization',
            'id' => $org->id,
            'label' => $org->name.($domains !== [] ? ' ('.implode(', ', $domains).')' : ''),
            // what it is already linked to, so the helpdesk can say so before an agent links it again
            'external_refs' => $org->externalRefs()->get(['system', 'external_id'])
                ->map(fn ($ref) => ['system' => $ref->system, 'external_id' => (string) $ref->external_id])->values()->all(),
            'links' => ['admin_url' => RecordPresenter::adminUrl('organizations/'.$org->id)],
        ];
    }
}
