<?php

namespace Modules\Recruitment\Enums;

enum ApplicationStatus: string
{
    case Applied = 'Applied';
    case Screening = 'Screening';
    case Interview = 'Interview';
    case Offer = 'Offer';
    case Hired = 'Hired';
    case Rejected = 'Rejected';
    case Withdrawn = 'Withdrawn';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
