<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use App\License\Models\License;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Organization\Organization;
use App\Model\Organization\OrganizationDomain;
use App\Services\Organization\DomainNormalizer;
use App\Services\Organization\OrganizationPresenter;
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

    /** Eager loads for an order row: its product name and its client's e-mail. */
    private const ORDER_RELATIONS = ['productRelation:id,name', self::USER_EMAIL];

    private const USER_EMAIL = 'user:id,email';

    private const ORGANIZATION = 'organization';

    private const DOMAINS = 'domains';

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    public function search(string $q, array $types, int $limit): array
    {
        $q = trim($q);

        // Order and invoice numbers are shown as "#99000001" everywhere, so they are often typed
        // (or pasted) that way: a leading "#" is not part of the number.
        $number = (string) preg_replace('/^#\s*/', '', $q);

        $results = [];
        $exact = [
            fn () => $this->byOrderNumber($number, $types, $limit),
            fn () => $this->byInvoiceNumber($number, $types, $limit),
            fn () => $this->byLicenceCode($q, $types, $limit),
            fn () => $this->byEmail($q, $types, $limit),
            fn () => $this->byDomain($q, $types, $limit),
        ];
        foreach ($exact as $finder) {
            self::collect($results, $finder());
        }

        // Any word of a name (at least two characters), only when nothing exact matched: "smith" finds
        // Jane Smith and "widgets" finds Acme Widgets Ltd. Names that start with the text come first.
        if ($results === [] && mb_strlen($q) >= 2 && ! str_contains($q, '@')) {
            self::collect($results, $this->byName($q, $types, $limit));
        }

        return array_slice(array_values($results), 0, $limit);
    }

    /**
     * Adds rows, keeping the first row seen for each type and id.
     *
     * @param  array<string, array<string, mixed>>  $results
     * @param  iterable<array<string, mixed>>  $rows
     */
    private static function collect(array &$results, iterable $rows): void
    {
        foreach ($rows as $row) {
            $results[$row['type'].':'.$row['id']] ??= $row;
        }
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byOrderNumber(string $number, array $types, int $limit): array
    {
        // orders.number is an integer column: MySQL would read "acme" as 0 and "12ab" as 12.
        if (! in_array('order', $types, true) || ! ctype_digit($number)) {
            return [];
        }

        $orders = Order::with(self::ORDER_RELATIONS)->where('number', $number)->limit($limit)->get();

        return array_values($orders->map(fn (Order $order) => $this->orderRow($order, 'order'))->all());
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byInvoiceNumber(string $number, array $types, int $limit): array
    {
        if (! in_array('invoice', $types, true) || $number === '') {
            return [];
        }

        $invoices = Invoice::with(self::USER_EMAIL)->where('number', $number)->limit($limit)->get();

        return array_values($invoices->map(fn (Invoice $invoice) => $this->invoiceRow($invoice))->all());
    }

    /**
     * A licence code must be typed in full; it is never echoed back.
     *
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byLicenceCode(string $q, array $types, int $limit): array
    {
        if (! in_array('licence', $types, true) || strlen($q) < 12 || str_contains($q, '@') || str_contains($q, ' ')) {
            return [];
        }

        // orders.serial_key is stored encrypted; licenses.license_code holds the plain code.
        $numbers = License::where('license_code', $q)->limit($limit)->pluck('license_order_number');

        $orders = Order::with(self::ORDER_RELATIONS)->whereIn('number', $numbers)->limit($limit)->get();

        return array_values($orders->map(fn (Order $order) => $this->orderRow($order, 'licence'))->all());
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byEmail(string $q, array $types, int $limit): array
    {
        if (! str_contains($q, '@')) {
            return [];
        }
        $email = strtolower($q);
        $rows = [];
        if (in_array('client', $types, true)) {
            foreach (User::withTrashed()->where('role', '!=', 'admin')->where(DB::raw('LOWER(email)'), $email)->limit($limit)->get() as $user) {
                $rows[] = $this->clientRow($user);
            }
        }
        if (in_array(self::ORGANIZATION, $types, true)) {
            $orgIds = DB::table('organization_user')->join('users', 'users.id', '=', 'organization_user.user_id')
                ->where(DB::raw('LOWER(users.email)'), $email)->pluck('organization_user.organization_id');
            foreach (Organization::with([self::DOMAINS, OrganizationPresenter::SALES_MANAGER])->whereIn('id', $orgIds)->limit($limit)->get() as $org) {
                $rows[] = $this->organizationRow($org);
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byDomain(string $q, array $types, int $limit): array
    {
        $domain = ! str_contains($q, '@') ? DomainNormalizer::normalize($q) : null;
        if ($domain === null) {
            return [];
        }
        $rows = [];
        if (in_array('order', $types, true)) {
            $numbers = License::where('license_domain', $domain)->orWhere('license_domain', 'www.'.$domain)->limit($limit)->pluck('license_order_number');
            $orders = Order::with(self::ORDER_RELATIONS)
                ->where(fn ($w) => $w->whereIn('number', $numbers)->orWhere('domain', $domain)->orWhere('domain', 'like', likePattern('//'.$domain)))
                ->limit($limit)->get();
            foreach ($orders as $order) {
                $rows[] = $this->orderRow($order, 'order');
            }
        }
        if (in_array(self::ORGANIZATION, $types, true)) {
            $matches = OrganizationDomain::with([self::ORGANIZATION.'.'.self::DOMAINS, self::ORGANIZATION.'.'.OrganizationPresenter::SALES_MANAGER])
                ->where('domain', $domain)->whereHas(self::ORGANIZATION)->get();
            foreach ($matches as $row) {
                if ($row->organization instanceof Organization) {
                    $rows[] = $this->organizationRow($row->organization);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function byName(string $q, array $types, int $limit): array
    {
        $escaped = addcslashes($q, '%_\\');
        $prefix = $escaped.'%';
        $word = '% '.$escaped.'%';
        $rows = [];
        if (in_array('client', $types, true)) {
            foreach ($this->clientsByName($prefix, $word, $limit) as $user) {
                $rows[] = $this->clientRow($user);
            }
        }
        if (in_array(self::ORGANIZATION, $types, true)) {
            foreach ($this->organizationsByName($prefix, $word, $limit) as $org) {
                $rows[] = $this->organizationRow($org);
            }
        }

        return $rows;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    private function clientsByName(string $prefix, string $word, int $limit)
    {
        $fullName = "CONCAT(first_name, ' ', last_name)";

        return User::where('role', '!=', 'admin')
            ->where(fn ($w) => $w->where(DB::raw($fullName), 'like', $prefix)
                ->orWhere(DB::raw($fullName), 'like', $word)
                ->orWhere('last_name', 'like', $prefix)
                ->orWhere('company', 'like', $prefix)
                ->orWhere('company', 'like', $word)
                ->orWhere('email', 'like', $prefix))
            ->orderByRaw("CASE WHEN {$fullName} LIKE ? OR company LIKE ? OR email LIKE ? THEN 0 ELSE 1 END", [$prefix, $prefix, $prefix])
            ->orderBy('first_name')->limit($limit)->get();
    }

    /**
     * "acme" finds Acme Ltd by its name or by a domain such as acme.test.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Organization>
     */
    private function organizationsByName(string $prefix, string $word, int $limit)
    {
        return Organization::with([self::DOMAINS, OrganizationPresenter::SALES_MANAGER])
            ->where(fn ($w) => $w->where('name', 'like', $prefix)
                ->orWhere('name', 'like', $word)
                ->orWhereHas(self::DOMAINS, fn ($d) => $d->where('domain', 'like', strtolower($prefix))))
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', [$prefix])
            ->orderBy('name')->limit($limit)->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceRow(Invoice $invoice): array
    {
        return [
            'type' => 'invoice',
            'id' => $invoice->id,
            // Same words as the invoice page: "₹1,500.00" and "Pending", not "1500.00 INR · pending".
            'label' => '#'.$invoice->number.' · '.$this->displayAmount($invoice->grand_total, (string) $invoice->currency).' · '.Str::ucfirst(Str::lower((string) $invoice->status)),
            'client_id' => $invoice->user_id,
            'client_email' => $invoice->user?->email,
            'links' => ['admin_url' => RecordPresenter::adminUrl('invoices/'.$invoice->id)],
        ];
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
            'sales_manager' => OrganizationPresenter::staff($org->salesManager),
            'links' => ['admin_url' => RecordPresenter::adminUrl('organizations/'.$org->id)],
        ];
    }
}
