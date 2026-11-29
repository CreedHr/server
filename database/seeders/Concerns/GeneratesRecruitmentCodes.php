<?php

namespace Database\Seeders\Concerns;

use App\Models\JobPosting;
use App\Models\JobRequisition;

trait GeneratesRecruitmentCodes
{
    protected function nextRequisitionCode(int $companyId): string
    {
        $count = JobRequisition::query()
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhere('created_by', $companyId);
            })
            ->count() + 1;

        return $this->formatRequisitionCode($companyId, $count);
    }

    protected function formatRequisitionCode(int $companyId, int $sequence): string
    {
        return 'REQ-'.$companyId.'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    protected function nextJobPostingCode(int $companyId): string
    {
        $count = JobPosting::query()
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhere('created_by', $companyId);
            })
            ->count() + 1;

        return $this->formatJobPostingCode($companyId, $count);
    }

    protected function formatJobPostingCode(int $companyId, int $sequence): string
    {
        return 'JOB-'.$companyId.'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    protected function maxRequisitionSequence(int $companyId): int
    {
        $max = 0;
        $prefix = 'REQ-'.$companyId.'-';

        JobRequisition::query()
            ->where('created_by', $companyId)
            ->where('requisition_code', 'like', $prefix.'%')
            ->pluck('requisition_code')
            ->each(function (string $code) use (&$max, $prefix) {
                $sequence = (int) substr($code, strlen($prefix));
                $max = max($max, $sequence);
            });

        return $max;
    }

    protected function maxJobPostingSequence(int $companyId): int
    {
        $max = 0;
        $prefix = 'JOB-'.$companyId.'-';

        JobPosting::query()
            ->where('created_by', $companyId)
            ->where('job_code', 'like', $prefix.'%')
            ->pluck('job_code')
            ->each(function (string $code) use (&$max, $prefix) {
                $sequence = (int) substr($code, strlen($prefix));
                $max = max($max, $sequence);
            });

        return $max;
    }

    /**
     * Convert legacy REQ-2026-* / JOB-2026-* codes to REQ-{companyId}-* / JOB-{companyId}-*.
     */
    protected function normalizeLegacyRecruitmentCodes(int $companyId): void
    {
        $reqSequence = $this->maxRequisitionSequence($companyId);

        JobRequisition::query()
            ->where('created_by', $companyId)
            ->where('requisition_code', 'like', 'REQ-20%')
            ->orderBy('id')
            ->each(function (JobRequisition $requisition) use ($companyId, &$reqSequence) {
                if (str_starts_with($requisition->requisition_code, 'REQ-'.$companyId.'-')) {
                    return;
                }

                do {
                    $reqSequence++;
                    $code = $this->formatRequisitionCode($companyId, $reqSequence);
                } while (JobRequisition::where('requisition_code', $code)->exists());

                $requisition->update([
                    'requisition_code' => $code,
                    'company_id' => $requisition->company_id ?? $companyId,
                ]);
            });

        $jobSequence = $this->maxJobPostingSequence($companyId);

        JobPosting::query()
            ->where('created_by', $companyId)
            ->where('job_code', 'like', 'JOB-20%')
            ->orderBy('id')
            ->each(function (JobPosting $posting) use ($companyId, &$jobSequence) {
                if (str_starts_with($posting->job_code, 'JOB-'.$companyId.'-')) {
                    return;
                }

                do {
                    $jobSequence++;
                    $code = $this->formatJobPostingCode($companyId, $jobSequence);
                } while (JobPosting::where('job_code', $code)->exists());

                $posting->update([
                    'job_code' => $code,
                    'company_id' => $posting->company_id ?? $companyId,
                ]);
            });
    }
}
