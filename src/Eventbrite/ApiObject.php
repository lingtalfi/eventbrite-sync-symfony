<?php

declare(strict_types=1);

namespace App\Eventbrite;

enum ApiObject: string
{
    case Event = 'event';
    case Attendee = 'attendee';
    case Order = 'order';
}
