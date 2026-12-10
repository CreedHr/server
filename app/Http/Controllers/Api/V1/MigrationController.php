<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\DataMigration;
use App\Api\Tenants;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Implementation & migration (Section J): bulk data migration and the go-live plan.
 */
class MigrationController extends Controller
{
    /** Discovery → … → Optimization; `signOff` marks the three formal sign-offs. */
    public const STAGES = [
        'discovery' => ['Discovery', 'Understand the company: policies, payroll rules, approvals, data sources.', false],
        'configuration' => ['Configuration', 'Company profile, branches, departments, leave / attendance / payroll policies, roles and workflows.', false],
        'mapping' => ['Data mapping', 'Map the old system\'s fields to the templates in Data migration.', false],
        'migration' => ['Data migration', 'Load employees, opening leave balances, salaries and history; reconcile each batch.', true],
        'validation' => ['Validation', 'Check headcount, opening balances, salaries and statutory IDs against the source.', false],
        'uat' => ['User acceptance testing', 'Key users run real scenarios: leave, attendance, a payroll run, approvals.', true],
        'training' => ['Training', 'Admins, managers and employees learn their part (see the training manual).', false],
        'pilot' => ['Pilot', 'One department or branch uses the system before everyone.', false],
        'golive' => ['Go-live', 'Switch over for everyone. Needs data migration and UAT signed off.', true],
        'hypercare' => ['Hypercare', 'Close support in the first weeks: fix issues fast.', false],
        'optimization' => ['Optimization', 'Fine-tune policies, reports and automations.', false],
    ];

    private function ctx(Request $request): ApiContext
    {
        $ctx = new ApiContext($request->user());
        if (! DataMigration::canManage($ctx)) {
            throw new HttpException(403, 'Data migration and the implementation plan are for the company admin and HR.');
        }

        return $ctx;
    }

    private function dm(Request $request): DataMigration
    {
        return new DataMigration($this->ctx($request));
    }

    // ------------------------------------------------------------------ data migration

    /** GET /migration */
    public function index(Request $request): JsonResponse
    {
        $dm = $this->dm($request);

        return response()->json(['datasets' => $dm->datasets(), 'batches' => $dm->batches(), 'maxRows' => DataMigration::MAX_ROWS]);
    }

    /** GET /migration/templates/{dataset} */
    public function template(Request $request, string $dataset): Response
    {
        return response($this->dm($request)->template($dataset), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$dataset}-template.csv\"",
        ]);
    }

    /** POST /migration/{dataset} (multipart: file) */
    public function upload(Request $request, string $dataset): JsonResponse
    {
        $dm = $this->dm($request);
        $file = $request->file('file');
        if (! $file || ! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true) || $file->getSize() > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Upload a CSV file (up to 5 MB). In Excel: File → Save As → CSV UTF-8.']);
        }
        $content = (string) file_get_contents($file->getRealPath());
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $b = $dm->upload($dataset, $file->getClientOriginalName(), $content);

        return response()->json(['message' => $b->invalid ? "{$b->valid} rows are ready, {$b->invalid} have errors." : "All {$b->total} rows are valid and ready to commit.", 'batch' => $b]);
    }

    /** GET /migration/batches/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['batch' => $this->dm($request)->batch($id)]);
    }

    /** GET /migration/batches/{id}/errors.csv */
    public function errors(Request $request, int $id): Response
    {
        return response($this->dm($request)->errorFile($id), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"batch-{$id}-errors.csv\""]);
    }

    /** POST /migration/batches/{id}/commit {validOnly?, sendEmails?} */
    public function commit(Request $request, int $id): JsonResponse
    {
        $b = $this->dm($request)->commit($id, $request->boolean('validOnly'), $request->boolean('sendEmails'));

        return response()->json(['message' => "{$b->created} records created.", 'batch' => $b]);
    }

    /** POST /migration/batches/{id}/rollback */
    public function rollback(Request $request, int $id): JsonResponse
    {
        return response()->json(['message' => 'Batch rolled back: its records were removed.', 'batch' => $this->dm($request)->rollback($id)]);
    }

    /** POST /migration/batches/{id}/reconcile */
    public function reconcile(Request $request, int $id): JsonResponse
    {
        return response()->json(['message' => 'Reconciliation refreshed.', 'batch' => $this->dm($request)->refreshReconciliation($id)]);
    }

    /** POST /migration/batches/{id}/signoff {note?, remove?} */
    public function signOff(Request $request, int $id): JsonResponse
    {
        $remove = $request->boolean('remove');
        $b = $this->dm($request)->signOff($id, $request->input('note'), $remove);

        return response()->json(['message' => $remove ? 'Sign-off removed.' : 'Batch signed off.', 'batch' => $b]);
    }

    // ------------------------------------------------------------------ implementation plan

    private function stages(int $companyId): array
    {
        $saved = DB::table('implementation_stages')->where('company_id', $companyId)->get()->keyBy('stage');
        $out = [];
        foreach (self::STAGES as $key => [$label, $help, $signOff]) {
            $s = $saved[$key] ?? null;
            $out[] = ['key' => $key, 'label' => $label, 'help' => $help, 'needsSignOff' => $signOff,
                'status' => $s->status ?? 'not_started', 'owner' => $s->owner ?? null, 'dueDate' => $s->due_date ?? null, 'note' => $s->note ?? null,
                'signedOffAt' => $s->signed_off_at ?? null, 'signedOffBy' => $s->signed_off_by_name ?? null, 'signOffNote' => $s->sign_off_note ?? null];
        }

        return $out;
    }

    /** GET /implementation */
    public function plan(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $stages = $this->stages($ctx->companyId);
        $setup = Tenants::setupChecklist($ctx->companyId);
        $batches = DB::table('migration_batches')->where('company_id', $ctx->companyId);
        $done = count(array_filter($stages, fn ($s) => $s['status'] === 'done'));

        return response()->json([
            'stages' => $stages,
            'readiness' => [
                'stagesDone' => $done, 'stages' => count($stages),
                'setup' => ['done' => $setup['done'], 'total' => $setup['total']],
                'batches' => ['committed' => (clone $batches)->whereIn('status', ['committed', 'signed_off'])->count(),
                    'signedOff' => (clone $batches)->where('status', 'signed_off')->count(),
                    'awaitingSignOff' => (clone $batches)->where('status', 'committed')->count(),
                    'withErrors' => (clone $batches)->where('status', 'validated')->where('invalid', '>', 0)->count()],
                'employees' => DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->count(),
            ],
        ]);
    }

    /** PUT /implementation/{stage} {status, owner, dueDate, note} */
    public function saveStage(Request $request, string $stage): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! isset(self::STAGES[$stage])) {
            throw new HttpException(404, 'Unknown stage.');
        }
        $data = $request->validate([
            'status' => 'required|in:not_started,in_progress,done', 'owner' => 'nullable|string|max:120',
            'dueDate' => 'nullable|date', 'note' => 'nullable|string|max:1000',
        ]);
        $current = DB::table('implementation_stages')->where('company_id', $ctx->companyId)->where('stage', $stage)->first();
        if ($current && $current->signed_off_at && $data['status'] !== 'done') {
            throw ValidationException::withMessages(['status' => 'This stage is signed off. Remove the sign-off before reopening it.']);
        }
        DB::table('implementation_stages')->updateOrInsert(['company_id' => $ctx->companyId, 'stage' => $stage], [
            'status' => $data['status'], 'owner' => $data['owner'] ?? null, 'due_date' => $data['dueDate'] ?? null, 'note' => $data['note'] ?? null,
            'updated_at' => now(), 'created_at' => $current->created_at ?? now(),
        ]);
        AuditLog::record('implementation_stage', 'implementation', null, self::STAGES[$stage][0] . ': ' . str_replace('_', ' ', $data['status']), [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => 'Stage saved', 'stages' => $this->stages($ctx->companyId)]);
    }

    /** POST /implementation/{stage}/signoff {note?, remove?} */
    public function signOffStage(Request $request, string $stage): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! isset(self::STAGES[$stage]) || ! self::STAGES[$stage][2]) {
            throw new HttpException(404, 'This stage has no sign-off.');
        }
        $s = DB::table('implementation_stages')->where('company_id', $ctx->companyId)->where('stage', $stage)->first();
        if ($request->boolean('remove')) {
            if ($stage !== 'golive' && DB::table('implementation_stages')->where('company_id', $ctx->companyId)->where('stage', 'golive')->whereNotNull('signed_off_at')->exists()) {
                throw ValidationException::withMessages(['_' => 'Go-live is already approved. Remove the go-live approval first.']);
            }
            DB::table('implementation_stages')->where('company_id', $ctx->companyId)->where('stage', $stage)
                ->update(['signed_off_at' => null, 'signed_off_by_name' => null, 'sign_off_note' => null, 'updated_at' => now()]);
            AuditLog::record('implementation_signoff_removed', 'implementation', null, self::STAGES[$stage][0] . ': sign-off removed', [], $ctx->user, $ctx->companyId);

            return response()->json(['message' => 'Sign-off removed', 'stages' => $this->stages($ctx->companyId)]);
        }
        if (! $s || $s->status !== 'done') {
            throw ValidationException::withMessages(['_' => 'Mark the stage as done before signing it off.']);
        }
        if ($stage === 'migration' && DB::table('migration_batches')->where('company_id', $ctx->companyId)->where('status', 'committed')->exists()) {
            throw ValidationException::withMessages(['_' => 'Some committed migration batches are not signed off yet. Reconcile and sign them off first.']);
        }
        if ($stage === 'golive') {
            $need = DB::table('implementation_stages')->where('company_id', $ctx->companyId)->whereIn('stage', ['migration', 'uat'])->whereNotNull('signed_off_at')->count();
            if ($need < 2) {
                throw ValidationException::withMessages(['_' => 'Go-live needs the data migration and UAT sign-offs first.']);
            }
        }
        DB::table('implementation_stages')->where('id', $s->id)->update([
            'signed_off_at' => now(), 'signed_off_by_name' => $ctx->user->name, 'sign_off_note' => $request->filled('note') ? mb_substr((string) $request->input('note'), 0, 1000) : null, 'updated_at' => now(),
        ]);
        AuditLog::record('implementation_signed_off', 'implementation', null, self::STAGES[$stage][0] . ' signed off', [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => self::STAGES[$stage][0] . ' signed off', 'stages' => $this->stages($ctx->companyId)]);
    }
}
