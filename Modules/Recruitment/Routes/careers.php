<?php

use Illuminate\Support\Facades\Route;
use Modules\Recruitment\Controllers\Web\CareerPortalController;
use Modules\Recruitment\Controllers\Web\PublicCampusDriveController;

Route::prefix('careers')->name('careers.')->group(function () {
    Route::get('/', [CareerPortalController::class, 'index'])->name('index');
    Route::get('/track', [CareerPortalController::class, 'track'])->name('track');
    Route::get('/jobs/{slug}', [CareerPortalController::class, 'show'])->name('jobs.show');
    Route::post('/jobs/{jobPosting}/apply', [CareerPortalController::class, 'apply'])->name('jobs.apply');
});

// Public campus hiring application form (no login required).
Route::prefix('campus')->name('campus.')->group(function () {
    Route::get('/apply/{token}', [PublicCampusDriveController::class, 'show'])->name('apply.show');
    Route::post('/apply/{token}', [PublicCampusDriveController::class, 'apply'])->name('apply.submit');
    Route::get('/apply/{token}/success', [PublicCampusDriveController::class, 'success'])->name('apply.success');
});
