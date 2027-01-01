<?php

namespace App\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 2 row 143: the offer letter a selected candidate receives with the pre-boarding link.
 *
 * Rendered from the company's active "offer" letter template (Letter Templates), or a built-in
 * default, with the candidate's offer: {{employee.name}}, {{employee.designation}},
 * {{employee.department}}, {{employee.joining_date}}, {{custom.annual_ctc}}, {{custom.offer_expiry}},
 * {{company.name}} … The PDF uses the same letterhead as issued letters (LetterService::html) and is
 * stored on the offer (offers.offer_letter_path) when the offer is released.
 */
class OfferLetter
{
    /** Built-in letter, used when the company has no active offer template. Only offer fields. */
    public const DEFAULT_SUBJECT = 'Offer of employment';

    public const DEFAULT_BODY = '<p>Dear {{employee.name}},</p>'
        . '<p>We are pleased to offer you the position of <b>{{employee.designation}}</b> at {{company.name}}.</p>'
        . '<p>Your annual compensation (CTC) will be {{custom.annual_ctc}}, and your expected date of joining is {{employee.joining_date}}.</p>'
        . '<p>Please review the offer, accept it and complete your joining formalities through the personal link sent with this letter. '
        . 'This offer is valid until {{custom.offer_expiry}}.</p>'
        . '<p>We look forward to welcoming you.</p>';

    /** The company's offer template (default first), or null for the built-in letter. */
    public static function template(int $companyId): ?object
    {
        if (! SchemaCache::hasTable('letter_templates')) {
            return null;
        }

        return DB::table('letter_templates')->where('company_id', $companyId)->where('letter_type', 'offer')
            ->where('status', 'active')->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** Reference printed on the letter. */
    public static function number(object $offer): string
    {
        return sprintf('OFR/%s/%04d', date('Y', strtotime((string) ($offer->offer_date ?: $offer->created_at ?: 'now'))), $offer->id);
    }

    /** Merge values for an offer (same names as employee letters, so one template style fits). */
    public static function values(object $offer, int $companyId, array $extra = []): array
    {
        $c = $offer->candidate_id ? DB::table('candidates')->find($offer->candidate_id) : null;
        $name = trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? ''));
        $case = SchemaCache::hasTable('onboarding_cases')
            ? DB::table('onboarding_cases')->where('offer_id', $offer->id)->whereNotIn('status', ['cancelled'])->orderByDesc('id')->first() : null;
        $deptId = $offer->department_id ?: ($case->department_id ?? null);
        $branchId = $case->branch_id ?? null;
        $entity = null;
        if (SchemaCache::hasTable('legal_entities')) {
            $entityId = $branchId ? DB::table('branches')->where('id', $branchId)->value('legal_entity_id') : null;
            $entity = DB::table('legal_entities')->where('company_id', $companyId)
                ->when($entityId, fn ($q) => $q->where('id', $entityId))->orderBy('id')->first();
        }
        $joining = $offer->start_date ?: ($offer->joining_date ?? null);
        $money = fn ($v) => $v !== null && $v !== '' ? '₹' . self::inr((float) $v) : '';

        $values = [
            'employee.name' => $name, 'employee.first_name' => (string) ($c->first_name ?? ''), 'employee.email' => (string) ($c->email ?? ''),
            'employee.designation' => (string) $offer->position,
            'employee.department' => $deptId ? (string) DB::table('departments')->where('id', $deptId)->value('name') : '',
            'employee.branch' => $branchId ? (string) DB::table('branches')->where('id', $branchId)->value('name') : '',
            'employee.employment_type' => (string) ($case->employment_type ?? ''),
            'employee.joining_date' => self::date($joining),
            'employee.address' => '',
            'company.name' => (string) DB::table('users')->where('id', $companyId)->value('name'),
            'company.legal_name' => $entity->legal_name ?? ($entity->name ?? ''), 'company.address' => $entity->address ?? '',
            'company.city' => $entity->city ?? '', 'company.state' => $entity->state ?? '', 'company.cin' => $entity->cin ?? '', 'company.gstin' => $entity->gstin ?? '',
            'letter.date' => self::date(now()->toDateString()), 'letter.number' => self::number($offer),
            'custom.annual_ctc' => $money($offer->salary), 'custom.ctc' => $money($offer->salary),
            'custom.bonus' => $money($offer->bonus ?? null), 'custom.benefits' => (string) ($offer->benefits ?? ''),
            'custom.offer_expiry' => self::date($offer->expiration_date ?? null),
        ];
        foreach ($extra as $key => $value) {
            $values['custom.' . $key] = (string) $value;
        }

        return $values;
    }

    /**
     * Render the letter. Returns [subject, body html, missing placeholders, template row|null].
     *
     * @return array{0: string, 1: string, 2: string[], 3: ?object}
     */
    public static function render(object $offer, int $companyId, array $extra = []): array
    {
        $template = self::template($companyId);
        $values = self::values($offer, $companyId, $extra);
        [$subject, $m1] = LetterRenderer::render((string) ($template->subject ?? self::DEFAULT_SUBJECT), $values, false);
        $body = (string) ($template->body ?? self::DEFAULT_BODY);
        if (! $template && $values['custom.offer_expiry'] === '') { // the built-in letter only mentions an expiry when there is one
            $body = str_replace(' This offer is valid until {{custom.offer_expiry}}.', '', $body);
        }
        [$html, $m2] = LetterRenderer::render($body, $values, true);
        $values['letter.subject'] = $subject;

        return [$subject, $html, array_values(array_unique(array_merge($m1, $m2))), $template];
    }

    /** The letter as PDF bytes. $draft adds the DRAFT mark (previews before release). */
    public static function pdf(object $offer, int $companyId, array $extra = [], bool $draft = false): string
    {
        [$subject, $html, , $template] = self::render($offer, $companyId, $extra);
        $letter = (object) [
            'company_id' => $companyId, 'template_id' => $template->id ?? null, 'issued_at' => now()->toDateTimeString(),
            'status' => $draft ? 'draft' : 'issued', 'letter_number' => self::number($offer), 'subject' => $subject, 'body' => $html,
            'acknowledged_at' => null, 'ack_name' => null, 'ack_ip' => null, 'ack_hash' => null,
        ];

        return \Barryvdh\DomPDF\Facade\Pdf::loadHTML(LetterService::html($letter))->setPaper('a4')->output();
    }

    /**
     * Render, check and store the letter on the offer (release). Missing values stop the release so
     * a candidate never receives "[employee.department]" in their letter.
     *
     * @return array{path: string, disk: string, name: string, content: string, number: string}
     */
    public static function issue(object $offer, int $companyId, array $extra = []): array
    {
        [, , $missing] = self::render($offer, $companyId, $extra);
        if ($missing) {
            throw ValidationException::withMessages(['extra' => 'The offer letter needs these values: ' . implode(', ', $missing)
                . '. Add them under "Additional values" (name = value, e.g. ' . preg_replace('/^custom\./', '', $missing[0]) . ' = …) or complete the offer.']);
        }
        $content = self::pdf($offer, $companyId, $extra);
        $disk = DocumentCenter::disk();
        $path = "offer-letters/{$companyId}/{$offer->id}/" . Str::uuid() . '.pdf';
        Storage::disk($disk)->put($path, $content);
        $old = (string) ($offer->offer_letter_path ?? '');
        if ($old !== '') {
            [$oldDisk, $oldPath] = str_contains($old, '::') ? explode('::', $old, 2) : [$disk, $old];
            try {
                Storage::disk($oldDisk)->delete($oldPath);
            } catch (\Throwable) {
                // an unreadable old file must not block the release
            }
        }
        DB::table('offers')->where('id', $offer->id)->update(['offer_letter_path' => $disk . '::' . $path, 'updated_at' => now()]);

        return ['path' => $path, 'disk' => $disk, 'name' => self::fileName($offer), 'content' => $content, 'number' => self::number($offer)];
    }

    /** [disk, path] of the stored letter, or null. */
    public static function stored(object $offer): ?array
    {
        $raw = (string) ($offer->offer_letter_path ?? '');
        if ($raw === '') {
            return null;
        }
        [$disk, $path] = str_contains($raw, '::') ? explode('::', $raw, 2) : [DocumentCenter::disk(), $raw];
        try {
            return Storage::disk($disk)->exists($path) ? [$disk, $path] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function fileName(object $offer): string
    {
        $c = $offer->candidate_id ? DB::table('candidates')->find($offer->candidate_id) : null;
        $who = trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')) ?: 'Candidate';

        return preg_replace('/[^A-Za-z0-9 _.-]+/', '-', 'Offer letter - ' . $who) . '.pdf';
    }

    private static function date(?string $value): string
    {
        return $value ? date('d F Y', strtotime(substr($value, 0, 10))) : '';
    }

    /** 1234567.5 → "12,34,567.50" (Indian grouping). */
    private static function inr(float $amount): string
    {
        [$int, $dec] = explode('.', number_format($amount, 2, '.', ''));
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        if ($rest !== '' && $rest !== false) {
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest . ',' . $last3;
        }

        return $int . ($dec !== '00' ? '.' . $dec : '');
    }
}
