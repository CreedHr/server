<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Exports that used to be web routes: holiday iCal and the asset depreciation CSV.
 * Tenant scope is applied by hand here because these are streamed downloads, not module lists.
 */
class ExportController extends Controller
{
    /** GET /exports/holidays.ics?year=2026&branch_id=&category= */
    public function holidaysIcal(Request $request)
    {
        $ctx = new ApiContext($request->user());
        $year = (int) ($request->query('year') ?: date('Y'));

        $q = DB::table('holidays as h')
            ->where(fn ($w) => $w->whereYear('h.start_date', $year)->orWhereYear('h.end_date', $year))
            ->orderBy('h.start_date');
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Exports contain client data. The platform cannot run them.');
        }
        \App\Api\SupportAccess::deny($ctx, 'export data');
        $q->whereIn('h.created_by', $ctx->companyUserIds);
        if ($category = $request->query('category')) {
            $q->where('h.category', $category);
        }
        if ($branchId = $request->query('branch_id')) {
            $q->whereExists(fn ($x) => $x->from('holiday_branch as hb')
                ->whereColumn('hb.holiday_id', 'h.id')->where('hb.branch_id', (int) $branchId));
        }

        $holidays = $q->get(['h.id', 'h.name', 'h.start_date', 'h.end_date', 'h.description']);

        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//" . config('app.name') . "//Holidays//EN\r\nCALSCALE:GREGORIAN\r\n";
        foreach ($holidays as $holiday) {
            $start = Carbon::parse($holiday->start_date)->format('Ymd');
            $end = $holiday->end_date
                ? Carbon::parse($holiday->end_date)->addDay()->format('Ymd')
                : Carbon::parse($holiday->start_date)->addDay()->format('Ymd');
            $ics .= "BEGIN:VEVENT\r\n";
            $ics .= 'UID:' . md5($holiday->id . $holiday->name) . "@" . parse_url(config('app.url'), PHP_URL_HOST) . "\r\n";
            $ics .= "DTSTART;VALUE=DATE:{$start}\r\nDTEND;VALUE=DATE:{$end}\r\n";
            $ics .= 'SUMMARY:' . $this->escape((string) $holiday->name) . "\r\n";
            if ($holiday->description) {
                $ics .= 'DESCRIPTION:' . $this->escape((string) $holiday->description) . "\r\n";
            }
            $ics .= "END:VEVENT\r\n";
        }
        $ics .= "END:VCALENDAR\r\n";

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="holidays-' . $year . '.ics"',
        ]);
    }

    /** GET /exports/assets-depreciation.csv */
    public function depreciationCsv(Request $request): StreamedResponse
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isEmployee()) {
            abort(403, 'Only HR or administrators can export depreciation.');
        }

        $q = DB::table('assets as a')
            ->join('asset_depreciations as d', 'd.asset_id', '=', 'a.id')
            ->leftJoin('asset_types as t', 't.id', '=', 'a.asset_type_id')
            ->orderByDesc('a.purchase_date');
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Exports contain client data. The platform cannot run them.');
        }
        \App\Api\SupportAccess::deny($ctx, 'export data');
        $q->whereIn('a.created_by', $ctx->companyUserIds);
        if ($request->query('asset_type_id')) {
            $q->where('a.asset_type_id', (int) $request->query('asset_type_id'));
        }
        if ($from = $request->query('purchase_date_from')) {
            $q->whereDate('a.purchase_date', '>=', $from);
        }
        if ($to = $request->query('purchase_date_to')) {
            $q->whereDate('a.purchase_date', '<=', $to);
        }

        $rows = $q->get([
            'a.name', 't.name as asset_type', 'a.purchase_date', 'a.purchase_cost',
            'd.current_value', 'd.method', 'd.useful_life_years',
        ]);

        return response()->stream(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Asset Name', 'Asset Type', 'Purchase Date', 'Purchase Cost', 'Current Value', 'Depreciation', 'Depreciation Method', 'Useful Life (Years)']);
            foreach ($rows as $row) {
                $current = (float) ($row->current_value ?? 0);
                fputcsv($out, [
                    $row->name,
                    $row->asset_type ?? '',
                    $row->purchase_date ? date('Y-m-d', strtotime($row->purchase_date)) : '',
                    number_format((float) $row->purchase_cost, 2, '.', ''),
                    number_format($current, 2, '.', ''),
                    number_format((float) $row->purchase_cost - $current, 2, '.', ''),
                    ucfirst(str_replace('_', ' ', (string) ($row->method ?? ''))),
                    $row->useful_life_years ?? '',
                ]);
            }
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="depreciation-report-' . date('Y-m-d') . '.csv"',
        ]);
    }

    private function escape(string $text): string
    {
        return str_replace(["\\", ";", ",", "\n", "\r"], ["\\\\", '\\;', '\\,', '\\n', ''], $text);
    }
}
