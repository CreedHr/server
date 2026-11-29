<?php

namespace Modules\Recruitment\Interfaces;

interface InterviewRepositoryInterface extends RecruitmentRepositoryInterface
{
    public function getWithRelations(array $filters = [], int $perPage = 15);

    public function getScheduledForDate(string $date, array $with = []);

    public function getUpcomingForInterviewer(int $userId, int $limit = 10);
}
