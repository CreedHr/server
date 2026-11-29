<?php

namespace Modules\Recruitment\Interfaces;

use Modules\Recruitment\Models\JobPosting;

interface JobPostingRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function generateCode(): string;

    public function generateSlug(string $title): string;

    public function syncSkills(JobPosting $posting, array $skills): void;

    public function incrementViews(JobPosting $posting): void;

    public function getPublishedForPortal(array $filters = [], int $perPage = 15);
}
