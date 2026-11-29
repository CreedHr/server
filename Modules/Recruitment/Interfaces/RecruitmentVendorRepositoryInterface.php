<?php

namespace Modules\Recruitment\Interfaces;

interface RecruitmentVendorRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getActive(array $filters = [], int $perPage = 15);
}
