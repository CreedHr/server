<?php

namespace Modules\Recruitment\Enums;

enum RequisitionStatus: string
{
    case Draft = 'Draft';
    case Pending = 'Pending';
    case Approved = 'Approved';
    case Rejected = 'Rejected';
    case Closed = 'Closed';
    case OnHold = 'On Hold';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
