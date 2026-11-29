<?php

namespace Modules\Recruitment\Helpers;

use Illuminate\Database\Eloquent\Model;
use Modules\Recruitment\Models\RecruitmentActivityLog;
use Modules\Recruitment\Models\RecruitmentAuditLog;

class RecruitmentActivityLogger
{
    public static function log(
        Model $subject,
        string $event,
        ?string $description = null,
        array $properties = [],
        ?int $causerId = null
    ): RecruitmentActivityLog {
        return RecruitmentActivityLog::create([
            'company_id' => $subject->company_id ?? companyId(),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'event' => $event,
            'description' => $description,
            'properties' => $properties ?: null,
            'ip_address' => request()?->ip(),
            'causer_id' => $causerId ?? auth()->id(),
            'created_by' => auth()->id(),
        ]);
    }

    public static function audit(
        Model $auditable,
        string $action,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?int $userId = null
    ): RecruitmentAuditLog {
        return RecruitmentAuditLog::create([
            'company_id' => $auditable->company_id ?? companyId(),
            'auditable_type' => $auditable->getMorphClass(),
            'auditable_id' => $auditable->getKey(),
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'url' => request()?->fullUrl(),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
            'user_id' => $userId ?? auth()->id(),
            'created_by' => auth()->id(),
        ]);
    }
}
