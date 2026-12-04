<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Language list and translation editing (formerly LanguageController).
 * Super admin only: these files are shared by every tenant.
 */
class PlatformLanguagesController extends Controller
{
    private function authorize(Request $request): void
    {
        if (! (new ApiContext($request->user()))->isSuperAdmin()) {
            throw new HttpException(403, 'Super admin only.');
        }
    }

    /** GET /platform/languages */
    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);
        $languages = $this->languages();

        return response()->json([
            'languages' => collect($languages)->map(fn ($l) => [
                'code' => $l['code'] ?? null,
                'name' => $l['name'] ?? ($l['code'] ?? ''),
                'countryCode' => $l['countryCode'] ?? null,
                'fileExists' => File::exists($this->path($l['code'] ?? '')),
            ])->values(),
        ]);
    }

    /** GET /platform/languages/{locale} */
    public function show(Request $request, string $locale): JsonResponse
    {
        $this->authorize($request);
        $path = $this->resolve($locale);
        $translations = json_decode((string) File::get($path), true) ?: [];

        return response()->json([
            'locale' => $locale,
            'direction' => in_array($locale, ['ar', 'he'], true) ? 'rtl' : 'ltr',
            'translations' => $translations ?: new \stdClass(),
        ]);
    }

    /** PUT /platform/languages/{locale} — { translations: { "key": "value", … } } */
    public function save(Request $request, string $locale): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'translations' => 'required|array|min:1',
            'translations.*' => 'nullable|string|max:5000',
        ]);
        $path = $this->resolve($locale);

        $json = json_encode($data['translations'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw ValidationException::withMessages(['translations' => 'The translations could not be encoded.']);
        }
        if (! File::put($path, $json)) {
            throw new HttpException(500, 'Could not write the language file (check permissions).');
        }

        return response()->json(['message' => "{$locale} translations saved.", 'keys' => count($data['translations'])]);
    }

    private function languages(): array
    {
        $path = resource_path('lang/language.json');

        return File::exists($path) ? (json_decode((string) File::get($path), true) ?: []) : [];
    }

    private function path(string $locale): string
    {
        return resource_path("lang/{$locale}.json");
    }

    private function resolve(string $locale): string
    {
        $codes = collect($this->languages())->pluck('code')->filter()->all();
        if (! in_array($locale, $codes, true) || ! preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
            throw new NotFoundHttpException('Unknown language.');
        }
        $path = $this->path($locale);
        if (! File::exists($path)) {
            throw new NotFoundHttpException("No translation file for {$locale}.");
        }

        return $path;
    }
}
