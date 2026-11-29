<?php

namespace Modules\Recruitment\Enums;

enum InterviewType: string
{
    case HR = 'HR';
    case Technical = 'Technical';
    case Assignment = 'Assignment';
    case MachineTest = 'Machine Test';
    case VideoInterview = 'Video Interview';
    case PanelInterview = 'Panel Interview';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
