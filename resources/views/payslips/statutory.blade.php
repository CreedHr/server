<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Payslip - {{ $employee->name }}</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11px; color: #222; margin: 0; padding: 18px; }
        h1 { font-size: 18px; margin: 0; }
        .muted { color: #666; }
        .head { border-bottom: 2px solid #333; padding-bottom: 8px; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th, td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
        th { background: #f1f1f1; }
        .r { text-align: right; }
        .total td { font-weight: bold; background: #fafafa; }
        .net { font-size: 14px; font-weight: bold; }
        .grid td { border: none; padding: 2px 6px 2px 0; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $earnings = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'earning' && (float) $l['amount'] != 0));
    $deductions = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'deduction' && (float) $l['amount'] != 0));
    foreach (['Provident Fund' => $payrollEntry->pf_employee, 'ESIC' => $payrollEntry->esic_employee, 'Professional Tax' => $payrollEntry->pt,
        'Labour Welfare Fund' => $payrollEntry->lwf_employee, 'Income Tax (TDS)' => $payrollEntry->tds] as $label => $value) {
        if ((float) $value > 0) {
            $deductions[] = ['name' => $label, 'amount' => $value];
        }
    }
    $rows = max(count($earnings), count($deductions), 1);
    $tax = json_decode((string) $payrollEntry->getRawOriginal('tax'), true) ?: null;
    $rec = $employeeRecord;
    $mask = fn ($v) => $v ? str_repeat('•', max(0, strlen((string) $v) - 4)) . substr((string) $v, -4) : '—';
@endphp
<div class="head">
    @if(!empty($companyLogo))<img src="{{ $companyLogo }}" alt="" style="max-height:48px;max-width:200px;margin-bottom:6px;display:block">@endif
    <h1>{{ $companyName ?: config('app.name') }}</h1>
    <div class="muted">Payslip for {{ $payrollRun->pay_period_start->format('F Y') }}@if(($payrollRun->run_type ?? 'regular') !== 'regular') ({{ $payrollRun->run_type === 'fnf' ? 'Full & final settlement' : 'Off-cycle payment' }})@endif · {{ $payslip->payslip_number }}</div>
</div>

<table class="grid">
    <tr>
        <td><b>Employee</b> {{ $employee->name }}</td>
        <td><b>Employee ID</b> {{ $rec->employee_id ?? '—' }}</td>
        <td><b>Pay date</b> {{ $payrollRun->pay_date->format('d M Y') }}</td>
    </tr>
    <tr>
        <td><b>PAN</b> {{ $rec->tax_payer_id ?? '—' }}</td>
        <td><b>UAN</b> {{ $rec->uan ?? '—' }}</td>
        <td><b>ESIC IP</b> {{ $rec->esic_ip_number ?? '—' }}</td>
    </tr>
    <tr>
        <td><b>Bank account</b> {{ $mask($rec->account_number ?? null) }}</td>
        <td><b>Days in period</b> {{ (float) $payrollEntry->period_days }}</td>
        <td><b>Paid days</b> {{ (float) $payrollEntry->paid_days }} · <b>LOP</b> {{ (float) $payrollEntry->lop_days }}</td>
    </tr>
</table>

<table>
    <thead>
        <tr><th>Earnings</th><th class="r">Amount (₹)</th><th>Deductions</th><th class="r">Amount (₹)</th></tr>
    </thead>
    <tbody>
        @for ($i = 0; $i < $rows; $i++)
            <tr>
                <td>{{ $earnings[$i]['name'] ?? '' }}</td>
                <td class="r">{{ isset($earnings[$i]) ? $money($earnings[$i]['amount']) : '' }}</td>
                <td>{{ $deductions[$i]['name'] ?? '' }}</td>
                <td class="r">{{ isset($deductions[$i]) ? $money($deductions[$i]['amount']) : '' }}</td>
            </tr>
        @endfor
        <tr class="total">
            <td>Gross earnings</td><td class="r">{{ $money($payrollEntry->gross_pay) }}</td>
            <td>Total deductions</td><td class="r">{{ $money($payrollEntry->total_deductions) }}</td>
        </tr>
    </tbody>
</table>

<p class="net">Net pay: ₹{{ $money($payrollEntry->net_pay) }}</p>

<table>
    <thead><tr><th colspan="4">Employer contributions (not deducted from your pay)</th></tr></thead>
    <tr>
        <td>PF (EPF + EPS)</td><td class="r">{{ $money((float) $payrollEntry->pf_employer_epf + (float) $payrollEntry->pf_employer_eps) }}</td>
        <td>ESIC</td><td class="r">{{ $money($payrollEntry->esic_employer) }}</td>
    </tr>
</table>

@if ($tax)
    <table>
        <thead><tr><th colspan="4">Income tax — FY {{ $tax['fy'] }} ({{ strtoupper($tax['regime']) }} regime)</th></tr></thead>
        <tr>
            <td>Projected taxable income</td><td class="r">{{ $money($tax['income']['taxable'] ?? 0) }}</td>
            <td>Projected annual tax</td><td class="r">{{ $money($tax['tax']['total'] ?? 0) }}</td>
        </tr>
        <tr>
            <td>TDS deducted so far (incl. previous employer)</td><td class="r">{{ $money($tax['alreadyDeducted'] ?? 0) }}</td>
            <td>Remaining months</td><td class="r">{{ $tax['remainingMonths'] ?? '' }}</td>
        </tr>
    </table>
@endif

<p class="muted">This is a computer-generated payslip and does not need a signature.</p>
</body>
</html>
