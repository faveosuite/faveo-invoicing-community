<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

class OrderExport implements FromCollection, WithHeadings, WithTitle
{
    use Exportable;

    /**
     * @param  Enumerable<covariant int|string, covariant mixed>  $ordersData
     */
    public function __construct(protected mixed $selectedColumns, protected Enumerable $ordersData, protected mixed $sheetIndex)
    {
    }

    /**
     * @return Collection<int|string, mixed>
     */
    public function collection(): Collection
    {
        return collect($this->ordersData);
    }

    /**
     * @return array<mixed>
     */
    public function headings(): array
    {
        $headingsMap = [
            'client' => 'Contact',
            'email' => 'Email',
            'mobile' => 'Mobile',
            'country' => 'Country',
            'number' => 'Order No',
            'product_name' => 'Product',
            'group_name' => 'Group',
            'plan_name' => 'Plan',
            'version' => 'Version',
            'kind' => 'Kind',
            'state' => 'State',
            'renewal' => 'Renewal',
            'installs' => 'Installs',
            'next_charge' => 'Next Charge',
            'gateway' => 'Gateway',
            'license_mode' => 'License Mode',
            'order_date' => 'Ordered',
            'update_ends_at' => 'Ends',
            'features' => 'Features',
        ];

        return array_map(fn ($column) => $headingsMap[$column] ?? $column, $this->selectedColumns);
    }

    public function title(): string
    {
        return 'Orders';
    }
}
