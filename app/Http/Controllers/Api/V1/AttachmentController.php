<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\ModuleEngine;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Authenticated attachment downloads for modules whose files used to be served by web routes
 * (award certificate/photo, promotion letter, HR document, announcement attachment, …).
 *
 *   GET /attachments/{module}/{id}/{field}
 *
 * The module key is the SPA module key, so the same tenant scope and read permission as the
 * module list apply. Only the columns in ALLOWED can be streamed.
 */
class AttachmentController extends Controller
{
    /** module key => [table, field => column] */
    private const ALLOWED = [
        'awards' => ['awards' => ['certificate' => 'certificate', 'photo' => 'photo']],
        'promotions' => ['promotions' => ['document' => 'document']],
        'resignations' => ['resignations' => ['document' => 'documents']],
        'terminations' => ['terminations' => ['document' => 'documents']],
        'warnings' => ['warnings' => ['document' => 'documents']],
        'travel' => ['trips' => ['document' => 'documents']],
        'complaints' => ['complaints' => ['document' => 'documents']],
        'transfers' => ['employee_transfers' => ['document' => 'documents']],
        'assets' => ['assets' => ['document' => 'documents', 'image' => 'images']],
        'trainingPrograms' => ['training_programs' => ['materials' => 'materials']],
        'announcements' => ['announcements' => ['attachment' => 'attachments']],
        'documents' => ['hr_documents' => ['file' => 'file_path']],
    ];

    public function download(Request $request, string $module, int $id, string $field)
    {
        $ctx = new ApiContext($request->user());
        $engine = ModuleEngine::make($ctx, $module);
        $engine->authorize('read');

        $spec = self::ALLOWED[$module] ?? null;
        if (! $spec) {
            throw new NotFoundHttpException('This module has no downloadable files.');
        }
        [$table, $columns] = [array_key_first($spec), $spec[array_key_first($spec)]];
        if (! isset($columns[$field])) {
            throw new NotFoundHttpException('Unknown attachment.');
        }

        $row = $engine->baseQuery()->where('t.id', $id)->first();
        if (! $row) {
            throw new NotFoundHttpException('Record not found.');
        }

        $value = $row->{$columns[$field]} ?? null;
        if (! $value) {
            throw new NotFoundHttpException('No file is attached to this record.');
        }

        if ($table === 'hr_documents' && \Illuminate\Support\Facades\Schema::hasColumn($table, 'download_count')) {
            DB::table($table)->where('id', $id)->increment('download_count');
        }

        if (filter_var($value, FILTER_VALIDATE_URL)) {
            return redirect()->away($value);
        }

        $file = $this->resolve((string) $value);
        if (! $file) {
            throw new NotFoundHttpException('The attached file is missing from storage.');
        }

        return response()->download($file);
    }

    private function resolve(string $value): ?string
    {
        $value = ltrim(str_replace('\\', '/', $value), '/');
        $candidates = array_filter([
            function_exists('getStorageFilePath') ? getStorageFilePath($value) : null,
            storage_path('app/public/' . $value),
            storage_path('app/' . $value),
            public_path('storage/' . $value),
        ]);

        $roots = array_filter([storage_path(), public_path()]);

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if (! $real || ! is_file($real)) {
                continue;
            }
            foreach ($roots as $root) {
                $rootReal = realpath($root);
                if ($rootReal && str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        }

        return null;
    }
}
