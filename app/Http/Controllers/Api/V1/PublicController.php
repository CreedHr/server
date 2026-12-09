<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LandingPageCustomPage;
use App\Models\LandingPageSetting;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Public, unauthenticated surface of the old web frontend: landing content, contact form,
 * newsletter, custom pages, translations and the cookie-consent log.
 */
class PublicController extends Controller
{
    /** GET /public/site — everything the marketing site needs in one call. */
    public function site(Request $request): JsonResponse
    {
        $settings = LandingPageSetting::getSettings();

        $plans = Plan::where('is_plan_enable', 'on')
            ->orderBy('price')
            ->get(['id', 'name', 'price', 'yearly_price', 'duration', 'description', 'max_employees', 'max_users', 'storage_limit', 'trial_day', 'enable_chatgpt'])
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'yearlyPrice' => $p->yearly_price !== null ? (float) $p->yearly_price : null,
                'duration' => $p->duration,
                'description' => $p->description,
                'limits' => [
                    'employees' => (int) $p->max_employees,
                    'users' => (int) $p->max_users,
                    'storage' => (float) $p->storage_limit,
                ],
                'trialDays' => (int) $p->trial_day,
                'ai' => $p->enable_chatgpt === 'on',
            ])->values();

        return response()->json([
            'enabled' => (bool) (function_exists('isLandingPageEnabled') ? isLandingPageEnabled() : true),
            'app' => ['name' => config('app.name'), 'saas' => (bool) config('app.is_saas')],
            'settings' => [
                'company_name' => $settings->company_name,
                'contact_email' => $settings->contact_email,
                'contact_phone' => $settings->contact_phone,
                'contact_address' => $settings->contact_address,
                'sections' => $settings->config_sections,
            ],
            'plans' => $plans,
            'pages' => LandingPageCustomPage::active()->ordered()
                ->get(['title', 'slug', 'meta_title', 'meta_description', 'updated_at']),
        ]);
    }

    /** GET /public/pages/{slug} */
    public function page(string $slug): JsonResponse
    {
        $page = LandingPageCustomPage::active()->where('slug', $slug)->first();
        if (! $page) {
            throw new NotFoundHttpException('Page not found.');
        }

        return response()->json([
            'title' => $page->title,
            'slug' => $page->slug,
            'content' => $page->content,
            'meta' => ['title' => $page->meta_title, 'description' => $page->meta_description],
            'updatedAt' => $page->updated_at,
        ]);
    }

    /** POST /public/contact */
    public function contact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'subject' => 'required|string|max:255',
            'message' => 'required|string|max:5000',
        ]);

        DB::table('contacts')->insert($data + ['created_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'Thank you for your message. We will get back to you soon!'], 201);
    }

    /** POST /public/subscribe */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255']);
        $email = strtolower(trim($data['email']));
        // stored for the super admin (Platform Admin → Newsletter subscribers); the same answer either way
        if (\Illuminate\Support\Facades\Schema::hasTable('newsletter_subscribers')
            && ! DB::table('newsletter_subscribers')->where('email', $email)->exists()) {
            DB::table('newsletter_subscribers')->insert(['email' => $email, 'source' => 'landing', 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['message' => 'Thank you for subscribing to our newsletter!'], 202);
    }

    /** GET /public/translations/{locale} */
    public function translations(string $locale): JsonResponse
    {
        if (! preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
            $locale = 'en';
        }
        $path = resource_path("lang/{$locale}.json");
        if (! File::exists($path)) {
            $locale = 'en';
            $path = resource_path('lang/en.json');
        }
        $translations = File::exists($path) ? json_decode((string) File::get($path), true) : [];

        return response()->json([
            'locale' => $locale,
            'direction' => in_array($locale, ['ar', 'he'], true) ? 'rtl' : 'ltr',
            'translations' => $translations ?: new \stdClass(),
        ]);
    }

    /** GET /public/initial-locale */
    public function initialLocale(Request $request): JsonResponse
    {
        $locale = function_exists('getInitialAppLocale') ? getInitialAppLocale() : 'en';

        return response()->json(['locale' => $locale]);
    }

    /** POST /public/cookie-consent */
    public function cookieConsent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'necessary' => 'nullable|boolean',
            'analytics' => 'nullable|boolean',
            'marketing' => 'nullable|boolean',
            'preferences' => 'nullable|boolean',
            'policy_version' => 'nullable|string|max:50',
        ]);

        $file = storage_path('app/cookie-consents.csv');
        $isNew = ! file_exists($file);
        $handle = fopen($file, 'a');
        if ($handle === false) {
            throw new HttpException(500, 'Could not record the consent.');
        }
        if ($isNew) {
            fputcsv($handle, ['necessary', 'analytics', 'marketing', 'preferences', 'policy_version', 'ip', 'user_agent', 'created_at']);
        }
        fputcsv($handle, [
            (int) ($data['necessary'] ?? true), (int) ($data['analytics'] ?? false),
            (int) ($data['marketing'] ?? false), (int) ($data['preferences'] ?? false),
            $data['policy_version'] ?? null, $request->ip(),
            substr((string) $request->userAgent(), 0, 255), now()->toIso8601String(),
        ]);
        fclose($handle);

        return response()->json(['ok' => true]);
    }

    /** GET /public/cookie-consent/download — super admin only (the export contains visitor data). */
    public function cookieDownload(Request $request)
    {
        $ctx = new \App\Api\ApiContext($request->user());
        if (! $ctx->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
        $file = storage_path('app/cookie-consents.csv');
        if (! file_exists($file)) {
            throw new NotFoundHttpException('No cookie consent data found.');
        }

        return response()->download($file, 'cookie-consents-' . date('Y-m-d') . '.csv');
    }
}
