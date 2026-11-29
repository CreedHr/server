<?php

namespace Modules\Recruitment\Services;

use Illuminate\Support\Facades\DB;
use Modules\Recruitment\Helpers\RecruitmentActivityLogger;
use Modules\Recruitment\Interfaces\CandidateProfileRepositoryInterface;
use Modules\Recruitment\Models\CandidateNote;
use Modules\Recruitment\Models\CandidateProfile;
use Modules\Recruitment\Models\CandidateTag;
use Modules\Recruitment\Models\CandidateTagAssignment;

class CandidateProfileService
{
    public function __construct(
        protected CandidateProfileRepositoryInterface $profiles
    ) {}

    public function create(array $data): CandidateProfile
    {
        return DB::transaction(function () use ($data) {
            $data['duplicate_hash'] = $this->profiles->buildDuplicateHash($data);

            $existing = $this->profiles->findByDuplicateHash($data['duplicate_hash']);
            if ($existing) {
                $data['duplicate_hash'] = $data['duplicate_hash'].'-'.time();
            }

            $profile = $this->profiles->create($data);

            RecruitmentActivityLogger::log($profile, 'candidate.created', 'Candidate profile created');

            return $profile;
        });
    }

    public function update(CandidateProfile $profile, array $data): CandidateProfile
    {
        if (isset($data['email']) || isset($data['first_name']) || isset($data['phone'])) {
            $data['duplicate_hash'] = $this->profiles->buildDuplicateHash(array_merge($profile->toArray(), $data));
        }

        $updated = $this->profiles->update($profile, $data);
        RecruitmentActivityLogger::audit($updated, 'updated', null, $data);

        return $updated;
    }

    public function addNote(CandidateProfile $profile, string $note, bool $isPrivate = false, ?int $applicationId = null): CandidateNote
    {
        $candidateNote = CandidateNote::create([
            'company_id' => $profile->company_id,
            'candidate_profile_id' => $profile->id,
            'application_id' => $applicationId,
            'note' => $note,
            'is_private' => $isPrivate,
            'created_by' => creatorId(),
        ]);

        RecruitmentActivityLogger::log($profile, 'candidate.note_added', 'Note added');

        return $candidateNote;
    }

    public function syncTags(CandidateProfile $profile, array $tagIds): CandidateProfile
    {
        DB::transaction(function () use ($profile, $tagIds) {
            CandidateTagAssignment::query()
                ->where('candidate_profile_id', $profile->id)
                ->whereNotIn('tag_id', $tagIds)
                ->delete();

            foreach ($tagIds as $tagId) {
                CandidateTagAssignment::firstOrCreate([
                    'candidate_profile_id' => $profile->id,
                    'tag_id' => $tagId,
                ], [
                    'company_id' => $profile->company_id,
                    'created_by' => creatorId(),
                ]);
            }
        });

        return $profile->fresh('tags');
    }

    public function findDuplicates(CandidateProfile $profile): \Illuminate\Database\Eloquent\Collection
    {
        $hash = $this->profiles->buildDuplicateHash([
            'email' => $profile->email,
            'first_name' => $profile->first_name,
            'last_name' => $profile->last_name,
            'phone' => $profile->phone,
        ]);

        return CandidateProfile::query()
            ->forTenant()
            ->where('duplicate_hash', 'ilike', substr($hash, 0, 16).'%')
            ->where('id', '!=', $profile->id)
            ->limit(10)
            ->get();
    }

    public function createTag(string $name, ?string $color = null): CandidateTag
    {
        return CandidateTag::create([
            'company_id' => companyId(),
            'name' => $name,
            'color' => $color,
            'created_by' => creatorId(),
        ]);
    }
}
