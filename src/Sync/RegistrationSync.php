<?php

declare(strict_types=1);

namespace App\Sync;

use App\Entity\Event;
use App\Entity\EventbriteConnection;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Eventbrite\EventbriteClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Upserts Eventbrite events and attendees into the local database.
 *
 * Idempotent by design: rows are keyed by Eventbrite IDs (unique per connection / event),
 * and every call writes the current state fetched from the API. Processing the same change
 * twice gives the same result. Lookups are always scoped by the connection
 * (tenant isolation).
 */
final readonly class RegistrationSync
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventbriteClient $eventbrite,
        private AttendancePolicy $attendancePolicy,
        private ClockInterface $clock,
        private LoggerInterface $eventbriteLogger,
    ) {
    }

    /** @param array<string, mixed> $payload Eventbrite event object */
    public function upsertEvent(EventbriteConnection $connection, array $payload): Event
    {
        $ebEventId = (string) $payload['id'];
        $title = (string) ($payload['name']['text'] ?? '');
        $startsAt = new \DateTimeImmutable((string) $payload['start']['utc']);
        $endsAt = new \DateTimeImmutable((string) $payload['end']['utc']);

        $event = $this->findEvent($connection, $ebEventId);
        if (null === $event) {
            $event = new Event($connection->getAccount(), $connection, $ebEventId, $title, $startsAt, $endsAt);
            $this->em->persist($event);
            $this->em->flush(); // later lookups in the same batch must find it
        } else {
            $event->updateFromEventbrite($title, $startsAt, $endsAt);
        }

        $this->eventbriteLogger->info('Event synced', ['connection' => $connection->getId(), 'eb_event' => $ebEventId]);

        return $event;
    }

    /** @param array<string, mixed> $payload Eventbrite attendee object */
    public function upsertAttendee(EventbriteConnection $connection, array $payload): Registration
    {
        $event = $this->findEvent($connection, (string) $payload['event_id'])
            ?? $this->upsertEvent($connection, $this->eventbrite->get($connection, \sprintf('/v3/events/%s/', $payload['event_id'])));

        $ebAttendeeId = (string) $payload['id'];
        $registration = $this->em->getRepository(Registration::class)->findOneBy(['event' => $event, 'ebAttendeeId' => $ebAttendeeId]);
        if (null === $registration) {
            $registration = new Registration($connection->getAccount(), $event, $ebAttendeeId);
            $this->em->persist($registration);
        }

        $profile = \is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        $registration->updateContact(
            (string) ($profile['first_name'] ?? ''),
            (string) ($profile['last_name'] ?? ''),
            (string) ($profile['email'] ?? ''),
        );
        $registration->setStatus(
            ($payload['cancelled'] ?? false) || ($payload['refunded'] ?? false) ? RegistrationStatus::Cancelled : RegistrationStatus::Registered,
        );
        $this->attendancePolicy->applyEventbriteCheckIn($registration, (bool) ($payload['checked_in'] ?? false), $this->clock->now());

        // Log identifiers, never personal data.
        $this->eventbriteLogger->info('Attendee synced', [
            'connection' => $connection->getId(),
            'eb_event' => $event->getEbEventId(),
            'eb_attendee' => $ebAttendeeId,
        ]);

        return $registration;
    }

    private function findEvent(EventbriteConnection $connection, string $ebEventId): ?Event
    {
        return $this->em->getRepository(Event::class)->findOneBy(['connection' => $connection, 'ebEventId' => $ebEventId]);
    }
}
