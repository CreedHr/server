<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * HR approval of an onboarding: candidate → employee.
 *
 * Checks that the offer is accepted and every required pre-joining task is verified / done / waived,
 * then — in one transaction — creates the employee through the employee master (same validation,
 * numbering series, probation rules, plan limit), files the uploaded documents in the employee file,
 * fills emergency contact and education, drafts the appointment letter, closes the portal link and
 * welcomes the new employee (password set-up link) and their manager / buddy.
 */
class OnboardingConversion
{
    public static function convert(int $caseId, ModuleEngine $e): string
    {
        $case = DB::table('onboarding_cases')->find($caseId);
        if (! in_array($case->status, ['submitted', 'in_progress', 'invited'], true)) {
            throw ValidationException::withMessages(['_' => 'This onboarding cannot be approved in its current state.']);
        }
        $problems = [];
        if ($case->offer_id && ! $case->offer_accepted_at) {
            $problems[] = 'the candidate has not accepted the offer';
        }
        if (! $case->department_id || ! $case->designation_id) {
            $problems[] = 'set the department and designation';
        }
        $open = DB::table('onboarding_tasks')->where('case_id', $caseId)->where('is_required', true)
            ->whereNotIn('status', ['verified', 'done', 'waived'])
            ->where(fn ($q) => $q->whereNull('due_date')->orWhere('due_date', '<=', $case->joining_date))
            ->orderBy('sort_order')->pluck('title')->all();
        if ($open) {
            $problems[] = 'complete or verify: ' . implode(', ', $open);
        }
        if ($problems) {
            throw ValidationException::withMessages(['_' => 'Not ready yet — ' . implode('; ', $problems) . '.']);
        }
        $data = Onboarding::data($case);
        $name = trim($case->first_name . ' ' . ($case->last_name ?? ''));

        [$message, $userId] = DB::transaction(function () use ($case, $data, $name, $e) {
            $input = array_filter([
                'name' => $name, 'email' => $case->email, 'phone' => $case->phone,
                'department' => DB::table('departments')->where('id', $case->department_id)->value('name'),
                'designation' => DB::table('designations')->where('id', $case->designation_id)->value('name'),
                'location' => $case->branch_id ? DB::table('branches')->where('id', $case->branch_id)->value('name') : null,
                'position' => $case->position_id ? DB::table('positions')->where('id', $case->position_id)->value('name') : null,
                'manager' => $case->reporting_manager_id ? (string) $case->reporting_manager_id : null,
                'joined' => $case->joining_date, 'employmentType' => $case->employment_type,
                'gender' => $data['gender'] ?? null, 'dateOfBirth' => $data['dateOfBirth'] ?? null, 'maritalStatus' => $data['maritalStatus'] ?? null,
                'fatherOrSpouseName' => $data['fatherOrSpouseName'] ?? null, 'personalEmail' => $data['personalEmail'] ?? null,
                'alternatePhone' => $data['alternatePhone'] ?? null, 'bloodGroup' => $data['bloodGroup'] ?? null,
                'address1' => $data['address1'] ?? null, 'city' => $data['city'] ?? null, 'state' => $data['state'] ?? null,
                'postalCode' => $data['postalCode'] ?? null, 'country' => 'India', 'permanentAddress' => $data['permanentAddress'] ?? null,
                'emergencyName' => $data['emergencyName'] ?? null, 'emergencyRelation' => $data['emergencyRelation'] ?? null,
                'emergencyPhone' => $data['emergencyPhone'] ?? null, 'bankName' => $data['bankName'] ?? null,
                'accountHolder' => $data['accountHolder'] ?? null, 'accountNumber' => $data['accountNumber'] ?? null, 'bankCode' => $data['ifsc'] ?? null,
                'taxId' => $data['pan'] ?? null, 'aadhaar' => $data['aadhaar'] ?? null, 'uan' => $data['uan'] ?? null,
                'passportNumber' => $data['passportNumber'] ?? null, 'passportExpiry' => $data['passportExpiry'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
            $employees = new ModuleEngine($e->ctx, 'employees', ModuleRegistry::get('employees'));
            // HR without access to sensitive / medical data would silently drop those fields; they are
            // written right after with the company owner's rights (the values never reach this HR user)
            $restricted = array_intersect_key($input, $employees->sensitiveRestrictions());
            $employee = $employees->create(array_diff_key($input, $restricted));
            $userId = (int) $employee['userId'];
            if ($restricted && ($owner = User::find($e->ctx->companyId))) {
                (new ModuleEngine(new ApiContext($owner), 'employees', ModuleRegistry::get('employees')))->update((int) $employee['id'], $restricted);
            }

            // documents → employee file (same stored file, now owned by the employee)
            foreach (DB::table('onboarding_tasks')->where('case_id', $case->id)->whereNotNull('file_path')->whereIn('status', ['verified', 'submitted'])->get() as $t) {
                $type = $t->document_type_id ? DB::table('document_types')->find($t->document_type_id) : null;
                DB::table('employee_documents')->insert([
                    'company_id' => $e->ctx->companyId, 'employee_id' => $userId, 'document_type_id' => $t->document_type_id,
                    'category_id' => $type->category_id ?? null, 'title' => $type->name ?? $t->title, 'file_path' => $t->file_path,
                    'file_name' => $t->file_name, 'mime_type' => $t->mime_type, 'file_size' => $t->file_size, 'disk' => $t->disk, 'checksum' => $t->checksum,
                    'version' => 1, 'is_current' => true, 'access_level' => $type->default_access ?? 'employee',
                    'verification_status' => $t->status === 'verified' ? 'verified' : 'pending', 'verified_by' => $t->verified_by,
                    'verified_at' => $t->verified_at, 'uploaded_by' => $e->ctx->user->id, 'source' => 'onboarding',
                    'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            // profile sections
            if (! empty($data['emergencyName']) && ! empty($data['emergencyPhone'])) {
                DB::table('employee_emergency_contacts')->insert(['company_id' => $e->ctx->companyId, 'employee_id' => $userId, 'name' => $data['emergencyName'],
                    'relationship' => $data['emergencyRelation'] ?? null, 'phone' => $data['emergencyPhone'], 'is_primary' => true,
                    'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            if (! empty($data['qualification'])) {
                DB::table('employee_education')->insert(['company_id' => $e->ctx->companyId, 'employee_id' => $userId, 'qualification' => $data['qualification'],
                    'institution' => $data['institution'] ?? null, 'end_year' => is_numeric($data['passingYear'] ?? null) ? (int) $data['passingYear'] : null,
                    'created_by' => $e->ctx->user->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            // appointment letter draft for HR to review and issue
            $letterNote = '';
            $template = DB::table('letter_templates')->where('company_id', $e->ctx->companyId)->where('letter_type', 'appointment')->where('status', 'active')->orderBy('id')->first();
            if ($template) {
                // fresh context: the new employee is not in the company user list read at the start of the request
                $letters = new ModuleEngine(new ApiContext($e->ctx->user), 'letters', ModuleRegistry::get('letters'));
                LetterService::draft(null, ['employee' => (string) $userId, 'template' => (string) $template->id], $letters);
                $letterNote = ' An appointment letter draft is ready on Letters.';
            }
            DB::table('onboarding_tasks')->where('case_id', $case->id)->where('owner_role', 'buddy')->whereNull('assignee_id')->update(['assignee_id' => $case->buddy_id]);
            DB::table('onboarding_cases')->where('id', $case->id)->update([
                'status' => 'converted', 'employee_user_id' => $userId, 'approved_at' => now(), 'approved_by' => $e->ctx->user->id,
                'converted_at' => now(), 'portal_token' => null, 'portal_token_hash' => null, 'updated_at' => now(),
            ]);
            if ($case->candidate_id) {
                DB::table('candidates')->where('id', $case->candidate_id)->update(['status' => 'Hired', 'updated_at' => now()]);
            }

            return ["Employee {$employee['employeeCode']} created for {$name}." . $letterNote, $userId];
        });

        self::welcome($userId, $case, $e->ctx);

        return $message;
    }

    private static function welcome(int $userId, object $case, ApiContext $ctx): void
    {
        $user = User::find($userId);
        $company = (string) DB::table('users')->where('id', $ctx->companyId)->value('name');
        // Phase 2 row 143: tell the joiner the employee ID the numbering series gave them
        $code = (string) DB::table('employees')->where('user_id', $userId)->value('employee_id');
        try {
            $token = Password::broker()->createToken($user);
            $url = rtrim((string) (env('FRONTEND_URL') ?: config('app.url')), '/') . '/reset-password?token=' . $token . '&email=' . urlencode($user->email);
            Mail::raw("Dear {$case->first_name},\n\nWelcome to {$company}! HR has verified your details and your employee account is ready."
                . ($code !== '' ? "\n\nYour employee ID: {$code}" : '') . "\n\nSet your password here (the link expires in 60 minutes; "
                . "afterwards use \"Forgot password\" on the sign-in page):\n\n{$url}\n\nYour joining date is {$case->joining_date}.",
                fn ($m) => $m->to($user->email)->subject("Welcome to {$company}"));
        } catch (\Throwable $mailError) {
            report($mailError);
        }
        foreach (array_filter([$case->reporting_manager_id, $case->buddy_id]) as $notify) {
            try {
                app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser((int) $notify, 'employee.joining',
                    ['employee' => $user->name, 'joining_date' => (string) $case->joining_date]);
            } catch (\Throwable $notifyError) {
                report($notifyError);
            }
        }
    }
}
