<?php

namespace Modules\Recruitment\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Recruitment\Interfaces\CandidateProfileRepositoryInterface;
use Modules\Recruitment\Models\CandidateProfile;

class CandidateProfileRepository extends BaseRecruitmentRepository implements CandidateProfileRepositoryInterface
{
    protected function model(): string
    {
        return CandidateProfile::class;
    }

    public function getWithRelations(array $filters = [], int $perPage = 15)
    {
        return $this->paginate($filters, $perPage, [
            'tags',
            'documents',
            'notes.creator',
            'applications.jobPosting',
        ]);
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $q) use ($search) {
            $q->where('first_name', 'ilike', "%{$search}%")
                ->orWhere('last_name', 'ilike', "%{$search}%")
                ->orWhere('email', 'ilike', "%{$search}%")
                ->orWhere('phone', 'ilike', "%{$search}%");
        });
    }

    public function findByEmail(string $email): ?CandidateProfile
    {
        return $this->query()->where('email', $email)->first();
    }

    public function findByDuplicateHash(string $hash): ?CandidateProfile
    {
        return $this->query()->where('duplicate_hash', $hash)->first();
    }

    public function buildDuplicateHash(array $data): string
    {
        $normalized = strtolower(trim($data['email'] ?? ''));

        if ($normalized !== '') {
            return hash('sha256', $normalized);
        }

        return hash('sha256', strtolower(trim($data['first_name'] ?? '').'|'.trim($data['last_name'] ?? '').'|'.trim($data['phone'] ?? '')));
    }
}
