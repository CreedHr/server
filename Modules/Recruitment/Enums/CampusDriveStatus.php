<?php

namespace Modules\Recruitment\Enums;

enum CampusDriveStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case RegistrationOpen = 'registration_open';
    case RegistrationClosed = 'registration_closed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::RegistrationOpen => 'Registration Open',
            self::RegistrationClosed => 'Registration Closed',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Whether the public application form should accept submissions. */
    public function acceptsApplications(): bool
    {
        return in_array($this, [self::Published, self::RegistrationOpen], true);
    }
}
