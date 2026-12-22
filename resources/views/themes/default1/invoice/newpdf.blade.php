<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ __('message.pdf_invoice') }}</title>
    {{-- Same layout as the client invoice page: header, parties, lines, totals, payments, footer. --}}
    <style>
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 13px; color: #475867; background: #fff; font-variant-numeric: tabular-nums; }
        .page { padding: 0; } /* the PDF builder already adds a 10mm page margin */
        strong, .ink { color: #12344d; }
        .muted { color: #485a68; }
        .label { font-size: 10px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: #485a68; margin-bottom: 8px; }

        /* header */
        .header { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; padding-bottom: 26px; border-bottom: 1px solid #ebeff3; }
        .header img { max-height: 52px; max-width: 160px; width: auto; height: auto; display: block; }
        .company { font-size: 20px; font-weight: 700; color: #12344d; }
        .title { text-align: right; }
        .title h1 { font-size: 28px; font-weight: 600; letter-spacing: -.02em; color: #12344d; }
        .title .number { margin-top: 2px; font-weight: 600; color: #12344d; }
        .title .meta { margin-top: 8px; font-size: 11px; display: flex; justify-content: flex-end; align-items: center; gap: 10px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; }
        .badge-paid { background: #f0fdf4; color: #15803d; }
        .badge-pending, .badge-cancelled { background: #fef2f2; color: #b91c1c; }
        .badge-partly { background: #fffbeb; color: #b45309; }
        .badge-other { background: #F3F5F6; color: #485a68; }

        /* parties */
        .parties { display: flex; gap: 32px; margin: 26px 0 34px; font-size: 12px; }
        .parties > div { width: 50%; }
        address { font-style: normal; line-height: 1.7; overflow-wrap: anywhere; }
        address strong { font-size: 13px; }

        /* tables */
        table { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 0; font-size: 12px; }
        th { background: #F3F5F6; color: #485a68; font-size: 11px; font-weight: 600; padding: 9px 12px; text-align: left; }
        th:first-child { border-radius: 6px 0 0 6px; }
        th:last-child { border-radius: 0 6px 6px 0; }
        td { padding: 16px 12px; border-bottom: 1px solid #ebeff3; vertical-align: top; }
        .center { text-align: center; }
        .end { text-align: right; white-space: nowrap; }
        .sub { display: block; margin-top: 2px; font-size: 11px; color: #485a68; }
        .order { display: block; margin-top: 3px; font-size: 11px; color: #3da6d7; }
        tr { break-inside: avoid; }

        /* totals: right half */
        .totals { display: flex; justify-content: flex-end; margin-top: 20px; }
        .totals dl { width: 50%; }
        .totals dl > div { display: flex; justify-content: space-between; gap: 16px; padding: 5px 12px; }
        .totals .total { border-top: 1px solid #ebeff3; margin-top: 4px; padding-top: 10px; font-weight: 700; color: #12344d; }
        .totals .due { margin-top: 6px; padding: 10px 12px; border-radius: 8px; background: #F3F5F6; font-size: 14px; font-weight: 700; color: #12344d; }

        .payments { margin-top: 34px; break-inside: avoid; }
        .payments td { padding: 10px 12px; }

        .footer { margin-top: 36px; padding-top: 16px; border-top: 1px solid #ebeff3; display: flex; justify-content: space-between; gap: 8px; font-size: 11px; color: #485a68; }
    </style>
</head>
<body>
@php
    $status = strtolower($invoice->status ?? '');
    $badge = match ($status) {
        'paid', 'success' => 'badge-paid',
        'pending' => 'badge-pending',
        'cancelled', 'overdue' => 'badge-cancelled',
        'partially paid' => 'badge-partly',
        default => 'badge-other',
    };
    $hasBalance = $invoice->outstanding() > 0;
    $place = fn ($city, $country, $state, $zip) => collect([$city, trim((getStateByCode($country, $state)['name'] ?? $state).' '.$zip)])->filter()->implode(', ');
@endphp
<div class="page">

    {{-- Logo | Invoice, number, issued, state --}}
    <div class="header">
        <div>
            @if(!empty($logo))
                <img src="{{ $logo }}" alt="{{ $set->company }}">
            @else
                <div class="company">{{ $set->company }}</div>
            @endif
        </div>
        <div class="title">
            <h1>{{ __('message.invoice') }}</h1>
            <div class="number">#{{ $invoice->number }}</div>
            <div class="meta">
                <span class="muted">{{ __('message.invoice_issued_on', ['date' => strip_tags($date)]) }}</span>
                @if(! $hasBalance)
                    <span class="badge badge-paid">&#10003; {{ __('message.invoice_paid_in_full') }}</span>
                @else
                    <span class="badge {{ $badge }}">{{ ucfirst($invoice->status ?? '') }}</span>
                @endif
            </div>
        </div>
    </div>

    {{-- From | Billed to --}}
    <div class="parties">
        <div>
            <div class="label">{{ __('message.from') }}</div>
            <address>
                <strong>{{ $set->company }}</strong><br>
                @if($set->address){{ $set->address }}<br>@endif
                @if($line = $place($set->city, $set->country, $set->state, $set->zip)){{ $line }}<br>@endif
                @if($set->country){{ getCountryByCode($set->country) ?? $set->country }}<br>@endif
                @if($set->company_email){{ $set->company_email }}<br>@endif
                @if($set->phone)+{{ $set->phone_code }} {{ $set->phone }}<br>@endif
                @if($set->gstin){{ __('message.gstin') }}: {{ $set->gstin }}<br>@endif
                @if($set->cin_no){{ __('message.cin') }}: {{ $set->cin_no }}<br>@endif
            </address>
        </div>
        <div>
            <div class="label">{{ __('message.billed_to') }}</div>
            <address>
                <strong>{{ $user->first_name }} {{ $user->last_name }}</strong><br>
                @if($user->address){{ $user->address }}<br>@endif
                @if($line = $place($user->town, $user->country, $user->state, $user->zip)){{ $line }}<br>@endif
                @if($user->country){{ getCountryByCode($user->country) ?? $user->country }}<br>@endif
                @if($user->email){{ $user->email }}<br>@endif
                @if($user->mobile)@if($user->mobile_code)+{{ $user->mobile_code }} @endif{{ $user->mobile }}<br>@endif
                @if($user->gstin){{ __('message.gstin') }}: {{ $user->gstin }}<br>@endif
            </address>
        </div>
    </div>

    {{-- Lines --}}
    <table>
        <colgroup><col style="width:6%"><col style="width:29%"><col style="width:23%"><col style="width:8%"><col style="width:17%"><col style="width:17%"></colgroup>
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('message.item') }}</th>
                <th>{{ __('message.plan') }}</th>
                <th class="center">{{ __('message.qty') }}</th>
                <th class="end">{{ __('message.unit_price') }}</th>
                <th class="end">{{ __('message.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoiceItems as $item)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        <strong>{{ $item->product_name }}</strong>
                        @foreach($item->extras ?? [] as $extra)
                            <span class="sub">+ {{ $extra['label'] }}@if($extra['quantity'] > 1) × {{ $extra['quantity'] }}@endif</span>
                        @endforeach
                        @if($item->order?->number)
                            <span class="order">{{ __('message.order_no') }} #{{ $item->order->number }}</span>
                        @endif
                    </td>
                    <td>{{ $item->plan->name ?? '—' }}</td>
                    <td class="center">{{ $item->quantity }}</td>
                    <td class="end">{{ currencyFormat($item->regular_price, $symbol) }}</td>
                    <td class="end"><strong>{{ currencyFormat($item->subtotal, $symbol) }}</strong></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- Totals, right half --}}
    <div class="totals">
        <dl>
            <div><dt>{{ $totals['subtotal_label'] }}</dt><dd>{{ $totals['subtotal'] }}</dd></div>
            @if($invoice->credits)
                <div><dt>{{ __('message.discount') }} ({{ __('message.credits') }})</dt><dd>{{ $totals['credits'] }}</dd></div>
            @endif
            @if($invoice->discount)
                <div><dt>{{ __('message.discount') }} ({{ $invoice->coupon_code }})</dt><dd>{{ $totals['discount'] }}</dd></div>
            @endif
            @foreach($totals['tax'] as $taxLabel => $taxValue)
                <div><dt>{{ $taxLabel }}</dt><dd>{{ $taxValue }}</dd></div>
            @endforeach
            @if($invoice->processing_fee)
                <div><dt>{{ __('message.processing_fee') }} ({{ $invoice->processing_fee }})</dt><dd>{{ $totals['processing_fee'] }}</dd></div>
            @endif
            <div class="total"><dt>{{ __('message.total') }}</dt><dd>{{ $totals['total'] }}</dd></div>
            @if($allocations->isNotEmpty())
                <div><dt>{{ __('message.invoice_payment_received') }}</dt><dd>− {{ currencyFormat($invoice->paidTotal(), $symbol) }}</dd></div>
            @endif
            <div class="due"><dt>{{ __('message.account_amount_due') }}</dt><dd>{{ currencyFormat($invoice->outstanding(), $symbol) }}</dd></div>
        </dl>
    </div>

    {{-- Payments made against this invoice --}}
    @if($allocations->isNotEmpty())
        <div class="payments">
            <div class="label">{{ __('message.invoice_payment_details') }}</div>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('message.transaction_date') }}</th>
                        <th>{{ __('message.method') }}</th>
                        <th>{{ __('message.status') }}</th>
                        <th class="end" style="width:19%">{{ __('message.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($allocations as $allocation)
                        <tr>
                            <td>{!! getDateHtml($allocation->payment?->created_at) !!}</td>
                            <td>{{ ucfirst($allocation->payment?->payment_method ?? '') }}</td>
                            <td>{{ ucfirst($allocation->payment?->payment_status ?? '') }}</td>
                            <td class="end"><strong>{{ currencyFormat($allocation->amount, $symbol) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="footer">
        <span>{{ __('message.invoice_questions') }}@if($set->company_email) {{ __('message.invoice_contact_at', ['email' => $set->company_email]) }}@endif</span>
        <span>{{ __('message.invoice_amounts_in', ['currency' => $symbol]) }}</span>
    </div>
</div>
</body>
</html>
