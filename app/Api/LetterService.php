<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Letter life cycle: draft (rendered from a template, editable) → issued (numbered, frozen, PDF saved in
 * the employee file) → sent by e-mail → acknowledged by the employee, or cancelled.
 */
class LetterService
{
    /** Create or re-render a draft letter (ModuleEngine create / update handler). */
    public static function draft(?int $id, array $input, ModuleEngine $e): int
    {
        if ($e->ctx->isEmployee()) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Employees cannot create letters.');
        }
        $letter = $id ? DB::table('letters')->find($id) : null;
        if ($letter && $letter->status !== 'draft') {
            throw ValidationException::withMessages(['_' => 'Only draft letters can be changed. Cancel this letter and generate a new one.']);
        }
        $userId = $letter ? (int) $letter->employee_id : null;
        if (! $e->blank($input['employee'] ?? null)) {
            $userId = $e->resolveUser((string) $input['employee'], 'employee');
        }
        if (! $userId) {
            throw ValidationException::withMessages(['employee' => 'Choose the employee.']);
        }
        if (! AccessScope::covers($e->ctx, $userId)) {
            throw ValidationException::withMessages(['employee' => 'That person is outside your access scope.']);
        }
        if (! DB::table('employees')->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['employee' => 'Letters can only be generated for people with an employee profile.']);
        }
        $templateId = $letter->template_id ?? null;
        if (! $e->blank($input['template'] ?? null)) {
            $templateId = $e->resolveRef(F::ref('letter_templates', 'template_id', 'r.name', false), (string) $input['template'], 'template');
        }
        $template = $templateId ? DB::table('letter_templates')->find($templateId) : null;
        if (! $template) {
            throw ValidationException::withMessages(['template' => 'Choose a letter template.']);
        }
        if ($template->status !== 'active') {
            throw ValidationException::withMessages(['template' => 'This template is inactive.']);
        }
        $old = $letter ? (json_decode((string) $letter->extra, true) ?: []) : [];
        unset($old['__missing']);
        $extra = array_key_exists('extra', $input) ? LetterRenderer::parseExtra((string) $input['extra']) : $old;

        [$subject, $body, $missing] = self::renderFor($e->ctx, $userId, $template, $extra, null);
        $row = [
            'employee_id' => $userId, 'template_id' => $template->id, 'letter_type' => $template->letter_type, 'subject' => $subject,
            'body' => $body, 'extra' => json_encode((object) ($extra + ($missing ? ['__missing' => implode(', ', $missing)] : []))), // always a JSON object
            'requires_acknowledgement' => (bool) $template->requires_acknowledgement, 'updated_at' => now(),
        ];
        if ($letter) {
            DB::table('letters')->where('id', $id)->update($row);

            return $id;
        }

        return (int) DB::table('letters')->insertGetId($row + ['company_id' => $e->ctx->companyId, 'status' => 'draft',
            'created_by' => $e->ctx->user->id, 'created_at' => now()]);
    }

    /** @return array{0: string, 1: string, 2: string[]} subject, body html, missing fields */
    private static function renderFor(ApiContext $ctx, int $userId, object $template, array $extra, ?string $number): array
    {
        $values = LetterRenderer::values($ctx, $userId, [
            'number' => $number, 'subject' => $template->subject, 'signatory_name' => $template->signatory_name,
            'signatory_designation' => $template->signatory_designation,
        ]);
        foreach ($extra as $key => $value) {
            $values["custom.{$key}"] = $value;
        }
        [$subject, $missingSubject] = LetterRenderer::render((string) $template->subject, $values, false);
        [$body, $missingBody] = LetterRenderer::render((string) $template->body, $values);
        // letter.number is only known when the letter is issued
        $missing = array_values(array_diff(array_unique(array_merge($missingSubject, $missingBody)), ['letter.number']));

        return [$subject, $body, $missing];
    }

    public static function actions(): array
    {
        $is = fn (string ...$statuses) => fn (array $row) => in_array($row['status'] ?? '', $statuses, true);

        return [
            'download' => [
                'label' => 'Download PDF', 'icon' => 'download', 'ability' => 'read',
                'handle' => function (int $id) {
                    $l = DB::table('letters')->find($id);

                    return ['message' => 'Preparing letter…', 'data' => ['download' => "/letters/{$id}/pdf", 'fileName' => self::fileName($l)]];
                },
            ],
            'issue' => [
                'label' => 'Issue letter', 'icon' => 'check', 'tone' => 'primary', 'admin' => true, 'permission' => 'edit-employees',
                'confirm' => 'Issue this letter? It gets a number, is frozen and is saved in the employee file.',
                'visible' => $is('Draft'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::issue($id, $e),
            ],
            'send' => [
                'label' => 'E-mail to employee', 'icon' => 'arrow-up-circle', 'admin' => true, 'permission' => 'edit-employees',
                'confirm' => 'E-mail this letter (PDF attached) to the employee?',
                'visible' => $is('Issued', 'Sent', 'Acknowledged'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::send($id, $e),
            ],
            'acknowledge' => [
                'label' => 'Acknowledge', 'icon' => 'check', 'tone' => 'primary', 'ability' => 'read',
                'fields' => [F::field('name', 'Type your full name to sign', 'text', ['required' => true,
                    'help' => 'Your typed name, the time and your IP address are recorded as your electronic acknowledgement.'])],
                'visible' => fn (array $row, ModuleEngine $e) => in_array($row['status'] ?? '', ['Issued', 'Sent'], true)
                    && (int) DB::table('letters')->where('id', $row['id'])->value('employee_id') === (int) $e->ctx->user->id
                    && (bool) DB::table('letters')->where('id', $row['id'])->value('requires_acknowledgement'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::acknowledge($id, $input, $e),
            ],
            'cancel' => [
                'label' => 'Cancel letter', 'icon' => 'x', 'tone' => 'danger', 'admin' => true, 'permission' => 'edit-employees',
                'confirm' => 'Cancel this letter? The employee will no longer see it.',
                'visible' => $is('Draft', 'Issued', 'Sent'),
                'handle' => fn (int $id, array $input, ModuleEngine $e) => self::cancel($id),
            ],
        ];
    }

    private static function nextNumber(object $letter): string
    {
        $prefix = DocumentCenter::LETTER_TYPES[$letter->letter_type][1] ?? 'LTR';
        $year = date('Y');
        $seq = (int) DB::table('letters')->where('company_id', $letter->company_id)->where('letter_type', $letter->letter_type)
            ->whereNotNull('letter_number')->whereYear('issued_at', $year)->count() + 1;
        do {
            $number = sprintf('%s/%s/%04d', $prefix, $year, $seq++);
        } while (DB::table('letters')->where('company_id', $letter->company_id)->where('letter_number', $number)->exists());

        return $number;
    }

    private static function issue(int $id, ModuleEngine $e): string
    {
        return DB::transaction(function () use ($id, $e) {
            $letter = DB::table('letters')->lockForUpdate()->find($id);
            if ($letter->status !== 'draft') {
                throw ValidationException::withMessages(['_' => 'Only draft letters can be issued.']);
            }
            $template = $letter->template_id ? DB::table('letter_templates')->find($letter->template_id) : null;
            $extra = json_decode((string) $letter->extra, true) ?: [];
            unset($extra['__missing']);
            $number = self::nextNumber($letter);
            if ($template) { // re-render with today's data and the letter number
                [$subject, $body, $missing] = self::renderFor($e->ctx, (int) $letter->employee_id, $template, $extra, $number);
            } else {
                [$subject, $body, $missing] = [$letter->subject, $letter->body, []];
            }
            if ($missing) {
                throw ValidationException::withMessages(['_' => 'Fill in these values before issuing: ' . implode(', ', $missing)
                    . '. Edit the draft (Additional values: name = value) or complete the employee record.']);
            }
            DB::table('letters')->where('id', $id)->update(['letter_number' => $number, 'subject' => $subject, 'body' => $body,
                'status' => 'issued', 'issued_at' => now(), 'issued_by' => $e->ctx->user->id, 'updated_at' => now()]);
            $letter = DB::table('letters')->find($id);
            $docId = self::storePdf($letter, $e->ctx, null);
            DB::table('letters')->where('id', $id)->update(['document_id' => $docId]);
            self::notify((int) $letter->employee_id, 'letter.issued', ['letter' => $subject, 'number' => $number]);

            return "Letter {$number} issued and saved in the employee file";
        });
    }

    /** Render the PDF and file it as an employee document (new version when it already exists). */
    private static function storePdf(object $letter, ApiContext $ctx, ?int $previousDocId): int
    {
        $file = DocumentCenter::storeContent(self::pdf($letter), self::fileName($letter), $ctx->companyId, (int) $letter->employee_id);
        $typeName = DocumentCenter::LETTER_TYPES[$letter->letter_type][0] ?? 'Letter';
        $type = DB::table('document_types')->whereIn('created_by', $ctx->companyUserIds)->whereRaw('lower(name) = lower(?)', [$typeName])->first();
        $previous = $previousDocId ? DB::table('employee_documents')->find($previousDocId) : null;
        if ($previous) {
            DB::table('employee_documents')->where('id', $previous->id)->update(['is_current' => false, 'updated_at' => now()]);
        }

        return (int) DB::table('employee_documents')->insertGetId([
            'company_id' => $ctx->companyId, 'employee_id' => $letter->employee_id, 'document_type_id' => $type->id ?? null,
            'category_id' => $type->category_id ?? null, 'title' => $letter->subject . ($letter->letter_number ? " ({$letter->letter_number})" : ''),
            'document_number' => $letter->letter_number, 'issue_date' => substr((string) $letter->issued_at, 0, 10) ?: now()->toDateString(),
            'file_path' => $file['path'], 'file_name' => $file['name'], 'mime_type' => $file['mime'], 'file_size' => $file['size'], 'disk' => $file['disk'],
            'checksum' => $file['checksum'], 'version' => $previous ? $previous->version + 1 : 1, 'previous_id' => $previous->id ?? null,
            'is_current' => true, 'access_level' => 'employee', 'verification_status' => 'verified', 'verified_by' => $ctx->user->id,
            'verified_at' => now(), 'uploaded_by' => $ctx->user->id, 'source' => 'letter', 'created_by' => $ctx->user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function fileName(object $letter): string
    {
        $who = (string) DB::table('users')->where('id', $letter->employee_id)->value('name');

        return preg_replace('/[^A-Za-z0-9 _.-]+/', '-', trim(($letter->letter_number ?: 'DRAFT') . ' ' . $letter->subject . ' - ' . $who)) . '.pdf';
    }

    /** The letter as a PDF (drafts carry a DRAFT mark; acknowledged letters an e-sign block). */
    public static function pdf(object $letter): string
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadHTML(self::html($letter))->setPaper('a4')->output();
    }

    public static function html(object $letter): string
    {
        $companyId = (int) $letter->company_id;
        $company = (string) DB::table('users')->where('id', $companyId)->value('name');
        $entity = SchemaCache::hasTable('legal_entities') ? DB::table('legal_entities')->where('company_id', $companyId)->orderBy('id')->first() : null;
        $template = $letter->template_id ? DB::table('letter_templates')->find($letter->template_id) : null;
        $date = $letter->issued_at ? date('d F Y', strtotime($letter->issued_at)) : date('d F Y');
        $draft = $letter->status === 'draft' ? '<div style="position:fixed;top:40%;left:0;right:0;text-align:center;font-size:90px;color:#eeeeee;transform:rotate(-30deg)">DRAFT</div>' : '';
        $cancelled = $letter->status === 'cancelled' ? '<p style="color:#b91c1c;font-weight:bold">CANCELLED</p>' : '';
        $ack = '';
        if ($letter->acknowledged_at) {
            $ack = '<div style="margin-top:28px;border:1px solid #999;padding:10px;font-size:11px">Acknowledged electronically by <b>' . e($letter->ack_name)
                . '</b> on ' . e(date('d F Y, H:i', strtotime($letter->acknowledged_at))) . ' IST from IP ' . e((string) $letter->ack_ip)
                . '.<br>Verification reference: ' . e(substr((string) $letter->ack_hash, 0, 32)) . '</div>';
        }
        $sign = $template && ($template->signatory_name || $template->signatory_designation)
            ? '<p style="margin-top:40px">For ' . e($entity->legal_name ?? $company) . '<br><br><br><b>' . e((string) $template->signatory_name) . '</b><br>' . e((string) $template->signatory_designation) . '</p>'
            : '<p style="margin-top:40px">For ' . e($entity->legal_name ?? $company) . '<br><br><br>Authorised signatory</p>';
        $address = $entity ? e(trim(implode(', ', array_filter([$entity->address, $entity->city, $entity->state, $entity->pincode])))) : '';
        $ids = $entity ? e(implode(' · ', array_filter([$entity->cin ? "CIN {$entity->cin}" : null, $entity->gstin ? "GSTIN {$entity->gstin}" : null]))) : '';

        return '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:12px;line-height:1.55;color:#111}'
            . 'h1{font-size:18px;margin:0}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:4px}</style></head><body>' . $draft
            . '<div style="border-bottom:2px solid #111;padding-bottom:8px;margin-bottom:18px"><h1>' . e($entity->legal_name ?? $company) . '</h1>'
            . '<div style="font-size:10px;color:#444">' . $address . ($ids ? '<br>' . $ids : '') . '</div></div>'
            . '<table style="width:100%;border:0"><tr><td style="border:0">Ref: ' . e((string) ($letter->letter_number ?: 'Draft')) . '</td>'
            . '<td style="border:0;text-align:right">Date: ' . e($date) . '</td></tr></table>' . $cancelled
            . '<p><b>Subject: ' . e((string) $letter->subject) . '</b></p>' . $letter->body . $sign . $ack . '</body></html>';
    }

    private static function send(int $id, ModuleEngine $e): string
    {
        $letter = DB::table('letters')->find($id);
        $email = (string) DB::table('users')->where('id', $letter->employee_id)->value('email');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['_' => 'The employee has no valid e-mail address.']);
        }
        $pdf = self::pdf($letter);
        $name = self::fileName($letter);
        try {
            Mail::send([], [], function ($message) use ($email, $letter, $pdf, $name) {
                $message->to($email)->subject((string) $letter->subject)
                    ->html('<p>Please find your letter ' . e((string) $letter->letter_number) . ' attached.</p>'
                        . ($letter->requires_acknowledgement ? '<p>Sign in to the HRMS to acknowledge it.</p>' : ''))
                    ->attachData($pdf, $name, ['mime' => 'application/pdf']);
            });
        } catch (\Throwable $mailError) {
            report($mailError);
            throw ValidationException::withMessages(['_' => 'The e-mail could not be sent: ' . $mailError->getMessage()]);
        }
        DB::table('letters')->where('id', $id)->update(['sent_at' => now(), 'sent_to' => $email,
            'status' => $letter->status === 'issued' ? 'sent' : $letter->status, 'updated_at' => now()]);

        return "Letter e-mailed to {$email}";
    }

    private static function acknowledge(int $id, array $input, ModuleEngine $e): string
    {
        $letter = DB::table('letters')->find($id);
        if ((int) $letter->employee_id !== (int) $e->ctx->user->id) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Only the employee can acknowledge their letter.');
        }
        if (! in_array($letter->status, ['issued', 'sent'], true) || ! $letter->requires_acknowledgement) {
            throw ValidationException::withMessages(['_' => 'This letter cannot be acknowledged.']);
        }
        $typed = preg_replace('/\s+/', ' ', trim((string) ($input['name'] ?? '')));
        if (strcasecmp($typed, preg_replace('/\s+/', ' ', trim((string) $e->ctx->user->name))) !== 0) {
            throw ValidationException::withMessages(['name' => 'Type your full name exactly as it appears on your account.']);
        }
        $at = now();
        $hash = hash('sha256', implode('|', [$letter->id, $letter->letter_number, hash('sha256', $letter->body), $typed, $at->toIso8601String(), request()->ip()]));
        DB::table('letters')->where('id', $id)->update(['status' => 'acknowledged', 'acknowledged_at' => $at, 'ack_name' => $typed,
            'ack_ip' => request()->ip(), 'ack_user_agent' => mb_substr((string) request()->userAgent(), 0, 255), 'ack_hash' => $hash, 'updated_at' => $at]);
        // the stored PDF gets the acknowledgement block (new version of the same file)
        $letter = DB::table('letters')->find($id);
        $issuer = $letter->issued_by ? \App\Models\User::find($letter->issued_by) : null;
        $docId = self::storePdf($letter, $issuer ? new ApiContext($issuer) : $e->ctx, $letter->document_id);
        DB::table('letters')->where('id', $id)->update(['document_id' => $docId]);

        return 'Thank you — your acknowledgement is recorded';
    }

    private static function cancel(int $id): string
    {
        $letter = DB::table('letters')->find($id);
        if (! in_array($letter->status, ['draft', 'issued', 'sent'], true)) {
            throw ValidationException::withMessages(['_' => 'Acknowledged letters cannot be cancelled.']);
        }
        DB::table('letters')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        if ($letter->document_id) {
            DB::table('employee_documents')->whereIn('id', DocumentCenter::chainIds((int) $letter->document_id))->update(['deleted_at' => now()]);
        }

        return 'Letter cancelled';
    }

    private static function notify(int $userId, string $event, array $vars): void
    {
        try {
            app(\App\Services\Integrations\NotificationDispatcher::class)->notifyUser($userId, $event, $vars);
        } catch (\Throwable $notifyError) {
            report($notifyError);
        }
    }
}
