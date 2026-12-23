<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Attendance;
use App\Entity\AttendanceSource;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Eventbrite\Exception\EventbriteTemporaryError;
use App\Security\TokenCipher;
use App\Sync\AttendancePolicy;
use App\Tests\Support\IntegrationTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * End to end: webhook -> queue -> consumer re-fetches from Eventbrite -> upsert locally.
 */
final class WebhookSyncTest extends IntegrationTestCase
{
    private const string ATTENDEE_URL = 'https://www.eventbriteapi.com/v3/events/555/attendees/777/';

    public function testAScanDuringTheEventMarksTheAttendeePresent(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555', checkedIn: true))
            ->on('/v3/events/555/', self::ebEvent('555'));

        $this->postWebhook(self::KEY_A, self::webhook('attendee.checked_in', self::ATTENDEE_URL));
        $this->consumeQueue();

        [$registration] = $this->registrations();
        self::assertSame(Attendance::Present, $registration->getAttendance());
        self::assertSame(AttendanceSource::Eventbrite, $registration->getAttendanceSource());
        self::assertSame('Account A', $registration->getAccount()->getName());
    }

    public function testEventbriteIsCalledOnItsOwnHostWithTheOrganisationsOwnToken(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555'))->on('/v3/events/555/', self::ebEvent('555'));

        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL));
        $this->consumeQueue();

        self::assertNotEmpty($this->api->requests);
        foreach ($this->api->requests as $request) {
            self::assertStringStartsWith('https://www.eventbriteapi.com/v3/', $request['url']);
            self::assertSame('Bearer '.self::TOKEN_A, $request['authorization']);
        }
    }

    public function testReprocessingAWebhookIsIdempotent(): void
    {
        $this->api->on('/v3/orders/9001/', ['id' => '9001', 'event_id' => '555', 'attendees' => [
            self::ebAttendee('777', '555'), self::ebAttendee('778', '555'),
        ]])->on('/v3/events/555/', self::ebEvent('555'));

        $this->postWebhook(self::KEY_A, self::webhook('order.placed', 'https://www.eventbriteapi.com/v3/orders/9001/'));
        $this->consumeQueue();
        $first = array_map(self::snapshot(...), $this->registrations());

        $this->clock->modify('+11 minutes'); // past the replay window: the message is processed again
        $this->postWebhook(self::KEY_A, self::webhook('order.placed', 'https://www.eventbriteapi.com/v3/orders/9001/'));
        $this->consumeQueue();

        self::assertCount(2, $this->registrations());
        self::assertCount(1, $this->events());
        self::assertSame($first, array_map(self::snapshot(...), $this->registrations()));
    }

    public function testAManualEntrySurvivesALaterScan(): void
    {
        // Someone entered a no-show by hand; a door scan arrives afterwards.
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555'))->on('/v3/events/555/', self::ebEvent('555'));
        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL));
        $this->consumeQueue();

        [$registration] = $this->registrations();
        static::getContainer()->get(AttendancePolicy::class)->setManually($registration, Attendance::NoShow, 'Grace', $this->clock->now());
        $this->em->flush();

        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555', checkedIn: true));
        $this->clock->modify('+1 minute');
        $this->postWebhook(self::KEY_A, self::webhook('attendee.checked_in', self::ATTENDEE_URL));
        $this->consumeQueue();

        [$registration] = $this->registrations();
        self::assertSame(Attendance::NoShow, $registration->getAttendance(), 'manual entry kept');
        self::assertSame('Grace', $registration->getAttendanceSetBy());
        self::assertSame(AttendancePolicy::FLAG_CONFLICT, $registration->getReviewFlag(), 'contradiction flagged');
    }

    public function testACancelledOrderIsKeptAndMarkedCancelled(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555', cancelled: true))->on('/v3/events/555/', self::ebEvent('555'));

        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL));
        $this->consumeQueue();

        [$registration] = $this->registrations();
        self::assertSame(RegistrationStatus::Cancelled, $registration->getStatus());
        self::assertSame('ada@example.com', $registration->getEmail(), 'original values kept');
    }

    public function testAccountsAreIsolated(): void
    {
        // Both organisations happen to use the same Eventbrite IDs.
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555'))->on('/v3/events/555/', self::ebEvent('555'));

        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL, 'wh-a'));
        $this->postWebhook(self::KEY_B, self::webhook('attendee.updated', self::ATTENDEE_URL, 'wh-b'));
        $this->consumeQueue();

        $owners = array_map(fn (Registration $r) => [$r->getAccount()->getName(), $r->getEvent()->getAccount()->getName()], $this->registrations());
        self::assertSame([['Account A', 'Account A'], ['Account B', 'Account B']], $owners);
        $tokens = array_column($this->api->requests, 'authorization');
        self::assertSame('Bearer '.self::TOKEN_B, $tokens[\count($tokens) - 1], 'account B is fetched with its own token');
    }

    public function testADeletedObjectIsNotRetried(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', ['error' => 'NOT_FOUND'], 404);
        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL));

        try {
            $this->consumeQueue();
            self::fail('expected the handler to fail');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $e->getPrevious());
        }
    }

    public function testARateLimitIsATemporaryErrorSoMessengerRetriesWithBackoff(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', ['error' => 'HIT_RATE_LIMIT'], 429);
        $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::ATTENDEE_URL));

        try {
            $this->consumeQueue();
            self::fail('expected the handler to fail');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(EventbriteTemporaryError::class, $e->getPrevious());
        }
    }

    public function testLogsHoldIdsButNoTokensNamesOrEmails(): void
    {
        $this->api->on('/v3/events/555/attendees/777/', self::ebAttendee('777', '555', checkedIn: true))->on('/v3/events/555/', self::ebEvent('555'));
        $this->postWebhook(self::KEY_A, self::webhook('attendee.checked_in', self::ATTENDEE_URL));
        $this->postWebhook(self::KEY_A, self::webhook('attendee.checked_in', 'https://evil.example/x'));
        $this->consumeQueue();

        $log = json_encode(array_map(fn ($r) => [$r->message, $r->context], $this->eventbriteLog()), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('777', $log, 'IDs are logged');
        foreach ([self::TOKEN_A, self::KEY_A, 'ada@example.com', 'Lovelace', 'evil.example'] as $secretOrPersonal) {
            self::assertStringNotContainsString($secretOrPersonal, $log);
        }
    }

    public function testTheTokenIsNotStoredInPlainText(): void
    {
        $stored = $this->em->getConnection()->fetchOne('SELECT encrypted_token FROM eventbrite_connection WHERE organization_id = ?', ['1001']);

        self::assertStringNotContainsString(self::TOKEN_A, (string) $stored);
        self::assertSame(self::TOKEN_A, static::getContainer()->get(TokenCipher::class)->decrypt((string) $stored));
    }

    /** @return array<string, mixed> */
    private static function snapshot(Registration $r): array
    {
        return [
            'attendee' => $r->getEbAttendeeId(), 'status' => $r->getStatus(), 'attendance' => $r->getAttendance(),
            'email' => $r->getEmail(), 'flag' => $r->getReviewFlag(),
        ];
    }
}
