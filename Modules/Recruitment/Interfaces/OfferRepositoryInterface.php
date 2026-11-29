<?php

namespace Modules\Recruitment\Interfaces;

interface OfferRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function getPendingApprovals(): \Illuminate\Database\Eloquent\Collection;

    public function getPendingRelease(): \Illuminate\Database\Eloquent\Collection;
}
