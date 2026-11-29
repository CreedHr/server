<?php

namespace Modules\Recruitment\Interfaces;

use Modules\Recruitment\Models\CampusDrive;

interface CampusDriveRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function generateCode(): string;

    public function kanbanForDrive(CampusDrive $drive): array;
}
