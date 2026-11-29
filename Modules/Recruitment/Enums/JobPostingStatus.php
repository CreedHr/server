<?php

namespace Modules\Recruitment\Enums;

enum JobPostingStatus: string
{
    case Draft = 'Draft';
    case Published = 'Published';
    case Closed = 'Closed';
    case Unpublished = 'Unpublished';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
