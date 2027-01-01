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
    private const IMAGE_TYPES = 'png,jpg,jpeg,webp';
    private const UPLOAD_TYPES = ['image', 'file'];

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
        $timezones = $this->timezoneOptions();
        $zoneNow = date_default_timezone_get(); // the CompanyTimezone middleware already applied the caller's company zone
        $zoneHelp = 'Pick the time zone your company works in (for India: Asia/Kolkata, India Standard Time, GMT+05:30). '
            . 'It decides what "now" and "today" are for everyone in the company: attendance dates, clock-in and clock-out times, late marks, '
            . 'leave and holiday dates, scheduled changes, and the times shown on screens, reports and e-mails. '
            . 'Times already recorded keep the value they were saved with. Right now it is '
            . (new \DateTimeImmutable('now', new \DateTimeZone($zoneNow)))->format('d M Y, H:i') . " in {$zoneNow}.";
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
                    $this->f('defaultTimezone', 'Timezone', 'select', ['options' => $timezones, 'rules' => ['required', 'string', 'timezone:all'], 'help' => $zoneHelp]),
                    $this->f('emailVerification', 'Require email verification on sign-up', 'switch', ['tier' => 'superadmin']),
                    $this->f('landingPageEnabled', 'Public landing page enabled', 'switch', ['tier' => 'superadmin']),
                ],
            ],
            'brand' => [
                'label' => 'Brand', 'description' => 'Your logo, favicon, product title and footer. The logo and title appear in the sidebar, the browser tab and on printed documents.',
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
                    $this->f('logoLight', 'Logo for light backgrounds', 'image', ['accept' => self::IMAGE_TYPES, 'help' => 'PNG, JPG or WebP, up to 1 MB. A wide logo about 400 × 120 px looks best. Used on light pages and printed documents.']),
                    $this->f('logoDark', 'Logo for dark backgrounds', 'image', ['accept' => self::IMAGE_TYPES, 'help' => 'Optional. A white / light version of the logo for the dark theme. Falls back to the light logo.']),
                    $this->f('favicon', 'Favicon (browser tab icon)', 'image', ['accept' => self::IMAGE_TYPES . ',ico', 'help' => 'Square PNG or ICO, at least 64 × 64 px.']),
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
            'billing' => [
                'label' => 'Billing & GST', 'description' => 'Seller details printed on every subscription invoice, GST rate and renewal rules.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('billing_legal_name', 'Legal name (seller)', 'text', ['rules' => 'nullable|string|max:255']),
                    $this->f('billing_gstin', 'GSTIN', 'text', ['rules' => ['nullable', 'regex:' . \App\Api\Subscriptions::GSTIN_REGEX], 'help' => '15 characters, e.g. 29ABCDE1234F1Z5. Its first two digits set your state.']),
                    $this->f('billing_pan', 'PAN', 'text', ['rules' => ['nullable', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/']]),
                    $this->f('billing_address', 'Registered address', 'textarea', ['rules' => 'nullable|string|max:500']),
                    $this->f('billing_state_code', 'State (if no GSTIN)', 'select', ['options' => collect(\App\Api\Subscriptions::STATES)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "{$n} ({$c})"])->values()->all(), 'rules' => 'nullable|string|size:2']),
                    $this->f('billing_email', 'Billing email', 'email', ['rules' => 'nullable|email']),
                    $this->f('billing_gst_rate', 'GST rate (%)', 'number', ['rules' => 'nullable|numeric|min:0|max:28', 'help' => 'SaaS subscriptions are normally 18%.']),
                    $this->f('billing_sac', 'SAC code', 'text', ['rules' => 'nullable|string|max:10', 'help' => '998314 = IT infrastructure / hosting services; 997331 = software licensing.']),
                    $this->f('billing_prices_include_gst', 'Plan prices already include GST', 'switch'),
                    $this->f('billing_invoice_prefix', 'Invoice number prefix', 'text', ['rules' => ['nullable', 'regex:/^[A-Z0-9-]{1,8}$/'], 'help' => 'Invoices are numbered PREFIX/2026-27/00001.']),
                    $this->f('billing_reminder_days', 'Renewal reminders (days before expiry)', 'text', ['rules' => ['nullable', 'regex:/^\d{1,2}(,\d{1,2})*$/'], 'help' => 'Comma separated, e.g. 7,3,1']),
                    $this->f('billing_grace_days', 'Grace period after expiry (days)', 'number', ['rules' => 'nullable|integer|min:0|max:60', 'help' => 'After this the company moves to the default (free) plan.']),
                ],
            ],
            'tenants' => [
                'label' => 'Companies & data', 'description' => 'Company backups, deletion grace period, API limits and the default data-retention policy.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('tenant_deletion_grace_days', 'Days before a closed account is deleted', 'number', ['rules' => 'nullable|integer|min:1|max:365', 'help' => 'When a company closes its account (or you delete it), its data is kept read-only this long, then permanently deleted. Default 30.']),
                    $this->f('tenant_backup_keep_days', 'Automatic daily backups: keep for (days)', 'number', ['rules' => 'nullable|integer|min:0|max:365', 'help' => '0 = no automatic backups. Each company is backed up once a day and copies older than this are removed. Manual backups are kept until deleted.']),
                    $this->f('tenant_api_rate_per_minute', 'API requests per minute, per company', 'number', ['rules' => 'nullable|integer|min:60|max:100000', 'help' => 'Shared by all users and API keys of one company. Default 1200.']),
                    $this->f('retention_audit_days_default', 'Default audit-log retention (days)', 'number', ['rules' => ['nullable', 'integer', 'min:0', 'max:3650'], 'help' => '0 = keep forever. A company can set its own period under Settings → Account & data.']),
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
                    $this->f('metaImage', 'Share image', 'image', ['accept' => self::IMAGE_TYPES, 'help' => 'Shown when the public site is shared on WhatsApp, LinkedIn etc. 1200 × 630 px works best.']),
                ],
            ],
            'google-calendar' => [
                'label' => 'Google Calendar', 'description' => 'Service-account JSON used to sync interviews and meetings to Google Calendar.',
                'tiers' => ['superadmin'], 'store' => 'settings',
                'fields' => [
                    $this->f('googleCalendarEnabled', 'Enable Google Calendar sync', 'switch'),
                    $this->f('googleCalendarId', 'Calendar ID', 'text', ['rules' => 'nullable|string|max:255', 'help' => 'The calendar the events are written to (e.g. team@company.com).']),
                    $this->f('googleCalendarJsonPath', 'Service-account key (JSON)', 'file', ['accept' => 'json', 'private' => true, 'help' => 'Download the key from Google Cloud → IAM → Service accounts → Keys, then upload it here. It is stored privately.']),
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
            // uploads: the path is internal; the page gets a file name and (for public images) a URL
            if (in_array($field['type'], self::UPLOAD_TYPES, true)) {
                $path = $values[$field['key']] ?? null;
                // seeded defaults from the old app point at files that do not exist: treat as "nothing uploaded"
                if ($path && ! \Illuminate\Support\Facades\Storage::disk(empty($field['private']) ? 'public' : 'local')->exists((string) $path)) {
                    $path = null;
                }
                $values[$field['key']] = $path ? [
                    'name' => basename((string) $path),
                    'url' => empty($field['private']) ? self::publicUrl((string) $path) : null,
                ] : null;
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
            if (in_array($field['type'], self::UPLOAD_TYPES, true)) {
                unset($input[$k]);   // files go through the upload endpoint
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
            if ($group === 'storage') {
                \App\Services\StorageConfigService::clearCache();
            }
            foreach ($input as $key => $value) {
                $stored = is_bool($value) ? ($value ? '1' : '0') : (is_null($value) ? null : (string) $value);
                $updated = DB::table('settings')->where('user_id', $owner)->where('key', $key)
                    ->update(['value' => $stored, 'updated_at' => now()]);
                if (! $updated) {
                    DB::table('settings')->insert(['user_id' => $owner, 'key' => $key, 'value' => $stored, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        if ($group === 'system') {
            \App\Api\CompanyTime::forget($this->owner($ctx));
        }
        if ($group === 'brand') {
            $owner = $this->owner($ctx);
            if (array_intersect_key($input, array_flip(['themeColor', 'customColor', 'themeMode']))) {
                $marked = DB::table('settings')->where('user_id', $owner)->where('key', self::THEME_CHOSEN)->update(['value' => '1', 'updated_at' => now()]);
                if (! $marked) {
                    DB::table('settings')->insert(['user_id' => $owner, 'key' => self::THEME_CHOSEN, 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            \Illuminate\Support\Facades\Cache::forget("branding:{$owner}");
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

    /**
     * URL for a brand image. Served by GET /public/brand-assets/{owner}/{file} so it works without the
     * `storage:link` symlink; anything else on the public disk keeps its normal URL.
     */
    private static function publicUrl(string $path): string
    {
        if (preg_match('#^branding/(\d+)/([A-Za-z0-9._-]+)$#', $path, $m)) {
            return url("/api/v1/public/brand-assets/{$m[1]}/{$m[2]}");
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->url($path);
    }

    /** GET /public/brand-assets/{owner}/{file} — logos, favicon and share image (public by design). */
    public function brandAsset(int $owner, string $file)
    {
        $path = "branding/{$owner}/{$file}";
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $file) || ! $disk->exists($path)) {
            abort(404);
        }
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'ico' => 'image/x-icon'][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if (! $mime) {
            abort(404);
        }

        return response()->file($disk->path($path), ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The upload field `$field` of settings group `$group`, if the caller may change that group. */
    private function uploadField(ApiContext $ctx, string $group, string $field): array
    {
        $groups = $this->visibleGroups($ctx);
        if (! isset($groups[$group])) {
            throw new HttpException(403, 'You cannot change these settings.');
        }
        $spec = collect($groups[$group]['fields'])->firstWhere('key', $field);
        if (! $spec || ! in_array($spec['type'], self::UPLOAD_TYPES, true) || $groups[$group]['store'] !== 'settings') {
            throw new HttpException(404, 'That setting does not take a file.');
        }

        return $spec;
    }

    private function putSetting(int $owner, string $key, ?string $value): void
    {
        $updated = DB::table('settings')->where('user_id', $owner)->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
        if (! $updated) {
            DB::table('settings')->insert(['user_id' => $owner, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * POST /platform/settings/{group}/files/{field}  (multipart "file")
     * Logos, favicon and share image go to the public disk (they are shown on the login page and in emails);
     * credential files (Google service-account key) go to the private disk.
     */
    public function uploadFile(Request $request, string $group, string $field): JsonResponse
    {
        $ctx = $this->ctx($request);
        $spec = $this->uploadField($ctx, $group, $field);
        $types = (string) ($spec['accept'] ?? self::IMAGE_TYPES);
        $request->validate(['file' => ['required', 'file', 'max:' . ($spec['type'] === 'image' ? 1024 : 2048), 'mimes:' . $types]], [
            'file.mimes' => 'Choose a ' . strtoupper(str_replace(',', ', ', $types)) . ' file.',
            'file.max' => $spec['type'] === 'image' ? 'The image must be 1 MB or smaller.' : 'The file must be 2 MB or smaller.',
        ]);
        $file = $request->file('file');
        if ($spec['type'] === 'image' && $file->getClientOriginalExtension() !== 'ico' && ! @getimagesize($file->getRealPath())) {
            throw ValidationException::withMessages(['file' => 'That file is not a readable image.']);
        }
        if ($field === 'googleCalendarJsonPath') {
            $json = json_decode((string) file_get_contents($file->getRealPath()), true);
            if (($json['type'] ?? null) !== 'service_account' || empty($json['client_email']) || empty($json['private_key'])) {
                throw ValidationException::withMessages(['file' => 'This is not a Google service-account key (it needs type "service_account", client_email and private_key).']);
            }
        }
        $owner = $this->owner($ctx);
        $disk = ! empty($spec['private']) ? 'local' : 'public';
        $old = DB::table('settings')->where('user_id', $owner)->where('key', $field)->value('value');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->storeAs(! empty($spec['private']) ? "settings/{$owner}" : "branding/{$owner}", $field . '-' . now()->format('YmdHis') . '.' . $ext, $disk);
        $this->putSetting($owner, $field, $path);
        if ($old && $old !== $path) {
            foreach (['public', 'local'] as $d) {
                \Illuminate\Support\Facades\Storage::disk($d)->delete($old);
            }
        }
        \Illuminate\Support\Facades\Cache::forget("branding:{$owner}");
        \App\Api\AuditLog::record('update', 'settings', null, "{$spec['label']} uploaded", [], $ctx->user, $ctx->companyId);

        return response()->json(['message' => "{$spec['label']} uploaded", 'value' => ['name' => basename($path), 'url' => $disk === 'public' ? self::publicUrl($path) : null]]);
    }

    /** DELETE /platform/settings/{group}/files/{field} */
    public function removeFile(Request $request, string $group, string $field): JsonResponse
    {
        $ctx = $this->ctx($request);
        $spec = $this->uploadField($ctx, $group, $field);
        $owner = $this->owner($ctx);
        $old = DB::table('settings')->where('user_id', $owner)->where('key', $field)->value('value');
        if ($old) {
            foreach (['public', 'local'] as $d) {
                \Illuminate\Support\Facades\Storage::disk($d)->delete($old);
            }
        }
        $this->putSetting($owner, $field, null);
        \Illuminate\Support\Facades\Cache::forget("branding:{$owner}");

        return response()->json(['message' => "{$spec['label']} removed"]);
    }

    /** Kept for older clients: the Google key upload is now POST /platform/settings/google-calendar/files/googleCalendarJsonPath. */
    public function uploadGoogleCalendar(Request $request): JsonResponse
    {
        return $this->uploadFile($request, 'google-calendar', 'googleCalendarJsonPath');
    }

    /** Time zone choices, value = zone id, label = "(GMT+05:30) Asia/Kolkata (India Standard Time)"; India first. */
    private function timezoneOptions(): array
    {
        $names = config('timezones', ['UTC' => 'UTC']);
        $out = [];
        foreach ($names as $zone => $label) {
            if (! \App\Api\CompanyTime::valid($zone)) {
                continue;
            }
            $name = trim((string) preg_replace('/^\(GMT[^)]*\)\s*/', '', (string) $label)) ?: $zone;
            $out[$zone] = ['value' => $zone, 'label' => \App\Api\CompanyTime::offset($zone) . ' ' . $name];
        }
        $first = array_values(array_filter([$out['Asia/Kolkata'] ?? null, $out['UTC'] ?? null]));
        $rest = array_values(array_diff_key($out, array_flip(['Asia/Kolkata', 'UTC'])));

        return array_merge($first, $rest);
    }

    /** Settings key set once an account saves its theme colour / mode in Settings → Brand. */
    public const THEME_CHOSEN = 'brandThemeChosen';

    public const THEME_PALETTE = ['yellow' => '#eab308', 'blue' => '#2b9cf2', 'green' => '#10b981', 'purple' => '#8b5cf6', 'orange' => '#f97316', 'red' => '#ef4444'];

    /** Brand values of one owner (company or super admin), with public URLs. */
    public static function brandOf(int $owner): array
    {
        return \Illuminate\Support\Facades\Cache::remember("branding:{$owner}", 600, function () use ($owner) {
            $s = DB::table('settings')->where('user_id', $owner)->whereIn('key', ['titleText', 'footerText', 'logoLight', 'logoDark', 'favicon', 'themeColor', 'customColor', 'themeMode', self::THEME_CHOSEN])->pluck('value', 'key');
            $url = fn (?string $p) => $p && \Illuminate\Support\Facades\Storage::disk('public')->exists($p) ? self::publicUrl($p) : null;
            $theme = $s['themeColor'] ?? null;
            // Every account was seeded with yellow / light by the old template. Those seeded values are not a choice,
            // so colour and mode only apply once the account has saved Settings → Brand (THEME_CHOSEN marker).
            $chosen = ! empty($s[self::THEME_CHOSEN]);
            $accent = $theme === 'custom' ? ($s['customColor'] ?? null) : (self::THEME_PALETTE[$theme] ?? null);
            if (! $chosen && $theme === 'yellow') {
                $accent = null;
            }
            $mode = $chosen && in_array($s['themeMode'] ?? null, ['light', 'dark', 'system'], true) ? $s['themeMode'] : null;

            return ['title' => $s['titleText'] ?? null, 'footer' => $s['footerText'] ?? null,
                'logoLight' => $url($s['logoLight'] ?? null), 'logoDark' => $url($s['logoDark'] ?? null), 'favicon' => $url($s['favicon'] ?? null),
                'accent' => $accent && preg_match('/^#[0-9A-Fa-f]{6}$/', $accent) ? strtolower($accent) : null,
                'mode' => $mode];
        });
    }

    private static function platformOwner(): ?int
    {
        return DB::table('users')->where('type', 'superadmin')->orderBy('id')->value('id');
    }

    /**
     * GET /public/branding?host= — the brand for the login and sign-up pages: a company's own brand when the page
     * is opened on its verified custom domain, otherwise the platform brand.
     */
    public function publicBranding(Request $request): JsonResponse
    {
        $host = strtolower(trim((string) $request->query('host', '')));
        $owner = null;
        if ($host !== '' && \Illuminate\Support\Facades\Schema::hasTable('company_domains')) {
            $owner = DB::table('company_domains')->where('domain', $host)->whereNotNull('verified_at')->value('company_id');
        }
        $platform = ($p = self::platformOwner()) ? self::brandOf($p) : ['title' => null, 'footer' => null, 'logoLight' => null, 'logoDark' => null, 'favicon' => null, 'accent' => null, 'mode' => null];
        if (! $owner) {
            return response()->json($platform);
        }
        $own = self::brandOf((int) $owner);
        $out = [];
        foreach ($platform as $k => $v) {
            $out[$k] = $own[$k] ?? $v;
        }
        $out['company'] = DB::table('users')->where('id', $owner)->value('name');

        return response()->json($out);
    }

    // ------------------------------------------------------------------ custom domains (client branding)

    private function domainOwner(ApiContext $ctx): int
    {
        if (! $ctx->companyId || $ctx->isSuperAdmin() || $ctx->isEmployee() || ($ctx->isStaff() && ! $ctx->can('manage-brand-settings'))) {
            throw new HttpException(403, 'Only the company administrator can set a custom domain.');
        }

        return (int) $ctx->companyId;
    }

    private function domainPayload(?object $d): array
    {
        return ['domain' => $d ? [
            'name' => $d->domain, 'verified' => (bool) $d->verified_at, 'verifiedAt' => $d->verified_at,
            'txtName' => '_careercreed.' . $d->domain, 'txtValue' => 'careercreed-verify=' . $d->verify_token,
            'cname' => parse_url((string) (env('FRONTEND_URL') ?: config('app.url')), PHP_URL_HOST),
        ] : null];
    }

    /** GET /branding/domain */
    public function domain(Request $request): JsonResponse
    {
        $owner = $this->domainOwner($this->ctx($request));

        return response()->json($this->domainPayload(DB::table('company_domains')->where('company_id', $owner)->first()));
    }

    /** PUT /branding/domain { domain } — sets (or changes) the domain; it must be verified again. */
    public function saveDomain(Request $request): JsonResponse
    {
        $owner = $this->domainOwner($this->ctx($request));
        $domain = strtolower(trim((string) $request->input('domain'), " \t\n./"));
        $domain = preg_replace('#^https?://#', '', $domain);
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
            throw ValidationException::withMessages(['domain' => 'Enter a domain like hr.yourcompany.in (no http://).']);
        }
        $platformHost = parse_url((string) (env('FRONTEND_URL') ?: config('app.url')), PHP_URL_HOST);
        if ($platformHost && ($domain === $platformHost || str_ends_with($domain, '.' . $platformHost))) {
            throw ValidationException::withMessages(['domain' => 'Use a domain your company owns.']);
        }
        if (DB::table('company_domains')->where('domain', $domain)->where('company_id', '!=', $owner)->exists()) {
            throw ValidationException::withMessages(['domain' => 'This domain is already used by another company.']);
        }
        $existing = DB::table('company_domains')->where('company_id', $owner)->first();
        if (! $existing || $existing->domain !== $domain) {
            DB::table('company_domains')->updateOrInsert(['company_id' => $owner], [
                'domain' => $domain, 'verify_token' => \Illuminate\Support\Str::random(32), 'verified_at' => null, 'updated_at' => now(), 'created_at' => now(),
            ]);
        }
        \App\Api\AuditLog::record('update', 'settings', null, "Custom domain set to {$domain}", [], $request->user(), $owner);

        return response()->json(['message' => 'Domain saved. Add the DNS records shown, then click Verify.'] + $this->domainPayload(DB::table('company_domains')->where('company_id', $owner)->first()));
    }

    /** POST /branding/domain/verify — looks for the TXT record. */
    public function verifyDomain(Request $request): JsonResponse
    {
        $owner = $this->domainOwner($this->ctx($request));
        $d = DB::table('company_domains')->where('company_id', $owner)->first();
        if (! $d) {
            throw ValidationException::withMessages(['domain' => 'Save a domain first.']);
        }
        $expected = 'careercreed-verify=' . $d->verify_token;
        $records = @dns_get_record('_careercreed.' . $d->domain, DNS_TXT) ?: [];
        $found = collect($records)->contains(fn ($r) => trim((string) ($r['txt'] ?? ''), '"') === $expected);
        if (! $found) {
            throw ValidationException::withMessages(['domain' => 'The TXT record was not found yet. DNS changes can take up to an hour — try again later.']);
        }
        DB::table('company_domains')->where('id', $d->id)->update(['verified_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => "{$d->domain} is verified."] + $this->domainPayload(DB::table('company_domains')->find($d->id)));
    }

    /** DELETE /branding/domain */
    public function removeDomain(Request $request): JsonResponse
    {
        $owner = $this->domainOwner($this->ctx($request));
        DB::table('company_domains')->where('company_id', $owner)->delete();

        return response()->json(['message' => 'Custom domain removed']);
    }

    /** GET /branding — the signed-in user's company brand, each empty value falling back to the platform brand. */
    public function branding(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $platform = ($p = self::platformOwner()) ? self::brandOf($p) : [];
        $own = self::brandOf($this->owner($ctx));
        $out = [];
        foreach (['title', 'footer', 'logoLight', 'logoDark', 'favicon', 'accent', 'mode'] as $k) {
            $out[$k] = $own[$k] ?? ($platform[$k] ?? null);
        }
        $out['company'] = $ctx->companyId ? DB::table('users')->where('id', $ctx->companyId)->value('name') : null;

        return response()->json($out);
    }

    /** POST /platform/settings/storage/test — writes, reads and deletes a small file with the saved storage settings. */
    public function testStorage(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        \App\Services\StorageConfigService::clearCache();
        $config = \App\Services\StorageConfigService::getStorageConfig();
        $disk = $config['disk'] ?? 'public';
        if ($disk === 'public') {
            $writable = is_writable(storage_path('app'));

            return response()->json(['message' => $writable ? 'Local storage is in use and writable.' : 'Local storage is not writable — check folder permissions on the server.', 'ok' => $writable]);
        }
        $c = $config[$disk === 's3' ? 's3' : 'wasabi'];
        if (empty($c['key']) || empty($c['secret']) || empty($c['bucket'])) {
            throw ValidationException::withMessages(['storage_type' => 'Fill in the access key, secret key and bucket, save, then test again.']);
        }
        try {
            $fs = \Illuminate\Support\Facades\Storage::build(\App\Services\DynamicStorageService::diskConfig($disk, $c, 'private'));
            $name = 'hrms-connection-test-' . now()->format('YmdHis') . '.txt';
            $fs->put($name, 'Connection test from ' . config('app.name'));
            $ok = $fs->get($name) !== null;
            $fs->delete($name);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['storage_type' => 'Connection failed: ' . \Illuminate\Support\Str::limit($e->getMessage(), 300)]);
        }

        return response()->json(['message' => $ok ? "Connected to bucket \"{$c['bucket']}\": a test file was written, read and deleted." : 'The bucket answered but the test file could not be read back.', 'ok' => $ok]);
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
