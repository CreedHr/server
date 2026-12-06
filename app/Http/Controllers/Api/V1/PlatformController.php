<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use App\Models\ReferralSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Real application settings for the SPA's Settings page (replaces the old Inertia settings screens).
 *
 *   GET  /platform/settings              → groups visible to the caller, with field schema + current values
 *   PUT  /platform/settings/{group}      → { values: {...} }
 *   POST /platform/settings/email/test   → { email } sends a test email with the saved mail settings
 *   POST /platform/cache/clear           → super admin: optimize:clear
 *
 * Storage: groups with store=settings use the key/value `settings` table for the owner
 * (super admin → own id, company users → the company id), exactly the keys the old
 * SystemSettingsController / EmailSettingController / CurrencySettingController wrote.
 * `referral` → referral_settings row, `landing` → landing_page_settings row.
 */
class PlatformController extends Controller
{
    private const MASK = '••••••••';

    private function ctx(Request $request): ApiContext
    {
        return new ApiContext($request->user());
    }

    private function f(string $key, string $label, string $type = 'text', array $extra = []): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type] + $extra;
    }

    /** @return array<string, array{label:string, description:string, tiers:string[], store:string, fields:array}> */
    private function groups(): array
    {
        $timezones = array_keys(config('timezones', ['UTC' => 'UTC']));
        $languages = collect(json_decode((string) @file_get_contents(resource_path('lang/language.json')), true) ?: [['code' => 'en', 'name' => 'English']])
            ->map(fn ($l) => ['value' => $l['code'], 'label' => $l['name'] . ' (' . $l['code'] . ')'])->values()->all();
        $currencies = DB::table('currencies')->orderBy('code')->get(['code', 'name'])
            ->map(fn ($c) => ['value' => $c->code, 'label' => "{$c->code} — {$c->name}"])->all();
        $yesNo = ['type' => 'switch'];
        $s3 = ['showIf' => ['storage_type' => 'aws_s3']];
        $wasabi = ['showIf' => ['storage_type' => 'wasabi']];

        return [
            'system' => [
                'label' => 'System', 'description' => 'Language, date & time formats, timezone and sign-up rules.',
                'tiers' => ['superadmin', 'company'], 'store' => 'settings',
                'fields' => [
                    $this->f('defaultLanguage', 'Default language', 'select', ['options' => $languages, 'rules' => 'required|string']),
                    $this->f('dateFormat', 'Date format', 'select', ['rules' => 'required|string', 'options' => [
                        ['value' => 'Y-m-d', 'label' => '2026-11-15'], ['value' => 'd-m-Y', 'label' => '15-11-2026'],
                        ['value' => 'm-d-Y', 'label' => '11-15-2026'], ['value' => 'd/m/Y', 'label' => '15/11/2026'],
                        ['value' => 'm/d/Y', 'label' => '11/15/2026'], ['value' => 'd M Y', 'label' => '15 Nov 2026'],
                        ['value' => 'M d, Y', 'label' => 'Nov 15, 2026'],
                    ]]),
                    $this->f('timeFormat', 'Time format', 'select', ['rules' => 'required|string', 'options' => [
                        ['value' => 'H:i', 'label' => '24-hour (14:30)'], ['value' => 'h:i A', 'label' => '12-hour (02:30 PM)'], ['value' => 'g:i a', 'label' => '12-hour (2:30 pm)'],
                    ]]),
                    $this->f('calendarStartDay', 'Week starts on', 'select', ['rules' => 'required|string', 'options' => [
                        ['value' => 'sunday', 'label' => 'Sunday'], ['value' => 'monday', 'label' => 'Monday'],
                    ]]),
                    $this->f('defaultTimezone', 'Timezone', 'select', ['options' => $timezones, 'rules' => 'required|string']),
                    $this->f('emailVerification', 'Require email verification on sign-up', 'switch', ['tier' => 'superadmin']),
                    $this->f('landingPageEnabled', 'Public landing page enabled', 'switch', ['tier' => 'superadmin']),
                ],
            ],
            'brand' => [
                'label' => 'Brand', 'description' => 'Product title, footer and theme. (Logo files are managed in the media library.)',
                'tiers' => ['superadmin', 'company'], 'store' => 'settings',
                'fields' => [
                    $this->f('titleText', 'Title text', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('footerText', 'Footer text', 'text', ['rules' => 'nullable|string|max:500']),
                    $this->f('themeColor', 'Theme colour', 'select', ['options' => ['yellow', 'blue', 'green', 'purple', 'orange', 'red', 'custom'], 'rules' => 'nullable|in:yellow,blue,green,purple,orange,red,custom']),
                    $this->f('customColor', 'Custom colour', 'color', ['showIf' => ['themeColor' => 'custom'], 'rules' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/']]),
                    $this->f('themeMode', 'Theme mode', 'select', ['options' => ['light', 'dark', 'system'], 'rules' => 'nullable|in:light,dark,system']),
                    $this->f('sidebarVariant', 'Sidebar variant', 'select', ['options' => ['inset', 'floating', 'minimal'], 'rules' => 'nullable|in:inset,floating,minimal']),
                    $this->f('sidebarStyle', 'Sidebar style', 'select', ['options' => ['plain', 'colored', 'gradient'], 'rules' => 'nullable|in:plain,colored,gradient']),
                    $this->f('layoutDirection', 'Layout direction', 'select', ['options' => ['left', 'right'], 'rules' => 'nullable|in:left,right']),
                    $this->f('logoDark', 'Logo (dark) path', 'text', ['rules' => 'nullable|string']),
                    $this->f('logoLight', 'Logo (light) path', 'text', ['rules' => 'nullable|string']),
                    $this->f('favicon', 'Favicon path', 'text', ['rules' => 'nullable|string']),
                ],
            ],
            'currency' => [
                'label' => 'Currency', 'description' => 'Default currency and number formatting.',
                'tiers' => ['superadmin', 'company'], 'store' => 'settings',
                'fields' => [
                    $this->f('defaultCurrency', 'Default currency', 'select', ['options' => $currencies, 'rules' => 'required|string|exists:currencies,code']),
                    $this->f('decimalFormat', 'Decimal places', 'select', ['options' => ['0', '1', '2', '3', '4'], 'rules' => 'required|in:0,1,2,3,4']),
                    $this->f('decimalSeparator', 'Decimal separator', 'select', ['options' => ['.', ','], 'rules' => 'required|in:.,,']),
                    $this->f('thousandsSeparator', 'Thousands separator', 'select', ['options' => [',', '.', ' ', "'"], 'rules' => 'required|string']),
                    $this->f('currencySymbolPosition', 'Symbol position', 'select', ['options' => ['before', 'after'], 'rules' => 'required|in:before,after']),
                    $this->f('currencySymbolSpace', 'Space between symbol and amount', 'switch'),
                    $this->f('floatNumber', 'Show decimals', 'switch'),
                ],
            ],
            'email' => [
                'label' => 'Email (SMTP)', 'description' => 'Mail server used for notifications and welcome emails.',
                'tiers' => ['superadmin', 'company'], 'store' => 'settings',
                'fields' => [
                    $this->f('email_provider', 'Provider', 'select', ['options' => ['smtp', 'mailgun', 'ses', 'postmark', 'sendmail'], 'rules' => 'required|string']),
                    $this->f('email_driver', 'Driver', 'select', ['options' => ['smtp', 'sendmail', 'mailgun', 'ses', 'postmark', 'log'], 'rules' => 'required|string']),
                    $this->f('email_host', 'Host', 'text', ['rules' => 'required|string']),
                    $this->f('email_port', 'Port', 'text', ['rules' => 'required|string']),
                    $this->f('email_username', 'Username', 'text', ['rules' => 'required|string']),
                    $this->f('email_password', 'Password', 'password', ['rules' => 'nullable|string']),
                    $this->f('email_encryption', 'Encryption', 'select', ['options' => ['tls', 'ssl', 'none'], 'rules' => 'required|string']),
                    $this->f('email_from_address', 'From address', 'email', ['rules' => 'required|email']),
                    $this->f('email_from_name', 'From name', 'text', ['rules' => 'required|string']),
                ],
            ],
            'storage' => [
                'label' => 'Storage', 'description' => 'Where uploaded files are stored and which files are allowed.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('storage_type', 'Storage driver', 'select', ['options' => [['value' => 'local', 'label' => 'Local disk'], ['value' => 'aws_s3', 'label' => 'Amazon S3'], ['value' => 'wasabi', 'label' => 'Wasabi']], 'rules' => 'required|in:local,aws_s3,wasabi']),
                    $this->f('storage_file_types', 'Allowed file types', 'text', ['rules' => 'required|string', 'help' => 'Comma-separated extensions, e.g. jpg,png,pdf']),
                    $this->f('storage_max_upload_size', 'Max upload size (KB)', 'number', ['rules' => 'required|numeric|min:1']),
                    $this->f('aws_access_key_id', 'AWS access key', 'text', $s3 + ['rules' => 'required_if:storage_type,aws_s3|nullable|string']),
                    $this->f('aws_secret_access_key', 'AWS secret key', 'password', $s3 + ['rules' => 'nullable|string']),
                    $this->f('aws_default_region', 'AWS region', 'text', $s3 + ['rules' => 'required_if:storage_type,aws_s3|nullable|string']),
                    $this->f('aws_bucket', 'AWS bucket', 'text', $s3 + ['rules' => 'required_if:storage_type,aws_s3|nullable|string']),
                    $this->f('aws_url', 'AWS URL', 'text', $s3 + ['rules' => 'nullable|string']),
                    $this->f('aws_endpoint', 'AWS endpoint', 'text', $s3 + ['rules' => 'nullable|string']),
                    $this->f('wasabi_access_key', 'Wasabi access key', 'text', $wasabi + ['rules' => 'required_if:storage_type,wasabi|nullable|string']),
                    $this->f('wasabi_secret_key', 'Wasabi secret key', 'password', $wasabi + ['rules' => 'nullable|string']),
                    $this->f('wasabi_region', 'Wasabi region', 'text', $wasabi + ['rules' => 'required_if:storage_type,wasabi|nullable|string']),
                    $this->f('wasabi_bucket', 'Wasabi bucket', 'text', $wasabi + ['rules' => 'required_if:storage_type,wasabi|nullable|string']),
                    $this->f('wasabi_url', 'Wasabi URL', 'text', $wasabi + ['rules' => 'nullable|string']),
                    $this->f('wasabi_root', 'Wasabi root folder', 'text', $wasabi + ['rules' => 'nullable|string']),
                ],
            ],
            'recaptcha' => [
                'label' => 'reCAPTCHA', 'description' => 'Google reCAPTCHA on public forms.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('recaptchaEnabled', 'Enable reCAPTCHA', 'switch'),
                    $this->f('recaptchaVersion', 'Version', 'select', ['options' => ['v2', 'v3'], 'rules' => 'nullable|in:v2,v3']),
                    $this->f('recaptchaSiteKey', 'Site key', 'text', ['rules' => 'nullable|string']),
                    $this->f('recaptchaSecretKey', 'Secret key', 'password', ['rules' => 'nullable|string']),
                ],
            ],
            'chatgpt' => [
                'label' => 'ChatGPT', 'description' => 'OpenAI key used by plans with AI integration.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('chatgptKey', 'API key', 'password', ['rules' => 'nullable|string']),
                    $this->f('chatgptModel', 'Model', 'text', ['rules' => 'nullable|string', 'placeholder' => 'gpt-4o-mini']),
                ],
            ],
            'cookie' => [
                'label' => 'Cookie consent', 'description' => 'Cookie banner texts on the public site.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('enableLogging', 'Enable cookie logging', 'switch'),
                    $this->f('strictlyNecessaryCookies', 'Strictly necessary cookies', 'switch'),
                    $this->f('cookieTitle', 'Cookie title', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('cookieDescription', 'Cookie description', 'textarea', ['rules' => 'nullable|string']),
                    $this->f('strictlyCookieTitle', 'Strictly necessary title', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('strictlyCookieDescription', 'Strictly necessary description', 'textarea', ['rules' => 'nullable|string']),
                    $this->f('contactUsDescription', 'Contact us text', 'textarea', ['rules' => 'nullable|string']),
                    $this->f('contactUsUrl', 'Contact us URL', 'text', ['rules' => 'nullable|url']),
                ],
            ],
            'seo' => [
                'label' => 'SEO', 'description' => 'Meta tags for the public site.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('metaKeywords', 'Meta keywords', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('metaDescription', 'Meta description', 'textarea', ['rules' => 'nullable|string|max:160']),
                    $this->f('metaImage', 'Meta image path', 'text', ['rules' => 'nullable|string']),
                ],
            ],
            'google-calendar' => [
                'label' => 'Google Calendar', 'description' => 'Service-account JSON used to sync interviews and meetings to Google Calendar.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('googleCalendarEnabled', 'Enable Google Calendar sync', 'switch'),
                    $this->f('googleCalendarId', 'Calendar ID', 'text', ['rules' => 'nullable|string|max:255', 'help' => 'The calendar the events are written to (e.g. team@company.com).']),
                    $this->f('googleCalendarJsonPath', 'Service-account JSON path', 'text', ['help' => 'Upload the JSON file below; the path is filled automatically.']),
                ],
            ],
            'referral' => [
                'label' => 'Referral program', 'description' => 'Commission companies earn when companies they referred buy a plan.',
                'tiers' => ['superadmin'], 'store' => 'referral',
                'fields' => [
                    $this->f('is_enabled', 'Referral program enabled', 'switch'),
                    $this->f('commission_percentage', 'Commission (%)', 'number', ['rules' => 'required|numeric|min:0|max:100']),
                    $this->f('threshold_amount', 'Minimum payout amount', 'number', ['rules' => 'required|numeric|min:0']),
                    $this->f('guidelines', 'Guidelines shown to companies', 'textarea', ['rules' => 'nullable|string']),
                ],
            ],
            'landing' => [
                'label' => 'Landing page', 'description' => 'Public website contact details and sections. Custom pages are under Platform → Custom Pages.',
                'tiers' => ['superadmin'], 'store' => 'landing',
                'fields' => [
                    $this->f('company_name', 'Company name', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('contact_email', 'Contact email', 'email', ['rules' => 'nullable|email']),
                    $this->f('contact_phone', 'Contact phone', 'text', ['rules' => 'nullable|string|max:50']),
                    $this->f('contact_address', 'Contact address', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('hero_title', 'Hero title', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('hero_subtitle', 'Hero subtitle', 'textarea', ['rules' => 'nullable|string']),
                    $this->f('config_sections', 'All sections (JSON, advanced)', 'textarea', ['rules' => 'nullable|json', 'help' => 'Full landing-page section configuration. Must stay valid JSON.']),
                ],
            ],
        ];
    }

    private function owner(ApiContext $ctx): int
    {
        return $ctx->companyId ?? $ctx->user->id;
    }

    private function visibleGroups(ApiContext $ctx): array
    {
        if ($ctx->isEmployee()) {
            return [];
        }
        $tier = $ctx->isSuperAdmin() ? 'superadmin' : 'company';
        $out = [];
        foreach ($this->groups() as $key => $group) {
            if (! in_array($tier, $group['tiers'], true)) {
                continue;
            }
            // HR / Manager / custom roles: only the groups their permissions unlock
            if ($ctx->isStaff() && ! $ctx->can(\App\Api\PermissionMap::SETTINGS[$key] ?? '__none__')) {
                continue;
            }
            $group['fields'] = array_values(array_filter($group['fields'], fn ($f) => ! isset($f['tier']) || $f['tier'] === $tier));
            $out[$key] = $group;
        }

        return $out;
    }

    private function readValues(ApiContext $ctx, array $group): array
    {
        $keys = array_column($group['fields'], 'key');
        if ($group['store'] === 'referral') {
            $row = ReferralSetting::current();
            $values = ['is_enabled' => (bool) $row->is_enabled, 'commission_percentage' => (float) $row->commission_percentage,
                'threshold_amount' => (float) $row->threshold_amount, 'guidelines' => $row->guidelines];
        } elseif ($group['store'] === 'landing') {
            $row = DB::table('landing_page_settings')->first();
            $sections = json_decode((string) ($row->config_sections ?? '{}'), true) ?: [];
            $hero = collect($sections['sections'] ?? [])->firstWhere('key', 'hero') ?? [];
            $values = [
                'company_name' => $row->company_name ?? null, 'contact_email' => $row->contact_email ?? null,
                'contact_phone' => $row->contact_phone ?? null, 'contact_address' => $row->contact_address ?? null,
                'hero_title' => $hero['title'] ?? null, 'hero_subtitle' => $hero['subtitle'] ?? null,
                'config_sections' => $row ? json_encode($sections, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ];
        } else {
            $stored = DB::table('settings')->where('user_id', $this->owner($ctx))->whereIn('key', $keys)->pluck('value', 'key')->all();
            $values = [];
            foreach ($group['fields'] as $field) {
                $v = $stored[$field['key']] ?? null;
                $values[$field['key']] = $field['type'] === 'switch' ? in_array((string) $v, ['1', 'true', 'on'], true) : $v;
            }
        }
        foreach ($group['fields'] as $field) {
            if ($field['type'] === 'password' && ! empty($values[$field['key']])) {
                $values[$field['key']] = self::MASK;
            }
        }

        return $values;
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $out = [];
        foreach ($this->visibleGroups($ctx) as $key => $group) {
            $out[] = [
                'key' => $key,
                'label' => $group['label'],
                'description' => $group['description'],
                'fields' => array_map(fn ($f) => array_diff_key($f, ['rules' => 1, 'tier' => 1]), $group['fields']),
                'values' => $this->readValues($ctx, $group),
            ];
        }

        return response()->json(['groups' => $out]);
    }

    public function saveSettings(Request $request, string $group): JsonResponse
    {
        $ctx = $this->ctx($request);
        $groups = $this->visibleGroups($ctx);
        if (! isset($groups[$group])) {
            throw new HttpException(403, 'You cannot change these settings.');
        }
        $spec = $groups[$group];
        $input = (array) $request->input('values', []);

        // drop untouched secrets, normalise switches
        $rules = [];
        foreach ($spec['fields'] as $field) {
            $k = $field['key'];
            if ($field['type'] === 'password' && (($input[$k] ?? '') === self::MASK || ($input[$k] ?? '') === '')) {
                unset($input[$k]);
                continue;
            }
            if ($field['type'] === 'switch' && array_key_exists($k, $input)) {
                $input[$k] = filter_var($input[$k], FILTER_VALIDATE_BOOLEAN);
            }
            $rules[$k] = $field['rules'] ?? 'nullable';
        }
        $input = array_intersect_key($input, $rules);
        Validator::make($input, array_intersect_key($rules, $input))->validate();

        if ($spec['store'] === 'referral') {
            ReferralSetting::current()->update($input);
        } elseif ($spec['store'] === 'landing') {
            $row = DB::table('landing_page_settings')->first();
            $sections = isset($input['config_sections']) && $input['config_sections'] !== ''
                ? json_decode((string) $input['config_sections'], true)
                : (json_decode((string) ($row->config_sections ?? '{}'), true) ?: []);
            if (array_key_exists('hero_title', $input) || array_key_exists('hero_subtitle', $input)) {
                $sections['sections'] = collect($sections['sections'] ?? [])->map(function ($s) use ($input) {
                    if (($s['key'] ?? null) === 'hero') {
                        foreach (['hero_title' => 'title', 'hero_subtitle' => 'subtitle'] as $in => $out) {
                            if (array_key_exists($in, $input)) {
                                $s[$out] = $input[$in];
                            }
                        }
                    }

                    return $s;
                })->values()->all();
            }
            $data = array_intersect_key($input, array_flip(['company_name', 'contact_email', 'contact_phone', 'contact_address']));
            $data['config_sections'] = json_encode($sections);
            $data['updated_at'] = now();
            if ($row) {
                DB::table('landing_page_settings')->where('id', $row->id)->update($data);
            } else {
                DB::table('landing_page_settings')->insert($data + ['created_at' => now()]);
            }
        } else {
            $owner = $this->owner($ctx);
            foreach ($input as $key => $value) {
                $stored = is_bool($value) ? ($value ? '1' : '0') : (is_null($value) ? null : (string) $value);
                $updated = DB::table('settings')->where('user_id', $owner)->where('key', $key)
                    ->update(['value' => $stored, 'updated_at' => now()]);
                if (! $updated) {
                    DB::table('settings')->insert(['user_id' => $owner, 'key' => $key, 'value' => $stored, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        return response()->json([
            'message' => "{$spec['label']} settings saved",
            'values' => $this->readValues($ctx, $spec),
        ]);
    }

    /** Sends a test message using the saved SMTP settings of the caller's owner. */
    public function testEmail(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if ($ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can('manage-email-settings'))) {
            throw new HttpException(403, 'Only administrators can test email settings.');
        }
        $data = $request->validate(['email' => 'required|email']);
        $s = DB::table('settings')->where('user_id', $this->owner($ctx))->where('key', 'like', 'email_%')->pluck('value', 'key');
        if (empty($s['email_host'])) {
            throw ValidationException::withMessages(['email' => 'Save the email settings first.']);
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $s['email_host'],
            'mail.mailers.smtp.port' => (int) ($s['email_port'] ?? 587),
            'mail.mailers.smtp.username' => $s['email_username'] ?? null,
            'mail.mailers.smtp.password' => $s['email_password'] ?? null,
            'mail.mailers.smtp.encryption' => ($s['email_encryption'] ?? 'tls') === 'none' ? null : ($s['email_encryption'] ?? 'tls'),
            'mail.from.address' => $s['email_from_address'] ?? config('mail.from.address'),
            'mail.from.name' => $s['email_from_name'] ?? config('app.name'),
        ]);
        try {
            Mail::raw('This is a test email from ' . config('app.name') . '. Your email settings work.', function ($m) use ($data) {
                $m->to($data['email'])->subject(config('app.name') . ' test email');
            });
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['email' => 'Sending failed: ' . $e->getMessage()]);
        }

        return response()->json(['message' => "Test email sent to {$data['email']}"]);
    }

    public function clearCache(Request $request): JsonResponse
    {
        if (! $this->ctx($request)->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        Artisan::call('optimize:clear');
        \App\Api\SchemaCache::flush();

        return response()->json(['message' => 'Application cache cleared']);
    }

    /** POST /platform/settings/google-calendar — uploads the service-account JSON. */
    public function uploadGoogleCalendar(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        $request->validate(['file' => 'required|file|mimes:json|max:2048']);
        $path = $request->file('file')->store('google-calendar', 'public');
        DB::table('settings')->updateOrInsert(
            ['user_id' => $ctx->user->id, 'key' => 'googleCalendarJsonPath'],
            ['value' => $path, 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json(['message' => 'Google Calendar credentials uploaded.', 'path' => $path]);
    }

    /** Ends an impersonation session started by "Login as company" (revokes the current token). */
    public function stopImpersonating(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if (! $token || (! str_starts_with((string) $token->name, 'impersonated-by:') && ! str_starts_with((string) $token->name, 'support:'))) {
            throw ValidationException::withMessages(['_' => 'This session is not an impersonation.']);
        }
        $token->delete();

        return response()->json(['ok' => true]);
    }
}
