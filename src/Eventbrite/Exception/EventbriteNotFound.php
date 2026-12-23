<?php

declare(strict_types=1);

namespace App\Eventbrite\Exception;

/** The object no longer exists in Eventbrite (deleted). Not retried. */
final class EventbriteNotFound extends \RuntimeException
{
    public function __construct(string $path)
    {
        parent::__construct(\sprintf('Eventbrite object not found: %s', $path));
    }
}
