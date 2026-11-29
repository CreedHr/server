<?php

namespace Modules\Recruitment\Interfaces;

use Modules\Recruitment\Models\CandidateProfile;

interface CandidateProfileRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function findByEmail(string $email): ?CandidateProfile;

    public function findByDuplicateHash(string $hash): ?CandidateProfile;

    public function buildDuplicateHash(array $data): string;
}
