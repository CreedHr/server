<?php

namespace Modules\Recruitment\Enums;

enum WorkMode: string
{
    case Remote = 'remote';
    case Hybrid = 'hybrid';
    case Onsite = 'onsite';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
