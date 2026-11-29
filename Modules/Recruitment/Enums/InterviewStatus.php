<?php

namespace Modules\Recruitment\Enums;

enum InterviewStatus: string
{
    case Scheduled = 'Scheduled';
    case Completed = 'Completed';
    case Cancelled = 'Cancelled';
    case Rescheduled = 'Rescheduled';
    case NoShow = 'No-show';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
