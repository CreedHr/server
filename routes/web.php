<?php

use Illuminate\Support\Facades\Route;

/*
| The server is API-only since 2026-11-15. The Inertia/SSR frontend (resources/js) and its
| ~1,200 lines of web routes were removed; the React SPA in ../client talks to /api/v1.
| Backups: storage/claude-backups/ssr-frontend/ (routes/web.php, auth.php, settings.php, resources/js…).
*/

Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'api' => url('/api/v1'),
    'frontend' => env('FRONTEND_URL'),
]));

// Anything else that isn't the API: send browsers to the SPA when configured.
Route::fallback(function () {
    if ($frontend = env('FRONTEND_URL')) {
        return redirect()->away(rtrim($frontend, '/') . '/' . ltrim(request()->path(), '/'));
    }

    return response()->json(['message' => 'Not found. This server only serves the JSON API under /api/v1.'], 404);
});
