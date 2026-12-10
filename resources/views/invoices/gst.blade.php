<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Tax Invoice {{ $invoice->number }}</title>
<style>
    @page { margin: 26px 30px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1d2433; }
    h1 { font-size: 18px; margin: 0; color: #0f1b33; letter-spacing: .5px; }
    .muted { color: #6b7385; }
    table { width: 100%; border-collapse: collapse; }
    .head td { vertical-align: top; }
    .box { border: 1px solid #d5dbe6; border-radius: 6px; padding: 10px 12px; }
    .label { font-size: 9px; text-transform: uppercase; letter-spacing: .6px; color: #6b7385; margin-bottom: 3px; }
    .lines th { background: #16325c; color: #fff; text-align: left; padding: 7px 8px; font-size: 9.5px; }
    .lines td { padding: 7px 8px; border-bottom: 1px solid #e3e8f0; }
    .num { text-align: right; white-space: nowrap; }
    .totals td { padding: 5px 8px; }
    .totals .grand td { border-top: 2px solid #16325c; font-weight: bold; font-size: 12px; }
    .stamp { display: inline-block; padding: 3px 10px; border-radius: 10px; background: #dcfce7; color: #166534; font-weight: bold; font-size: 9.5px; }
</style>
</head>
<body>
<table class="head">
    <tr>
        <td style="width:60%">
            @if($logo)<img src="{{ $logo }}" alt="" style="max-height:44px;max-width:200px;margin-bottom:6px"><br>@endif
            <b style="font-size:13px">{{ $seller['name'] ?? '' }}</b><br>
            @if(!empty($seller['address'])){{ $seller['address'] }}<br>@endif
            @if(!empty($seller['gstin']))GSTIN: <b>{{ $seller['gstin'] }}</b><br>@endif
            @if(!empty($seller['pan']))PAN: {{ $seller['pan'] }}<br>@endif
            State: {{ $stateName($seller['state_code'] ?? null) }}
            @if(!empty($seller['email']))<br>{{ $seller['email'] }}@endif
        </td>
        <td style="width:40%; text-align:right">
            <h1>TAX INVOICE</h1>
            <div class="muted" style="margin:4px 0 8px">Original for recipient</div>
            <table style="width:auto; margin-left:auto">
                <tr><td class="muted" style="padding:1px 8px">Invoice no.</td><td><b>{{ $invoice->number }}</b></td></tr>
                <tr><td class="muted" style="padding:1px 8px">Invoice date</td><td>{{ \Illuminate\Support\Carbon::parse($invoice->invoice_date)->format('d M Y') }}</td></tr>
                <tr><td class="muted" style="padding:1px 8px">Place of supply</td><td>{{ $stateName($invoice->place_of_supply) }}</td></tr>
                <tr><td class="muted" style="padding:1px 8px">Status</td><td><span class="stamp">{{ strtoupper($invoice->status) }}</span></td></tr>
            </table>
        </td>
    </tr>
</table>

<table style="margin:16px 0">
    <tr>
        <td style="width:100%" class="box">
            <div class="label">Bill to</div>
            <b>{{ $buyer['name'] ?? '' }}</b><br>
            @if(!empty($buyer['address'])){{ $buyer['address'] }}<br>@endif
            GSTIN: {{ $buyer['gstin'] ?: 'Unregistered' }} &nbsp;·&nbsp; State: {{ $stateName($buyer['state_code'] ?? null) }}
            @if(!empty($buyer['email']))<br>{{ $buyer['email'] }}@endif
        </td>
    </tr>
</table>

@php
    $gross = (float) $invoice->taxable_value;
    $period = $invoice->period_start ? \Illuminate\Support\Carbon::parse($invoice->period_start)->format('d M Y') . ($invoice->period_end ? ' – ' . \Illuminate\Support\Carbon::parse($invoice->period_end)->format('d M Y') : '') : null;
    $rupee = fn ($v) => 'Rs. ' . number_format((float) $v, 2);
@endphp
<table class="lines">
    <thead>
        <tr><th style="width:5%">#</th><th>Description</th><th style="width:12%">SAC</th><th class="num" style="width:18%">Taxable value</th></tr>
    </thead>
    <tbody>
        <tr>
            <td>1</td>
            <td>
                <b>{{ $invoice->plan_name }}</b> subscription ({{ ucfirst($invoice->billing_cycle) }})
                @if($period)<br><span class="muted">Service period: {{ $period }}</span>@endif
                @if((float) $invoice->discount > 0)<br><span class="muted">Includes a coupon discount</span>@endif
            </td>
            <td>{{ $invoice->sac }}</td>
            <td class="num">{{ $rupee($gross) }}</td>
        </tr>
    </tbody>
</table>

<table class="totals" style="width:46%; margin-left:auto; margin-top:8px">
    <tr><td>Taxable value</td><td class="num">{{ $rupee($invoice->taxable_value) }}</td></tr>
    @if((float) $invoice->igst > 0)
        <tr><td>IGST @ {{ rtrim(rtrim(number_format((float) $invoice->gst_rate, 2), '0'), '.') }}%</td><td class="num">{{ $rupee($invoice->igst) }}</td></tr>
    @else
        <tr><td>CGST @ {{ rtrim(rtrim(number_format((float) $invoice->gst_rate / 2, 2), '0'), '.') }}%</td><td class="num">{{ $rupee($invoice->cgst) }}</td></tr>
        <tr><td>SGST @ {{ rtrim(rtrim(number_format((float) $invoice->gst_rate / 2, 2), '0'), '.') }}%</td><td class="num">{{ $rupee($invoice->sgst) }}</td></tr>
    @endif
    <tr class="grand"><td>Total</td><td class="num">{{ $rupee($invoice->total) }}</td></tr>
</table>

<p style="margin-top:14px"><span class="muted">Amount in words:</span> <b>{{ $words }}</b></p>
<p class="muted" style="margin-top:4px">Paid via {{ ucfirst((string) $invoice->payment_method) }}@if($invoice->payment_reference) · Ref. {{ $invoice->payment_reference }}@endif</p>

<p class="muted" style="margin-top:30px; font-size:9px">This is a computer-generated invoice and does not need a signature. Tax is not payable on reverse charge basis.</p>
</body>
</html>
