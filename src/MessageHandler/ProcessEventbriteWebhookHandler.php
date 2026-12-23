<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\EventbriteConnection;
use App\Eventbrite\ApiObject;
use App\Eventbrite\EventbriteClient;
use App\Eventbrite\Exception\EventbriteNotFound;
use App\Eventbrite\Exception\EventbritePermissionLost;
use App\Message\ProcessEventbriteWebhook;
use App\Sync\RegistrationSync;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Re-fetches the changed object from Eventbrite with the organisation's own token, then upserts it.
 *
 * - Deleted object or lost permission: logged and not retried (retrying cannot help).
 * - Temporary errors (429, 5xx, network) bubble up: Messenger retries with exponential backoff,
 *   then keeps the message in the "failed" transport where it can be inspected and retried.
 */
#[AsMessageHandler]
final readonly class ProcessEventbriteWebhookHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventbriteClient $eventbrite,
        private RegistrationSync $sync,
        private ClockInterface $clock,
        private LoggerInterface $eventbriteLogger,
    ) {
    }

    public function __invoke(ProcessEventbriteWebhook $message): void
    {
        $connection = $this->em->find(EventbriteConnection::class, $message->connectionId);
        if (null === $connection || !$connection->isActive()) {
            $this->eventbriteLogger->notice('Webhook dropped: connection inactive', ['connection' => $message->connectionId]);

            return;
        }

        try {
            $payload = $this->eventbrite->get($connection, $message->requestPath);
        } catch (EventbriteNotFound|EventbritePermissionLost $e) {
            $this->eventbriteLogger->warning('Webhook object unavailable', [
                'connection' => $message->connectionId,
                'action' => $message->action,
                'reason' => $e::class,
            ]);

            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }

        match ($message->object) {
            ApiObject::Event => $this->sync->upsertEvent($connection, $payload),
            ApiObject::Attendee => $this->sync->upsertAttendee($connection, $payload),
            ApiObject::Order => array_map(
                fn (array $attendee) => $this->sync->upsertAttendee($connection, $attendee),
                \is_array($payload['attendees'] ?? null) ? $payload['attendees'] : [],
            ),
        };

        $connection->markSynced($this->clock->now());
        $this->em->flush();
    }
}
