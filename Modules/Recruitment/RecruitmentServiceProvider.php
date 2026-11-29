<?php

namespace Modules\Recruitment;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\Recruitment\Console\SendInterviewRemindersCommand;
use Modules\Recruitment\Events\ApplicationRejected;
use Modules\Recruitment\Events\ApplicationStageChanged;
use Modules\Recruitment\Events\ApplicationSubmitted;
use Modules\Recruitment\Events\InterviewRescheduled;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Events\OfferReleased;
use Modules\Recruitment\Events\OfferResponseRecorded;
use Modules\Recruitment\Events\OfferSubmitted;
use Modules\Recruitment\Events\RequisitionApproved;
use Modules\Recruitment\Events\RequisitionRejected;
use Modules\Recruitment\Events\RequisitionSubmitted;
use Modules\Recruitment\Listeners\SendApplicationNotifications;
use Modules\Recruitment\Listeners\SendInterviewNotifications;
use Modules\Recruitment\Listeners\SendOfferNotifications;
use Modules\Recruitment\Listeners\SendRequisitionNotifications;
use Modules\Recruitment\Models\JobRequisition;
use Modules\Recruitment\Models\RecruitmentApplication;
use Modules\Recruitment\Policies\JobRequisitionPolicy;
use Modules\Recruitment\Policies\RecruitmentApplicationPolicy;
use Modules\Recruitment\Interfaces\CampusDriveRepositoryInterface;
use Modules\Recruitment\Interfaces\CandidateProfileRepositoryInterface;
use Modules\Recruitment\Interfaces\CollegeRepositoryInterface;
use Modules\Recruitment\Interfaces\HiringPipelineRepositoryInterface;
use Modules\Recruitment\Interfaces\InterviewRepositoryInterface;
use Modules\Recruitment\Interfaces\JobPostingRepositoryInterface;
use Modules\Recruitment\Interfaces\JobRequisitionRepositoryInterface;
use Modules\Recruitment\Interfaces\OfferRepositoryInterface;
use Modules\Recruitment\Interfaces\RecruitmentApplicationRepositoryInterface;
use Modules\Recruitment\Interfaces\RecruitmentVendorRepositoryInterface;
use Modules\Recruitment\Repositories\CampusDriveRepository;
use Modules\Recruitment\Repositories\CandidateProfileRepository;
use Modules\Recruitment\Repositories\CollegeRepository;
use Modules\Recruitment\Repositories\HiringPipelineRepository;
use Modules\Recruitment\Repositories\InterviewRepository;
use Modules\Recruitment\Repositories\JobPostingRepository;
use Modules\Recruitment\Repositories\JobRequisitionRepository;
use Modules\Recruitment\Repositories\OfferRepository;
use Modules\Recruitment\Repositories\RecruitmentApplicationRepository;
use Modules\Recruitment\Repositories\RecruitmentVendorRepository;
use Modules\Recruitment\Services\CampusHiringService;
use Modules\Recruitment\Services\CandidateProfileService;
use Modules\Recruitment\Services\HiringPipelineService;
use Modules\Recruitment\Services\InterviewService;
use Modules\Recruitment\Services\JobPostingService;
use Modules\Recruitment\Services\JobRequisitionService;
use Modules\Recruitment\Services\OfferService;
use Modules\Recruitment\Services\RecruitmentAnalyticsService;
use Modules\Recruitment\Services\RecruitmentApplicationService;
use Modules\Recruitment\Services\RecruitmentNotificationService;

class RecruitmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerRepositories();
        $this->registerServices();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->registerPolicies();
        $this->registerEvents();

        if ($this->app->runningInConsole()) {
            $this->commands([
                SendInterviewRemindersCommand::class,
            ]);
        }
    }

    protected function registerEvents(): void
    {
        $applications = SendApplicationNotifications::class;
        Event::listen(ApplicationSubmitted::class, [$applications, 'handleSubmitted']);
        Event::listen(ApplicationStageChanged::class, [$applications, 'handleStageChanged']);
        Event::listen(ApplicationRejected::class, [$applications, 'handleRejected']);

        $requisitions = SendRequisitionNotifications::class;
        Event::listen(RequisitionSubmitted::class, [$requisitions, 'handleSubmitted']);
        Event::listen(RequisitionApproved::class, [$requisitions, 'handleApproved']);
        Event::listen(RequisitionRejected::class, [$requisitions, 'handleRejected']);

        $interviews = SendInterviewNotifications::class;
        Event::listen(InterviewScheduled::class, [$interviews, 'handleScheduled']);
        Event::listen(InterviewRescheduled::class, [$interviews, 'handleRescheduled']);

        $offers = SendOfferNotifications::class;
        Event::listen(OfferSubmitted::class, [$offers, 'handleSubmitted']);
        Event::listen(OfferReleased::class, [$offers, 'handleReleased']);
        Event::listen(OfferResponseRecorded::class, [$offers, 'handleResponse']);
    }

    protected function registerPolicies(): void
    {
        Gate::policy(JobRequisition::class, JobRequisitionPolicy::class);
        Gate::policy(RecruitmentApplication::class, RecruitmentApplicationPolicy::class);
    }

    protected function registerRepositories(): void
    {
        $repositories = [
            JobRequisitionRepositoryInterface::class => JobRequisitionRepository::class,
            JobPostingRepositoryInterface::class => JobPostingRepository::class,
            CandidateProfileRepositoryInterface::class => CandidateProfileRepository::class,
            RecruitmentApplicationRepositoryInterface::class => RecruitmentApplicationRepository::class,
            HiringPipelineRepositoryInterface::class => HiringPipelineRepository::class,
            InterviewRepositoryInterface::class => InterviewRepository::class,
            OfferRepositoryInterface::class => OfferRepository::class,
            RecruitmentVendorRepositoryInterface::class => RecruitmentVendorRepository::class,
            CollegeRepositoryInterface::class => CollegeRepository::class,
            CampusDriveRepositoryInterface::class => CampusDriveRepository::class,
        ];

        foreach ($repositories as $interface => $implementation) {
            $this->app->bind($interface, $implementation);
        }
    }

    protected function registerServices(): void
    {
        $services = [
            JobRequisitionService::class,
            JobPostingService::class,
            CandidateProfileService::class,
            RecruitmentApplicationService::class,
            HiringPipelineService::class,
            InterviewService::class,
            OfferService::class,
            RecruitmentAnalyticsService::class,
            RecruitmentNotificationService::class,
            CampusHiringService::class,
        ];

        foreach ($services as $service) {
            $this->app->singleton($service);
        }
    }
}
