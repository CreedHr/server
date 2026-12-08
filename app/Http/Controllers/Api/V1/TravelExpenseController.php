<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\DocumentCenter;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\SupportAccess;
use App\Api\TravelExpense;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Travel & expense operations:
 *   POST /expenses/{id}/receipt     upload a receipt (PDF / image, 5 MB); the same file on another live claim is refused
 *   GET  /expenses/{id}/receipt     download it (employee, approvers, HR — never in support sessions)
 *   GET  /travel/approvals          trips and claims waiting for the caller's decision
 *   GET  /expenses/export?from=&to= reimbursed claim lines with GL codes + GL summary (accounting)
 */
class TravelExpenseController extends Controller
{
    private const RECEIPT_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    private function ctx(Request $request): ApiContext
    {
        if (! TravelExpense::ready()) {
            throw new HttpException(503, 'Travel & expenses are not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin() || ! $ctx->companyId) {
            throw new HttpException(403, 'Expenses belong to the client. The platform cannot open them.');
        }

        return $ctx;
    }

    private function line(ApiContext $ctx, int $id): object
    {
        $engine = new ModuleEngine($ctx, 'expenses', ModuleRegistry::get('expenses'));
        $engine->authorize('read');
        $engine->find($id);   // tenant + team scope, 404 otherwise

        return DB::table('trip_expenses')->find($id);
    }

    public function upload(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $line = $this->line($ctx, $id);
        $claim = $line->claim_id ? DB::table('expense_claims')->find($line->claim_id) : null;
        if (! $claim) {
            throw ValidationException::withMessages(['file' => 'Receipts are attached to expense claim lines.']);
        }
        $own = (int) $claim->employee_id === (int) $ctx->user->id;
        if (! $own && ($ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can(['manage-trip-expenses', 'approve-trip-expenses'])))) {
            throw new HttpException(403, 'Only the employee or HR can attach receipts.');
        }
        if (! in_array($claim->status, ['draft', 'rejected', 'submitted'], true)) {
            throw ValidationException::withMessages(['file' => 'Receipts can be added until the claim is verified.']);
        }
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'Choose a receipt file.']);
        }
        if (! in_array(strtolower($file->getClientOriginalExtension()), self::RECEIPT_TYPES, true)) {
            throw ValidationException::withMessages(['file' => 'Receipts must be PDF, JPG, PNG or WEBP.']);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $dup = DB::table('trip_expenses as x')->join('expense_claims as ec', 'ec.id', '=', 'x.claim_id')->where('x.company_id', $ctx->companyId)
            ->where('x.receipt_hash', $hash)->where('x.id', '!=', $id)->whereNotIn('ec.status', ['rejected', 'cancelled'])->value('ec.id');
        if ($dup) {
            throw ValidationException::withMessages(['file' => "This receipt is already attached to claim #{$dup}. Each receipt can be claimed once."]);
        }
        $meta = DocumentCenter::storeUpload($file, (int) $ctx->companyId, (int) $claim->employee_id, 5);
        if ($line->receipt && $line->receipt !== $meta['path']) {
            Storage::disk(DocumentCenter::disk())->delete($line->receipt);
        }
        DB::table('trip_expenses')->where('id', $id)->update(['receipt' => $meta['path'], 'receipt_name' => $meta['name'], 'receipt_mime' => $meta['mime'],
            'receipt_hash' => $hash, 'updated_at' => now()]);
        AuditLog::record('upload', 'expenses', $id, "Receipt attached to expense #{$id}", [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => 'Receipt attached', 'receipt' => $meta['name']]);
    }

    public function download(Request $request, int $id)
    {
        $ctx = $this->ctx($request);
        SupportAccess::deny($ctx, 'download receipts');
        $line = $this->line($ctx, $id);
        if (! $line->receipt || ! Storage::disk(DocumentCenter::disk())->exists($line->receipt)) {
            throw new HttpException(404, 'No receipt attached.');
        }

        return Storage::disk(DocumentCenter::disk())->download($line->receipt, $line->receipt_name ?: 'receipt', ['Content-Type' => $line->receipt_mime ?: 'application/octet-stream']);
    }

    public function approvals(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $out = [];
        $trips = new ModuleEngine($ctx, 'travel', ModuleRegistry::get('travel'));
        if ($trips->allows('read')) {
            $q = $trips->baseQuery()->where('t.status', 'pending')->limit(200);
            foreach ($q->get(['t.id', 't.employee_id', 't.destination', 't.estimated_cost', 't.approval_chain', 't.approval_level', 't.start_date']) as $t) {
                $chain = json_decode((string) $t->approval_chain, true) ?: ['manager'];
                $role = $chain[$t->approval_level] ?? 'manager';
                if (TravelExpense::canApprove($role, (int) $t->employee_id, $ctx, ['approve-trips'])) {
                    $out[] = ['type' => 'trip', 'id' => $t->id, 'employee' => DB::table('users')->where('id', $t->employee_id)->value('name'),
                        'title' => "Trip to {$t->destination} from " . date('d M', strtotime($t->start_date)), 'amount' => (float) $t->estimated_cost, 'step' => $role];
                }
            }
        }
        $claims = new ModuleEngine($ctx, 'expenseClaims', ModuleRegistry::get('expenseClaims'));
        if ($claims->allows('read')) {
            $q = $claims->baseQuery()->whereIn('t.status', ['submitted', 'verification'])->limit(200);
            foreach ($q->get(['t.id', 't.employee_id', 't.title', 't.claimed_total', 't.approval_chain', 't.approval_level']) as $c) {
                $chain = json_decode((string) $c->approval_chain, true) ?: ['manager', 'finance'];
                $role = $chain[$c->approval_level] ?? 'finance';
                if (TravelExpense::canApprove($role, (int) $c->employee_id, $ctx, ['approve-trip-expenses'])) {
                    $out[] = ['type' => 'claim', 'id' => $c->id, 'employee' => DB::table('users')->where('id', $c->employee_id)->value('name'),
                        'title' => $c->title, 'amount' => (float) $c->claimed_total, 'step' => $role];
                }
            }
        }

        return response()->json(['items' => $out]);
    }

    public function export(Request $request)
    {
        $ctx = $this->ctx($request);
        SupportAccess::deny($ctx, 'export expenses');
        if ($ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can(['manage-trip-expenses', 'approve-trip-expenses']))) {
            throw new HttpException(403, 'The accounting export is for finance and HR.');
        }
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) {
            throw ValidationException::withMessages(['from' => 'Pick a valid date range.']);
        }
        $rows = DB::table('trip_expenses as x')->join('expense_claims as ec', 'ec.id', '=', 'x.claim_id')->join('users as u', 'u.id', '=', 'ec.employee_id')
            ->leftJoin('expense_categories as c', 'c.id', '=', 'x.category_id')->leftJoin('employees as e', 'e.user_id', '=', 'ec.employee_id')
            ->leftJoin('cost_centers as cc', 'cc.id', '=', 'e.cost_center_id')
            ->where('ec.company_id', $ctx->companyId)->where('ec.status', 'reimbursed')->where('x.approved_amount', '>', 0)
            ->whereBetween(DB::raw('ec.reimbursed_at::date'), [$from, $to])->orderBy('ec.reimbursed_at')->orderBy('ec.id')
            ->get(['ec.reimbursed_at', 'ec.id as claim', 'u.name', 'e.employee_id as code', 'cc.name as cost_center', 'c.name as category', 'c.gl_code',
                'x.expense_date', 'x.merchant', 'x.approved_amount', 'ec.reimbursement_mode']);
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['Reimbursed on', 'Claim', 'Employee ID', 'Employee', 'Cost centre', 'Category', 'GL code', 'Expense date', 'Merchant', 'Amount', 'Paid through']);
        $gl = [];
        foreach ($rows as $r) {
            fputcsv($fh, [substr((string) $r->reimbursed_at, 0, 10), $r->claim, $r->code, $r->name, $r->cost_center, $r->category, $r->gl_code,
                $r->expense_date, preg_match('/^[=+\-@]/', (string) $r->merchant) ? "'" . $r->merchant : $r->merchant, $r->approved_amount, $r->reimbursement_mode]);
            $key = ($r->gl_code ?: '—') . ' ' . $r->category;
            $gl[$key] = ($gl[$key] ?? 0) + (float) $r->approved_amount;
        }
        fputcsv($fh, []);
        fputcsv($fh, ['GL summary', 'Debit']);
        foreach ($gl as $k => $v) {
            fputcsv($fh, [$k, round($v, 2)]);
        }
        fputcsv($fh, ['Employee reimbursements payable (credit)', round(array_sum($gl), 2)]);
        rewind($fh);
        AuditLog::record('export', 'expenseClaims', null, "Expense accounting export {$from} to {$to}", [], $ctx->user, $ctx->companyId);

        return response(stream_get_contents($fh), 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"expenses-{$from}-to-{$to}.csv\""]);
    }
}
