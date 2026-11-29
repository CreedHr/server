<?php

namespace Modules\Recruitment\Enums;

enum OfferStatus: string
{
    case Draft = 'Draft';
    case PendingApproval = 'Pending Approval';
    case Approved = 'Approved';
    case Released = 'Released';
    case Accepted = 'Accepted';
    case Rejected = 'Rejected';
    case Expired = 'Expired';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
