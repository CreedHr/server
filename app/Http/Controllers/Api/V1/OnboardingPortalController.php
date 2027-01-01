<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\AuditLog;
use App\Api\DocumentCenter;
use App\Api\IndiaStates;
use App\Api\ModuleEngine;
use App\Api\ModuleRegistry;
use App\Api\Onboarding;
use App\Api\SupportAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Candidate pre-boarding portal (no account; the personal link is the credential):
 *   GET  /public/onboarding/{token}                          joiner, offer, tasks, form, completion
 *   POST /public/onboarding/{token}/offer                    accept (typed-name e-sign) or decline
 *   POST /public/onboarding/{token}/form                     personal / statutory / bank / emergency / education
 *   POST /public/onboarding/{token}/tasks/{task}/upload      document upload
 *   POST /public/onboarding/{token}/tasks/{task}/acknowledge policy acknowledgement (typed name)
 *   POST /public/onboarding/{token}/submit                   hand over to HR for verification
 * HR side: GET /onboarding-tasks/{id}/download (authenticated, through the module's access rules).
 */
class OnboardingPortalController extends Controller
{
    private const MAX_MB = 10;

    private function caseFor(string $token): object
    {
        if (! Onboarding::ready() || strlen($token) < 20) {
            throw new HttpException(404, 'This link is not valid.');
        }
        $case = DB::table('onboarding_cases')->where('portal_token_hash', hash('sha256', $token))->first();
        if (! $case || in_array($case->status, ['cancelled', 'converted', 'approved'], true)) {
            throw new HttpException(404, 'This link is no longer active. Please contact HR.');
        }
        if ($case->portal_expires_at && now()->greaterThan($case->portal_expires_at)) {
            throw new HttpException(410, 'This link has expired. Ask HR to send a new one.');
        }

        return $case;
    }

    private function editable(object $case): void
    {
        if ($case->status === 'submitted') {
            throw ValidationException::withMessages(['_' => 'Your details are with HR for verification. You can change them if HR sends them back.']);
        }
    }

    private function touch(object $case): void
    {
        if ($case->status === 'invited') {
            DB::table('onboarding_cases')->where('id', $case->id)->update(['status' => 'in_progress', 'updated_at' => now()]);
        }
    }

    public function show(string $token): JsonResponse
    {
        $case = $this->caseFor($token);
        $data = Onboarding::data($case);
        $company = DB::table('users')->where('id', $case->company_id)->first(['name']);
        $offer = $case->offer_id ? DB::table('offers')->find($case->offer_id) : null;
        $tasks = DB::table('onboarding_tasks as k')->leftJoin('document_types as d', 'd.id', '=', 'k.document_type_id')
            ->where('k.case_id', $case->id)->where('k.owner_role', 'candidate')->orderBy('k.sort_order')->orderBy('k.id')
            ->get(['k.id', 'k.title', 'k.description', 'k.task_type', 'k.is_required', 'k.status', 'k.note', 'k.due_date', 'k.file_name', 'd.name as document_type']);
        $sections = [];
        foreach (Onboarding::FORM as $key => [$title, $fields]) {
            $out = [];
            foreach ($fields as $f => [$label, $type, $required, $options]) {
                $out[] = ['key' => $f, 'label' => $label, 'type' => $type, 'required' => $required,
                    'options' => $options === 'states' ? IndiaStates::names() : $options];
            }
            $sections[] = ['key' => $key, 'title' => $title, 'fields' => $out];
        }
        $total = $tasks->where('is_required', true)->count();
        $doneCount = $tasks->where('is_required', true)->whereIn('status', ['submitted', 'verified', 'done', 'waived'])->count();

        return response()->json([
            'company' => $company->name ?? 'Company',
            'candidate' => ['name' => trim($case->first_name . ' ' . ($case->last_name ?? '')), 'email' => $case->email],
            'joining' => [
                'date' => $case->joining_date,
                'designation' => DB::table('designations')->where('id', $case->designation_id)->value('name'),
                'department' => DB::table('departments')->where('id', $case->department_id)->value('name'),
                'location' => DB::table('branches')->where('id', $case->branch_id)->value('name'),
                'manager' => DB::table('users')->where('id', $case->reporting_manager_id)->value('name'),
            ],
            'status' => $case->status,
            'sentBackNote' => $case->status === 'sent_back' ? $case->sent_back_note : null,
            'offer' => $offer ? [
                'designation' => $offer->position, 'annualCtc' => $offer->salary !== null ? (float) $offer->salary : null,
                'joiningDate' => $offer->start_date, 'expires' => $offer->expiration_date, 'benefits' => $offer->benefits,
                'status' => $case->offer_accepted_at ? 'Accepted' : ($case->offer_declined_at ? 'Declined' : 'Awaiting your response'),
                'acceptedAs' => $case->offer_ack_name,
                'letter' => \App\Api\OfferLetter::stored($offer) !== null,
            ] : null,
            'tasks' => $tasks->map(fn ($t) => [
                'id' => (string) $t->id, 'title' => $t->title, 'description' => $t->description, 'type' => $t->task_type, 'required' => (bool) $t->is_required,
                'status' => $t->status, 'note' => in_array($t->status, ['rejected'], true) ? $t->note : null, 'dueDate' => $t->due_date,
                'fileName' => $t->file_name, 'documentType' => $t->document_type,
            ])->values(),
            'form' => ['sections' => $sections, 'values' => $data],
            'completion' => $total ? (int) round(100 * $doneCount / $total) : 100,
            'maxMb' => self::MAX_MB, 'extensions' => DocumentCenter::EXTENSIONS,
        ]);
    }

    public function offer(Request $request, string $token): JsonResponse
    {
        $case = $this->caseFor($token);
        if (! $case->offer_id) {
            throw ValidationException::withMessages(['_' => 'There is no offer to respond to.']);
        }
        if ($case->offer_accepted_at || $case->offer_declined_at) {
            throw ValidationException::withMessages(['_' => 'You have already responded to this offer.']);
        }
        $offer = DB::table('offers')->find($case->offer_id);
        if ($offer->expiration_date && now()->toDateString() > $offer->expiration_date) {
            throw ValidationException::withMessages(['_' => 'This offer has expired. Please contact HR.']);
        }
        $decision = (string) $request->input('decision');
        if ($decision === 'decline') {
            $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 255);
            DB::table('onboarding_cases')->where('id', $case->id)->update(['offer_declined_at' => now(), 'decline_reason' => $reason ?: null,
                'status' => 'cancelled', 'portal_token' => null, 'portal_token_hash' => null, 'updated_at' => now()]);
            DB::table('offers')->where('id', $case->offer_id)->update(['status' => 'Rejected', 'response_date' => now(), 'decline_reason' => $reason ?: null, 'updated_at' => now()]);
            AuditLog::record('offer_declined', 'onboarding', $case->id, "Offer declined by {$case->email}", [], null, (int) $case->company_id);

            return response()->json(['message' => 'Thank you for letting us know.']);
        }
        if ($decision !== 'accept') {
            throw ValidationException::withMessages(['decision' => 'Choose accept or decline.']);
        }
        $typed = preg_replace('/\s+/', ' ', trim((string) $request->input('name', '')));
        $expected = preg_replace('/\s+/', ' ', trim($case->first_name . ' ' . ($case->last_name ?? '')));
        if (strcasecmp($typed, $expected) !== 0) {
            throw ValidationException::withMessages(['name' => "Type your full name exactly as \"{$expected}\" to sign."]);
        }
        DB::table('onboarding_cases')->where('id', $case->id)->update(['offer_accepted_at' => now(), 'offer_ack_name' => $typed,
            'offer_ack_ip' => $request->ip(), 'updated_at' => now()]);
        DB::table('offers')->where('id', $case->offer_id)->update(['status' => 'Accepted', 'response_date' => now(), 'updated_at' => now()]);
        DB::table('onboarding_tasks')->where('case_id', $case->id)->where('task_type', 'offer')
            ->update(['status' => 'done', 'completed_at' => now(), 'note' => "Accepted by {$typed} from {$request->ip()}", 'updated_at' => now()]);
        $this->touch($case);
        AuditLog::record('offer_accepted', 'onboarding', $case->id, "Offer accepted (e-signed by {$typed})", [], null, (int) $case->company_id);

        return response()->json(['message' => 'Offer accepted. Welcome aboard!']);
    }

    public function form(Request $request, string $token): JsonResponse
    {
        $case = $this->caseFor($token);
        $this->editable($case);
        $values = (array) $request->input('values', []);
        $data = Onboarding::data($case);
        $errors = [];
        $companyUsers = DB::table('users')->where('id', $case->company_id)->orWhere('created_by', $case->company_id)->pluck('id');
        foreach (Onboarding::FORM as [, $fields]) {
            foreach ($fields as $key => [$label, $type, $required, $options]) {
                if (! array_key_exists($key, $values)) {
                    continue;
                }
                // the same Aadhaar cannot belong to two people of one company: tell the candidate now,
                // not at HR approval (without saying who has it)
                if ($key === 'aadhaar' && preg_match('/^[0-9 ]{12,14}$/', (string) $values[$key])) {
                    $hash = hash_hmac('sha256', preg_replace('/\s+/', '', (string) $values[$key]), (string) config('app.key'));
                    if (DB::table('employees')->where('aadhaar_hash', $hash)->whereIn('created_by', $companyUsers)->exists()) {
                        $errors[$key] = 'This Aadhaar number is already registered with this company. Please contact HR.';
                        continue;
                    }
                }
                $raw = is_scalar($values[$key]) ? trim((string) $values[$key]) : '';
                if ($raw === '') {
                    unset($data[$key]);
                    continue;
                }
                try {
                    $data[$key] = $this->clean($key, $type, $raw, $options, $label);
                } catch (ValidationException $ex) {
                    $errors[$key] = collect($ex->errors())->flatten()->first();
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        Onboarding::saveData((int) $case->id, $data);
        $missing = [];
        foreach (Onboarding::FORM as [, $fields]) {
            foreach ($fields as $key => [$label, , $required]) {
                if ($required && empty($data[$key])) {
                    $missing[] = $label;
                }
            }
        }
        DB::table('onboarding_tasks')->where('case_id', $case->id)->where('task_type', 'form')->whereNotIn('status', ['verified', 'waived'])
            ->update(['status' => $missing ? 'pending' : 'submitted', 'completed_at' => $missing ? null : now(), 'updated_at' => now()]);
        $this->touch($case);

        return response()->json(['message' => $missing ? 'Saved. Still missing: ' . implode(', ', $missing) : 'Details saved.', 'missing' => $missing]);
    }

    private function clean(string $key, string $type, string $raw, mixed $options, string $label): string
    {
        $fail = fn (string $m) => throw ValidationException::withMessages([$key => $m]);
        if (mb_strlen($raw) > 500) {
            $fail("{$label} is too long.");
        }

        return match (true) {
            $key === 'pan' => IndiaStates::identifier('pan', $raw, $key),
            $key === 'aadhaar' => (function () use ($raw, $key, $fail) {
                $v = IndiaStates::identifier('aadhaar', $raw, $key);
                if (! IndiaStates::verhoeff($v)) {
                    $fail('This Aadhaar number fails the checksum. Check for a typo.');
                }

                return $v;
            })(),
            $key === 'uan' => IndiaStates::identifier('uan', $raw, $key),
            $key === 'ifsc' => IndiaStates::identifier('ifsc', $raw, $key),
            $key === 'passportNumber' => IndiaStates::identifier('passport', $raw, $key),
            $key === 'postalCode' => IndiaStates::identifier('pincode', $raw, $key),
            $key === 'state' => IndiaStates::state($raw, $key),
            $key === 'accountNumber' => preg_match('/^[0-9]{6,18}$/', $raw) ? $raw : $fail('Account number must be 6–18 digits.'),
            $key === 'dateOfBirth' => (function () use ($raw, $fail) {
                $ts = strtotime($raw);
                if ($ts === false || $ts > strtotime('-18 years')) {
                    $fail('Enter a valid date of birth (you must be at least 18).');
                }

                return date('Y-m-d', $ts);
            })(),
            $type === 'date' => strtotime($raw) !== false ? date('Y-m-d', strtotime($raw)) : $fail("{$label} is not a valid date."),
            $type === 'email' => filter_var($raw, FILTER_VALIDATE_EMAIL) ? $raw : $fail('Enter a valid e-mail address.'),
            $type === 'tel' => preg_match('/^\+?[0-9]{8,15}$/', preg_replace('/[\s()-]/', '', $raw)) ? preg_replace('/[\s()-]/', '', $raw) : $fail('Enter a valid phone number.'),
            $type === 'number' => ctype_digit($raw) && (int) $raw >= 1950 && (int) $raw <= (int) date('Y') + 1 ? $raw : $fail("{$label} must be a year."),
            $type === 'select' && is_array($options) => in_array($raw, $options, true) ? $raw : $fail("Choose a valid {$label}."),
            default => strip_tags($raw),
        };
    }

    private function task(object $case, int $taskId, string $type): object
    {
        $task = DB::table('onboarding_tasks')->where('id', $taskId)->where('case_id', $case->id)->where('owner_role', 'candidate')->first();
        if (! $task || $task->task_type !== $type) {
            throw new HttpException(404, 'Task not found.');
        }
        if (in_array($task->status, ['verified', 'waived', 'done'], true)) {
            throw ValidationException::withMessages(['_' => 'This task is already complete.']);
        }

        return $task;
    }

    public function upload(Request $request, string $token, int $task): JsonResponse
    {
        $case = $this->caseFor($token);
        $this->editable($case);
        $t = $this->task($case, $task, 'document');
        if (! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => 'Choose a file to upload.']);
        }
        $file = DocumentCenter::storeUpload($request->file('file'), (int) $case->company_id, 0, self::MAX_MB);
        // keep the candidate's files apart until HR approves the joiner
        $target = "onboarding/{$case->company_id}/{$case->id}/" . basename($file['path']);
        Storage::disk($file['disk'])->move($file['path'], $target);
        if ($t->file_path) {
            Storage::disk($t->disk)->delete($t->file_path);
        }
        DB::table('onboarding_tasks')->where('id', $t->id)->update(['file_path' => $target, 'file_name' => $file['name'], 'mime_type' => $file['mime'],
            'file_size' => $file['size'], 'disk' => $file['disk'], 'checksum' => $file['checksum'], 'status' => 'submitted', 'note' => null,
            'completed_at' => now(), 'updated_at' => now()]);
        $this->touch($case);

        return response()->json(['message' => 'Uploaded. HR will verify it.']);
    }

    public function acknowledge(Request $request, string $token, int $task): JsonResponse
    {
        $case = $this->caseFor($token);
        $this->editable($case);
        $t = $this->task($case, $task, 'acknowledgement');
        $typed = preg_replace('/\s+/', ' ', trim((string) $request->input('name', '')));
        $expected = preg_replace('/\s+/', ' ', trim($case->first_name . ' ' . ($case->last_name ?? '')));
        if (strcasecmp($typed, $expected) !== 0) {
            throw ValidationException::withMessages(['name' => "Type your full name exactly as \"{$expected}\"."]);
        }
        DB::table('onboarding_tasks')->where('id', $t->id)->update(['status' => 'done', 'completed_at' => now(),
            'note' => "Acknowledged by {$typed} on " . now()->format('d M Y H:i') . " from {$request->ip()}", 'updated_at' => now()]);
        $this->touch($case);

        return response()->json(['message' => 'Thank you — acknowledgement recorded.']);
    }

    public function submit(string $token): JsonResponse
    {
        $case = $this->caseFor($token);
        $this->editable($case);
        if ($case->offer_id && ! $case->offer_accepted_at) {
            throw ValidationException::withMessages(['_' => 'Please accept your offer first.']);
        }
        $open = DB::table('onboarding_tasks')->where('case_id', $case->id)->where('owner_role', 'candidate')->where('is_required', true)
            ->whereNotIn('status', ['submitted', 'verified', 'done', 'waived'])->pluck('title')->all();
        if ($open) {
            throw ValidationException::withMessages(['_' => 'Please finish: ' . implode(', ', $open) . '.']);
        }
        DB::table('onboarding_cases')->where('id', $case->id)->update(['status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now()]);
        AuditLog::record('action', 'onboarding', $case->id, "Joining details submitted by {$case->email}", [], null, (int) $case->company_id);
        try {
            app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $case->created_by, 'onboarding.submitted',
                ['candidate' => trim($case->first_name . ' ' . $case->last_name), 'joining_date' => (string) $case->joining_date]);
        } catch (\Throwable $notifyError) {
            report($notifyError);
        }

        return response()->json(['message' => 'Submitted. HR will verify your details and get back to you.']);
    }

    /** HR: download a joiner's uploaded file (authenticated). */
    /**
     * GET /offers/{id}/offer-letter — HR: the letter sent with the offer, or (before release) a preview
     * marked DRAFT with any missing values highlighted. Phase 2 row 143.
     */
    public function offerLetter(Request $request, int $id)
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Offer letters belong to the client.');
        }
        $engine = new ModuleEngine($ctx, 'offers', ModuleRegistry::get('offers'));
        $engine->authorize('read');
        $engine->find($id);
        $offer = DB::table('offers')->find($id);
        $name = \App\Api\OfferLetter::fileName($offer);
        if ($stored = \App\Api\OfferLetter::stored($offer)) {
            return Storage::disk($stored[0])->download($stored[1], $name, ['Content-Type' => 'application/pdf']);
        }
        $pdf = \App\Api\OfferLetter::pdf($offer, (int) $ctx->companyId, [], true);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
    }

    /** GET /public/onboarding/{token}/offer-letter — the candidate's own offer letter. */
    public function portalOfferLetter(string $token)
    {
        $case = $this->caseFor($token);
        $offer = $case->offer_id ? DB::table('offers')->find($case->offer_id) : null;
        $stored = $offer ? \App\Api\OfferLetter::stored($offer) : null;
        if (! $stored) {
            throw new HttpException(404, 'There is no offer letter for this link.');
        }

        return Storage::disk($stored[0])->download($stored[1], \App\Api\OfferLetter::fileName($offer), ['Content-Type' => 'application/pdf']);
    }

    public function download(Request $request, int $id)
    {
        $ctx = new ApiContext($request->user());
        if ($ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Onboarding files belong to the client.');
        }
        SupportAccess::deny($ctx, 'download onboarding files');
        $engine = new ModuleEngine($ctx, 'onboardingTasks', ModuleRegistry::get('onboardingTasks'));
        $engine->authorize('read');
        $engine->find($id);
        $t = DB::table('onboarding_tasks')->find($id);
        if (! $t->file_path || ! Storage::disk($t->disk)->exists($t->file_path)) {
            throw new HttpException(404, 'No file for this task.');
        }
        AuditLog::record('downloaded', 'onboardingTasks', $id, "Downloaded {$t->file_name}");

        return Storage::disk($t->disk)->download($t->file_path, $t->file_name ?: 'document', ['Content-Type' => $t->mime_type ?: 'application/octet-stream']);
    }
}
