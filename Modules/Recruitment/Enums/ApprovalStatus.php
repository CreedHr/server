<?php

namespace Modules\Recruitment\Enums;

enum ApprovalStatus: string
{
    case Pending = 'Pending';
    case Approved = 'Approved';
    case Rejected = 'Rejected';
    case Skipped = 'Skipped';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
