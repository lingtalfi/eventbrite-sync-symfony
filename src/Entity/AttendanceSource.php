<?php

declare(strict_types=1);

namespace App\Entity;

enum AttendanceSource: string
{
    case Eventbrite = 'eventbrite';
    case Manual = 'manual';
}
