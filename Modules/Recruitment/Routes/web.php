<?php

use Illuminate\Support\Facades\Route;
use Modules\Recruitment\Controllers\Web\CampusDriveController;
use Modules\Recruitment\Controllers\Web\CareerPortalController;
use Modules\Recruitment\Controllers\Web\CollegeController;
use Modules\Recruitment\Controllers\Web\HiringPipelineController;
use Modules\Recruitment\Controllers\Web\InterviewController;
use Modules\Recruitment\Controllers\Web\JobRequisitionController;
use Modules\Recruitment\Controllers\Web\OfferController;
use Modules\Recruitment\Controllers\Web\RecruitmentAnalyticsController;
use Modules\Recruitment\Controllers\Web\RecruitmentApplicationController;
use Modules\Recruitment\Controllers\Web\RecruitmentVendorController;
use Modules\Recruitment\Models\CampusDrive;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\College;
use Modules\Recruitment\Models\HiringPipeline;
use Modules\Recruitment\Models\PipelineStage;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Models\RecruitmentVendor;

Route::model('application', RecruitmentApplication::class);
Route::model('candidateProfile', CandidateProfile::class);
Route::model('pipeline', HiringPipeline::class);
Route::model('vendor', RecruitmentVendor::class);
Route::model('stage', PipelineStage::class);
Route::model('college', College::class);
Route::model('drive', CampusDrive::class);

// -------------------------------------------------------------------------
// Enterprise ATS — additional web routes (existing CRUD routes unchanged)
// -------------------------------------------------------------------------

Route::prefix('hr/recruitment')->name('hr.recruitment.')->group(function () {

    // Requisition approval workflow
    Route::middleware('recruitment.permission:recruitment.edit')->group(function () {
        Route::post('job-requisitions/{jobRequisition}/submit', [JobRequisitionController::class, 'submit'])
            ->name('job-requisitions.submit');
        Route::post('job-requisitions/{jobRequisition}/reopen', [JobRequisitionController::class, 'reopen'])
            ->name('job-requisitions.reopen');
    });

    Route::middleware('recruitment.permission:recruitment.edit')->group(function () {
        Route::post('job-requisitions/{jobRequisition}/approvals', [JobRequisitionController::class, 'processApproval'])
            ->name('job-requisitions.process-approval');
    });

    // Applications & pipeline
    Route::middleware('recruitment.permission:recruitment.view')->group(function () {
        Route::get('applications', [RecruitmentApplicationController::class, 'index'])
            ->name('applications.index');
        Route::get('applications/{application}', [RecruitmentApplicationController::class, 'show'])
            ->name('applications.show');
        Route::get('pipelines/{pipelineId}/kanban', [RecruitmentApplicationController::class, 'kanban'])
            ->name('applications.kanban');
    });

    Route::middleware('recruitment.permission:recruitment.create')->group(function () {
        Route::post('applications', [RecruitmentApplicationController::class, 'store'])
            ->name('applications.store');
    });

    Route::middleware('recruitment.permission:recruitment.manage_pipeline')->group(function () {
        Route::put('applications/{application}/stage', [RecruitmentApplicationController::class, 'moveStage'])
            ->name('applications.move-stage');
        Route::post('applications/{application}/reject', [RecruitmentApplicationController::class, 'reject'])
            ->name('applications.reject');
    });

    // Hiring pipelines
    Route::middleware('recruitment.permission:recruitment.manage_pipeline')->group(function () {
        Route::get('pipelines', [HiringPipelineController::class, 'index'])->name('pipelines.index');
        Route::post('pipelines', [HiringPipelineController::class, 'store'])->name('pipelines.store');
        Route::post('pipelines/default', [HiringPipelineController::class, 'createDefault'])->name('pipelines.create-default');
        Route::get('pipelines/{pipeline}', [HiringPipelineController::class, 'show'])->name('pipelines.show');
        Route::post('pipelines/{pipeline}/stages', [HiringPipelineController::class, 'addStage'])->name('pipelines.stages.store');
        Route::put('pipelines/{pipeline}/stages/reorder', [HiringPipelineController::class, 'reorderStages'])->name('pipelines.stages.reorder');
        Route::delete('pipelines/{pipeline}/stages/{stage}', [HiringPipelineController::class, 'destroyStage'])->name('pipelines.stages.destroy');
    });

    // Interview calendar & reschedule
    Route::middleware('recruitment.permission:recruitment.schedule_interview')->group(function () {
        Route::get('interviews/calendar', [InterviewController::class, 'calendar'])->name('interviews.calendar');
        Route::post('interviews/{interview}/reschedule', [InterviewController::class, 'reschedule'])->name('interviews.reschedule');
    });

    // Offer approval workflow
    Route::middleware('recruitment.permission:recruitment.manage_offer')->group(function () {
        Route::post('offers/{offer}/submit', [OfferController::class, 'submit'])->name('offers.submit');
        Route::post('offers/{offer}/approvals', [OfferController::class, 'processApproval'])->name('offers.process-approval');
        Route::post('offers/{offer}/release', [OfferController::class, 'release'])->name('offers.release');
    });

    // Vendors
    Route::middleware('recruitment.permission:recruitment.vendor_management')->group(function () {
        Route::get('vendors', [RecruitmentVendorController::class, 'index'])->name('vendors.index');
        Route::post('vendors', [RecruitmentVendorController::class, 'store'])->name('vendors.store');
        Route::put('vendors/{vendor}', [RecruitmentVendorController::class, 'update'])->name('vendors.update');
        Route::delete('vendors/{vendor}', [RecruitmentVendorController::class, 'destroy'])->name('vendors.destroy');
    });

    // Analytics dashboard
    Route::middleware('recruitment.permission:recruitment.analytics')->group(function () {
        Route::get('analytics', [RecruitmentAnalyticsController::class, 'dashboard'])->name('analytics.dashboard');
    });

    // Campus hiring — colleges
    Route::middleware('recruitment.permission:recruitment.manage_campus')->group(function () {
        Route::get('colleges', [CollegeController::class, 'index'])->name('colleges.index');
        Route::post('colleges', [CollegeController::class, 'store'])->name('colleges.store');
        Route::put('colleges/{college}', [CollegeController::class, 'update'])->name('colleges.update');
        Route::delete('colleges/{college}', [CollegeController::class, 'destroy'])->name('colleges.destroy');

        // Campus hiring — drives
        Route::get('campus-drives', [CampusDriveController::class, 'index'])->name('campus-drives.index');
        Route::get('campus-analytics', [CampusDriveController::class, 'analytics'])->name('campus-drives.analytics');
        Route::get('campus-drives/{drive}/kanban', [CampusDriveController::class, 'kanban'])->name('campus-drives.kanban');
        Route::get('campus-drives/{drive}/interviews', [CampusDriveController::class, 'interviews'])->name('campus-drives.interviews');
        Route::post('campus-drives/{drive}/interviews', [CampusDriveController::class, 'scheduleInterview'])->name('campus-drives.interviews.schedule');
        Route::post('campus-drives/{drive}/interviews/{interview}/status', [CampusDriveController::class, 'updateInterviewStatus'])->name('campus-drives.interviews.status');
        Route::get('campus-drives/{drive}/offers', [CampusDriveController::class, 'offers'])->name('campus-drives.offers');
        Route::post('campus-drives/{drive}/offers', [CampusDriveController::class, 'storeOffer'])->name('campus-drives.offers.store');
        Route::post('campus-drives/{drive}/offers/{offer}/status', [CampusDriveController::class, 'updateOfferStatus'])->name('campus-drives.offers.status');
        Route::post('campus-drives/{drive}/convert', [CampusDriveController::class, 'convertToEmployee'])
            ->middleware('recruitment.permission:recruitment.convert_employee')
            ->name('campus-drives.convert');
        Route::get('campus-drives/{drive}', [CampusDriveController::class, 'show'])->name('campus-drives.show');
        Route::post('campus-drives', [CampusDriveController::class, 'store'])->name('campus-drives.store');
        Route::put('campus-drives/{drive}', [CampusDriveController::class, 'update'])->name('campus-drives.update');
        Route::post('campus-drives/{drive}/status', [CampusDriveController::class, 'changeStatus'])->name('campus-drives.status');
        Route::post('campus-drives/{drive}/regenerate-token', [CampusDriveController::class, 'regenerateToken'])->name('campus-drives.regenerate-token');
        Route::delete('campus-drives/{drive}', [CampusDriveController::class, 'destroy'])->name('campus-drives.destroy');
    });
});
