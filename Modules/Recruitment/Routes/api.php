<?php

use Illuminate\Support\Facades\Route;
use Modules\Recruitment\Controllers\Api\RecruitmentAnalyticsController;
use Modules\Recruitment\Controllers\Api\CandidateController;
use Modules\Recruitment\Controllers\Api\InterviewController;
use Modules\Recruitment\Controllers\Api\JobPostingController;
use Modules\Recruitment\Controllers\Api\JobRequisitionController;
use Modules\Recruitment\Controllers\Api\OfferController;
use Modules\Recruitment\Controllers\Api\PipelineController;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\RecruitmentApplication;

Route::model('application', RecruitmentApplication::class);
Route::model('candidateProfile', CandidateProfile::class);

// Included from routes/api.php (v1 group), so the URL is /api/v1/recruitment/...
Route::prefix('recruitment')->name('api.recruitment.')->group(function () {

    Route::middleware('recruitment.permission:recruitment.view')->group(function () {
        Route::get('requisitions', [JobRequisitionController::class, 'index'])->name('requisitions.index');
        Route::get('requisitions/{jobRequisition}', [JobRequisitionController::class, 'show'])->name('requisitions.show');
        Route::get('jobs', [JobPostingController::class, 'index'])->name('jobs.index');
        Route::get('jobs/{jobPosting}', [JobPostingController::class, 'show'])->name('jobs.show');
        Route::get('candidates', [CandidateController::class, 'index'])->name('candidates.index');
        Route::get('candidates/{candidateProfile}', [CandidateController::class, 'show'])->name('candidates.show');
        Route::get('applications', [CandidateController::class, 'applications'])->name('applications.index');
        Route::get('applications/{application}', [CandidateController::class, 'showApplication'])->name('applications.show');
        Route::get('pipelines', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::get('pipelines/{pipeline}', [PipelineController::class, 'show'])->name('pipelines.show');
        Route::get('pipelines/{pipelineId}/kanban', [CandidateController::class, 'kanban'])->name('pipelines.kanban');
        Route::get('interviews', [InterviewController::class, 'index'])->name('interviews.index');
        Route::get('interviews/calendar', [InterviewController::class, 'calendar'])->name('interviews.calendar');
        Route::get('interviews/{interview}', [InterviewController::class, 'show'])->name('interviews.show');
        Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
        Route::get('offers/{offer}', [OfferController::class, 'show'])->name('offers.show');
    });

    Route::middleware('recruitment.permission:recruitment.analytics')->group(function () {
        Route::get('analytics', [RecruitmentAnalyticsController::class, 'index'])->name('analytics.index');
    });

    Route::middleware('recruitment.permission:recruitment.create')->group(function () {
        Route::post('requisitions', [JobRequisitionController::class, 'store'])->name('requisitions.store');
        Route::post('jobs', [JobPostingController::class, 'store'])->name('jobs.store');
        Route::post('candidates', [CandidateController::class, 'store'])->name('candidates.store');
        Route::post('interviews', [InterviewController::class, 'store'])->name('interviews.store');
        Route::post('offers', [OfferController::class, 'store'])->name('offers.store');
    });

    Route::middleware('recruitment.permission:recruitment.edit')->group(function () {
        Route::put('requisitions/{jobRequisition}', [JobRequisitionController::class, 'update'])->name('requisitions.update');
        Route::delete('requisitions/{jobRequisition}', [JobRequisitionController::class, 'destroy'])->name('requisitions.destroy');
        Route::post('requisitions/{jobRequisition}/submit', [JobRequisitionController::class, 'submit'])->name('requisitions.submit');
        Route::post('requisitions/{jobRequisition}/approvals', [JobRequisitionController::class, 'processApproval'])->name('requisitions.process-approval');
        Route::put('jobs/{jobPosting}', [JobPostingController::class, 'update'])->name('jobs.update');
        Route::delete('jobs/{jobPosting}', [JobPostingController::class, 'destroy'])->name('jobs.destroy');
        Route::post('jobs/{jobPosting}/publish', [JobPostingController::class, 'publish'])->name('jobs.publish');
        Route::put('applications/{application}/stage', [CandidateController::class, 'moveStage'])->name('applications.move-stage');
    });

    Route::middleware('recruitment.permission:recruitment.manage_offer')->group(function () {
        Route::post('offers/{offer}/submit', [OfferController::class, 'submit'])->name('offers.submit');
        Route::post('offers/{offer}/approvals', [OfferController::class, 'processApproval'])->name('offers.process-approval');
        Route::post('offers/{offer}/release', [OfferController::class, 'release'])->name('offers.release');
    });
});
