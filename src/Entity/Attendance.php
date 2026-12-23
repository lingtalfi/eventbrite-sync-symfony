<?php

declare(strict_types=1);

namespace App\Entity;

enum Attendance: string
{
    case Unknown = 'unknown';
    case Present = 'present';
    case NoShow = 'no_show';
}
