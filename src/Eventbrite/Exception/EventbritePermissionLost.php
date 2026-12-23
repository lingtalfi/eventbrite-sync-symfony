<?php

declare(strict_types=1);

namespace App\Eventbrite\Exception;

/** The organisation revoked access or the token expired (401/403). Not retried. */
final class EventbritePermissionLost extends \RuntimeException
{
    public function __construct(int $status)
    {
        parent::__construct(\sprintf('Eventbrite permission lost (HTTP %d)', $status));
    }
}
