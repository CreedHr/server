<?php

namespace Modules\Recruitment\Interfaces;

interface CollegeRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function generateCode(): string;
}
