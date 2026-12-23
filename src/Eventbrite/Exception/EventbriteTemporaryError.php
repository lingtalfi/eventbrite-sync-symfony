<?php

declare(strict_types=1);

namespace App\Eventbrite\Exception;

/** Rate limit, 5xx or network error: the message is retried with exponential backoff. */
final class EventbriteTemporaryError extends \RuntimeException
{
}
