<?php

declare(strict_types=1);

namespace App\Message;

use App\Eventbrite\ApiObject;

/**
 * Queued by the webhook endpoint, processed by the Messenger consumer (cron or worker).
 * Carries IDs only: the object itself is always re-fetched from the Eventbrite API.
 */
final readonly class ProcessEventbriteWebhook
{
    public function __construct(
        public int $connectionId,
        public string $action,
        public ApiObject $object,
        public string $requestPath,
    ) {
    }
}
