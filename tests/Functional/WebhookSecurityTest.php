<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Message\ProcessEventbriteWebhook;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Anyone can call a public webhook URL. Rejected messages are acknowledged (202), make no
 * outbound request, change no data, and are logged with IDs only.
 */
final class WebhookSecurityTest extends IntegrationTestCase
{
    private const string GOOD_URL = 'https://www.eventbriteapi.com/v3/events/555/attendees/777/';

    public function testAValidWebhookIsAcknowledgedAndQueuedWithoutCallingEventbriteInline(): void
    {
        self::assertSame(202, $this->postWebhook(self::KEY_A, self::webhook('attendee.updated', self::GOOD_URL)));

        self::assertCount(1, $this->queued(), 'queued for the consumer');
        self::assertSame([], $this->api->requests, 'the endpoint itself never calls Eventbrite');
    }

    /** @return iterable<string, array{string, array<mixed>}> */
    public static function rejectedWebhooks(): iterable
    {
        yield 'api_url on another host' => [self::KEY_A, self::webhook('attendee.updated', 'https://evil.example/v3/events/555/attendees/777/')];
        yield 'api_url over plain http' => [self::KEY_A, self::webhook('attendee.updated', 'http://www.eventbriteapi.com/v3/events/555/attendees/777/')];
        yield 'api_url with credentials' => [self::KEY_A, self::webhook('attendee.updated', 'https://x:y@www.eventbriteapi.com/v3/events/555/attendees/777/')];
        yield 'api_url path not allowed' => [self::KEY_A, self::webhook('attendee.updated', 'https://www.eventbriteapi.com/v3/users/me/')];
        yield 'api_url path traversal' => [self::KEY_A, self::webhook('attendee.updated', 'https://www.eventbriteapi.com/v3/events/555/../../users/me/')];
        yield 'unknown webhook key (organisation not connected)' => ['webhook-key-nobody-has-0123456789abcdefgh', self::webhook('attendee.updated', self::GOOD_URL)];
        yield 'webhook id of another connection' => [self::KEY_A, self::webhook('attendee.updated', self::GOOD_URL, 'wh-b')];
        yield 'not JSON' => [self::KEY_A, ['garbage']];
    }

    /** @param array<mixed> $body */
    #[DataProvider('rejectedWebhooks')]
    public function testARejectedWebhookIsAcknowledgedButChangesNothing(string $key, array $body): void
    {
        self::assertSame(202, $this->postWebhook($key, $body));

        self::assertSame([], $this->queued(), 'nothing queued');
        self::assertSame([], $this->api->requests, 'no outbound request');
        self::assertSame([], $this->registrations(), 'no data change');
        self::assertTrue($this->logHasWarning('Webhook rejected'), 'logged');
    }

    public function testAReplayedWebhookIsRejected(): void
    {
        $body = self::webhook('attendee.updated', self::GOOD_URL);

        $statuses = [$this->postWebhook(self::KEY_A, $body), $this->postWebhook(self::KEY_A, $body)];

        self::assertSame([202, 202], $statuses, 'both acknowledged');

        self::assertCount(1, $this->queued(), 'the replay is not queued');
        self::assertTrue($this->logHasWarning('Webhook rejected'));
    }

    public function testTheSameMessageAfterTheReplayWindowIsAcceptedAgain(): void
    {
        $body = self::webhook('attendee.updated', self::GOOD_URL);
        $this->postWebhook(self::KEY_A, $body);

        $this->clock->modify('+11 minutes');
        $this->postWebhook(self::KEY_A, $body);

        self::assertCount(2, $this->queued(), 'a later, genuine change to the same object still gets through');
    }

    public function testTheMessageIsRebuiltFromIdsAndNeverCarriesTheUntrustedUrl(): void
    {
        $this->postWebhook(self::KEY_A, self::webhook('order.placed', 'https://www.eventbriteapi.com/v3/orders/9001/'));

        $message = $this->queued()[0]->getMessage();
        self::assertInstanceOf(ProcessEventbriteWebhook::class, $message);
        self::assertSame('/v3/orders/9001/?expand=attendees', $message->requestPath);
    }
}
