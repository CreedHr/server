<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\AccessScope;
use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\DocumentCenter;
use App\Api\LetterRenderer;
use App\Api\LetterService;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Employee documents and letters (files and actions the generic module API cannot carry):
 *   POST /employee-documents                 multipart upload (file + metadata) → employeeDocuments row
 *   POST /employee-documents/bulk            files[] for one employee, or named EMPCODE_Document type.pdf
 *   POST /employee-documents/{id}/versions   upload a new version (the old one stays in the history)
 *   GET  /employee-documents/{id}/versions   version history
 *   GET  /employee-documents/{id}/download   any version the caller may see
 *   GET  /employee-documents/zip?ids=1,2     several files in one ZIP (needs php-zip)
 *   GET  /employee-documents/summary         pending verification, expiring, expired, missing mandatory
 *   GET  /employee-documents/options         document types / categories (defaults are created on demand)
 *   GET  /letters/merge-fields               merge fields for templates
 *   POST /letter-templates/defaults          add the built-in letter templates
 *   GET  /letters/{id}/pdf                   the letter as PDF
 * Authorization always goes through the ModuleEngine (tenant, scope, access level, permissions).
 */
class DocumentController extends Controller
{
    private const MAX_MB = 10;

    private function ctx(Request $request): ApiContext
    {
        if (! DocumentCenter::ready()) {
            throw new HttpException(503, 'Document management is not installed yet. Run the database migrations.');
        }
        $ctx = new ApiContext($request->user());
        if (! $ctx->companyId || $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Employee documents belong to a company account.');
        }
        // support sessions may look at lists, never at the files themselves
        if ($request->isMethod('POST') || preg_match('#/(download|zip|pdf)$#', $request->path())) {
            \App\Api\SupportAccess::deny($ctx, 'upload or download employee files');
        }

        return $ctx;
    }

    private function engine(ApiContext $ctx, string $module = 'employeeDocuments'): ModuleEngine
    {
        return new ModuleEngine($ctx, $module, ModuleRegistry::get($module));
    }

    private function input(Request $request): array
    {
        return collect($request->except(['file', 'files']))->map(fn ($v) => is_string($v) ? $v : (is_scalar($v) ? (string) $v : $v))->all();
    }

    /** Owner of the upload (employees always upload for themselves). */
    private function ownerFor(ModuleEngine $engine, array $input): int
    {
        if ($engine->ctx->isEmployee()) {
            return (int) $engine->ctx->user->id;
        }
        if ($engine->blank($input['employee'] ?? null)) {
            throw ValidationException::withMessages(['employee' => 'Choose the employee.']);
        }
        $userId = $engine->resolveUser((string) $input['employee'], 'employee');
        if (! AccessScope::covers($engine->ctx, $userId)) {
            throw ValidationException::withMessages(['employee' => 'That person is outside your access scope.']);
        }

        return $userId;
    }

    public function upload(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $engine = $this->engine($ctx);
        $engine->authorize('create');
        if (! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => 'Choose a file to upload.']);
        }
        $input = $this->input($request);
        $owner = $this->ownerFor($engine, $input);

        return response()->json($this->createFrom($engine, $request->file('file'), $input + ['employee' => (string) $owner], $owner, 'upload'), 201);
    }

    private function createFrom(ModuleEngine $engine, $file, array $input, int $owner, string $source, array $extra = []): array
    {
        $meta = DocumentCenter::storeUpload($file, $engine->ctx->companyId, $owner, self::MAX_MB) + ['source' => $source] + $extra;
        DocumentCenter::$pendingFile = $meta;
        try {
            return $engine->create($input);
        } catch (\Throwable $error) {
            Storage::disk($meta['disk'])->delete($meta['path']); // nothing orphaned on a rejected upload
            throw $error;
        } finally {
            DocumentCenter::$pendingFile = null;
        }
    }

    public function bulk(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $engine = $this->engine($ctx);
        $engine->authorize('create');
        $files = $request->file('files', []);
        if (! $files || ! is_array($files)) {
            throw ValidationException::withMessages(['files' => 'Choose the files to upload.']);
        }
        if (count($files) > 50) {
            throw ValidationException::withMessages(['files' => 'Upload at most 50 files at a time.']);
        }
        $input = $this->input($request);
        $fixedOwner = ($ctx->isEmployee() || ! $engine->blank($input['employee'] ?? null)) ? $this->ownerFor($engine, $input) : null;
        $types = DB::table('document_types')->whereIn('created_by', $ctx->companyUserIds)->pluck('name');

        $results = [];
        foreach ($files as $file) {
            $name = $file->getClientOriginalName();
            try {
                $row = $input;
                $owner = $fixedOwner;
                $base = pathinfo($name, PATHINFO_FILENAME);
                if ($owner === null) {
                    // "EMP0001_PAN Card.pdf": employee ID before the first underscore
                    [$code, $rest] = array_pad(explode('_', $base, 2), 2, '');
                    $owner = (int) DB::table('employees')->whereIn('created_by', $ctx->companyUserIds)->where('employee_id', $code)->value('user_id');
                    if (! $owner) {
                        throw ValidationException::withMessages(['file' => "No employee with ID \"{$code}\" (name files as EMPLOYEEID_Document type.pdf)."]);
                    }
                    if (! AccessScope::covers($ctx, $owner)) {
                        throw ValidationException::withMessages(['file' => 'That employee is outside your access scope.']);
                    }
                    $base = $rest;
                }
                if ($engine->blank($row['documentType'] ?? null)) {
                    $guess = str_replace(['_', '-'], ' ', $base);
                    $match = $types->first(fn ($t) => strcasecmp(trim($guess), $t) === 0);
                    if ($match) {
                        $row['documentType'] = $match;
                    }
                    $row['title'] = $match ?: ($guess !== '' ? $guess : $name);
                }
                $created = $this->createFrom($engine, $file, $row + ['employee' => (string) $owner], $owner, 'bulk');
                $results[] = ['file' => $name, 'ok' => true, 'id' => $created['id'], 'employee' => $created['employee'], 'documentType' => $created['documentType']];
            } catch (ValidationException $error) {
                $results[] = ['file' => $name, 'ok' => false, 'message' => collect($error->errors())->flatten()->first()];
            }
        }
        $ok = count(array_filter($results, fn ($r) => $r['ok']));

        return response()->json(['uploaded' => $ok, 'failed' => count($results) - $ok, 'results' => $results]);
    }

    /** Current version of the chain, read through the module (404 / 403 outside the caller's reach). */
    private function current(ModuleEngine $engine, int $id): array
    {
        $chain = DocumentCenter::chainIds($id);
        $currentId = (int) DB::table('employee_documents')->whereIn('id', $chain)->where('is_current', true)->whereNull('deleted_at')->value('id');
        if (! $currentId) {
            throw new HttpException(404, 'Document not found.');
        }
        $engine->authorize('read');

        return [$engine->find($currentId), $chain];
    }

    public function addVersion(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $engine = $this->engine($ctx);
        [$row, $chain] = $this->current($engine, $id);
        $engine->authorize('update');
        if (! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => 'Choose the new file.']);
        }
        $doc = DB::table('employee_documents')->find((int) $row['id']);
        if ($doc->source === 'letter') {
            throw ValidationException::withMessages(['file' => 'Letter PDFs are generated by the system and cannot be replaced.']);
        }
        $input = array_filter([
            'title' => $doc->title, 'documentType' => $doc->document_type_id ? (string) $doc->document_type_id : null,
            'category' => $doc->category_id ? (string) $doc->category_id : null, 'documentNumber' => $doc->document_number,
            'issueDate' => $doc->issue_date, 'expiryDate' => $doc->expiry_date, 'notes' => $doc->notes, 'employee' => (string) $doc->employee_id,
            'accessLevel' => $doc->access_level,
        ], fn ($v) => $v !== null) + $this->input($request);

        $created = DB::transaction(function () use ($engine, $request, $input, $doc) {
            DB::table('employee_documents')->where('id', $doc->id)->update(['is_current' => false, 'updated_at' => now()]);

            return $this->createFrom($engine, $request->file('file'), $input, (int) $doc->employee_id, 'upload',
                ['version' => (int) $doc->version + 1, 'previous_id' => $doc->id]);
        });

        return response()->json($created, 201);
    }

    public function versions(Request $request, int $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        [, $chain] = $this->current($this->engine($ctx), $id);
        $rows = DB::table('employee_documents as d')->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')->whereIn('d.id', $chain)
            ->orderByDesc('d.version')->get(['d.id', 'd.version', 'd.file_name', 'd.file_size', 'd.created_at', 'd.is_current', 'd.verification_status', 'u.name as uploaded_by']);

        return response()->json(['items' => $rows->map(fn ($r) => [
            'id' => (string) $r->id, 'version' => (int) $r->version, 'fileName' => $r->file_name, 'size' => (int) $r->file_size,
            'uploadedAt' => substr((string) $r->created_at, 0, 16), 'uploadedBy' => $r->uploaded_by, 'current' => (bool) $r->is_current,
            'status' => ucfirst((string) $r->verification_status),
        ])->values()]);
    }

    public function download(Request $request, int $id)
    {
        $ctx = $this->ctx($request);
        [, $chain] = $this->current($this->engine($ctx), $id);
        $doc = DB::table('employee_documents')->find($id);
        if (! $doc || ! in_array($id, $chain, true) || ! $doc->disk || ! $doc->file_path) {
            throw new HttpException(404, 'This document has no file.');
        }
        if (! Storage::disk($doc->disk)->exists($doc->file_path)) {
            throw new HttpException(404, 'The file is missing from storage.');
        }
        AuditLog::record('downloaded', 'employeeDocuments', $id, 'Downloaded ' . ($doc->title ?? $doc->file_name) . " (v{$doc->version})");

        return Storage::disk($doc->disk)->download($doc->file_path, $doc->file_name ?: 'document', ['Content-Type' => $doc->mime_type ?: 'application/octet-stream']);
    }

    public function zip(Request $request)
    {
        $ctx = $this->ctx($request);
        if (! class_exists(\ZipArchive::class)) {
            throw new HttpException(501, 'Bulk download needs the PHP zip extension on the server. Download the files one by one meanwhile.');
        }
        $engine = $this->engine($ctx);
        $engine->authorize('read');
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))));
        if (! $ids && ctype_digit((string) $request->query('employeeUserId', ''))) {
            $ids = collect($engine->list(['employeeUserId' => $request->query('employeeUserId'), 'pageSize' => 200])['items'])->pluck('id')->map('intval')->all();
        }
        if (! $ids || count($ids) > 200) {
            throw ValidationException::withMessages(['ids' => 'Choose between 1 and 200 documents.']);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'docs');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $used = [];
        foreach ($ids as $id) {
            $row = $engine->find($id); // authorization per file
            $doc = DB::table('employee_documents')->find((int) $row['id']);
            if (! $doc->disk || ! Storage::disk($doc->disk)->exists($doc->file_path)) {
                continue;
            }
            $name = preg_replace('/[^A-Za-z0-9 _.-]+/', '-', ($row['employee'] ?? 'employee') . ' - ' . ($doc->file_name ?: "document-{$id}"));
            $name = isset($used[$name]) ? "{$id}-{$name}" : $name;
            $used[$name] = true;
            $zip->addFromString($name, Storage::disk($doc->disk)->get($doc->file_path));
        }
        $zip->close();
        AuditLog::record('downloaded', 'employeeDocuments', null, 'Downloaded ' . count($used) . ' document(s) as ZIP');

        return response()->download($tmp, 'employee-documents.zip')->deleteFileAfterSend();
    }

    public function summary(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $engine = $this->engine($ctx);
        $engine->authorize('read');
        $q = $engine->baseQuery();
        $out = [
            'total' => (clone $q)->count(),
            'pending' => (clone $q)->where('t.verification_status', 'pending')->count(),
            'expired' => (clone $q)->whereNotNull('t.expiry_date')->where('t.expiry_date', '<', now()->toDateString())->count(),
            'expiringSoon' => (clone $q)->whereBetween('t.expiry_date', [now()->toDateString(), now()->addDays(30)->toDateString()])->count(),
        ];
        // employees missing a mandatory document type
        $required = DB::table('document_types')->whereIn('created_by', $ctx->companyUserIds)->where('is_required', true)->pluck('name', 'id');
        $people = DB::table('employees as e')->join('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.created_by', $ctx->companyUserIds)
            ->where('u.status', 'active');
        if ($ctx->isEmployee()) {
            $people->where('u.id', $ctx->user->id);
        } elseif (($allowed = AccessScope::allowedUserIds($ctx)) !== null) {
            $people->whereIn('u.id', $allowed ?: [0]);
        }
        $have = DB::table('employee_documents')->whereIn('document_type_id', $required->keys()->all() ?: [0])->where('is_current', true)
            ->whereNull('deleted_at')->where('verification_status', '!=', 'rejected')->get(['employee_id', 'document_type_id'])
            ->groupBy('employee_id')->map(fn ($g) => $g->pluck('document_type_id')->all());
        $missing = [];
        foreach ($people->orderBy('u.name')->limit(2000)->get(['u.id', 'u.name', 'e.employee_id']) as $p) {
            $lacks = array_values(array_diff_key($required->all(), array_flip($have[$p->id] ?? [])));
            if ($lacks) {
                $missing[] = ['userId' => (int) $p->id, 'name' => $p->name, 'code' => $p->employee_id, 'missing' => $lacks];
            }
        }
        $out['missingMandatory'] = count($missing);
        $out['missing'] = array_slice($missing, 0, 100);

        return response()->json($out);
    }

    public function options(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        DocumentCenter::ensureDefaults((int) $ctx->companyId);
        $types = DB::table('document_types as t')->leftJoin('document_categories as c', 'c.id', '=', 't.category_id')
            ->whereIn('t.created_by', $ctx->companyUserIds)->orderBy('t.name')
            ->get(['t.name', 'c.name as category', 't.is_required', 't.requires_expiry', 't.default_access']);

        return response()->json([
            'types' => $types->map(fn ($t) => ['name' => $t->name, 'category' => $t->category, 'mandatory' => (bool) $t->is_required,
                'requiresExpiry' => (bool) $t->requires_expiry, 'defaultAccess' => DocumentCenter::ACCESS[$t->default_access] ?? 'Employee & HR'])->values(),
            'categories' => DB::table('document_categories')->whereIn('created_by', $ctx->companyUserIds)->orderBy('name')->pluck('name'),
            'accessLevels' => array_values(DocumentCenter::ACCESS),
            'extensions' => DocumentCenter::EXTENSIONS,
            'maxMb' => self::MAX_MB,
        ]);
    }

    public function mergeFields(Request $request): JsonResponse
    {
        $this->ctx($request);
        $out = [];
        foreach (LetterRenderer::FIELDS as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label];
        }

        return response()->json(['fields' => $out, 'custom' => 'custom.<name> — typed when the letter is generated (e.g. custom.new_ctc)']);
    }

    public function defaultTemplates(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->engine($ctx, 'letterTemplates')->authorize('create');
        $added = DocumentCenter::installDefaultTemplates($ctx);
        if ($added) {
            AuditLog::record('created', 'letterTemplates', null, "Added {$added} default letter template(s)");
        }

        return response()->json(['added' => $added, 'message' => $added ? "{$added} default template(s) added" : 'All default templates are already there']);
    }

    public function letterPdf(Request $request, int $id)
    {
        $ctx = $this->ctx($request);
        $engine = $this->engine($ctx, 'letters');
        $engine->authorize('read');
        $engine->find($id);
        $letter = DB::table('letters')->find($id);
        AuditLog::record('downloaded', 'letters', $id, 'Downloaded letter ' . ($letter->letter_number ?: 'draft'));

        return response(LetterService::pdf($letter), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . LetterService::fileName($letter) . '"',
        ]);
    }
}
