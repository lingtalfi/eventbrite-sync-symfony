<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Entity\Event;
use App\Entity\EventbriteConnection;
use App\Entity\Registration;
use App\Security\TokenCipher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Boots the app with a fresh database schema, a fixed clock and the fake Eventbrite API.
 * Builds two tenants, A and B, with separate Eventbrite organisations.
 */
abstract class IntegrationTestCase extends WebTestCase
{
    protected const string KEY_A = 'webhook-key-account-a-0123456789abcdef';
    protected const string KEY_B = 'webhook-key-account-b-0123456789abcdef';
    protected const string TOKEN_A = 'eb-oauth-token-of-account-a';
    protected const string TOKEN_B = 'eb-oauth-token-of-account-b';

    protected KernelBrowser $browser;
    protected EntityManagerInterface $em;
    protected EventbriteApiStub $api;
    protected MockClock $clock;
    protected EventbriteConnection $connectionA;
    protected EventbriteConnection $connectionB;

    protected function setUp(): void
    {
        $this->browser = static::createClient();
        $this->browser->disableReboot();
        $container = static::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->api = $container->get(EventbriteApiStub::class);
        $this->clock = $container->get('clock');

        $schemaTool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $cipher = $container->get(TokenCipher::class);
        $this->connectionA = $this->connect('Account A', '1001', self::TOKEN_A, self::KEY_A, 'wh-a', $cipher);
        $this->connectionB = $this->connect('Account B', '2002', self::TOKEN_B, self::KEY_B, 'wh-b', $cipher);
        $this->em->flush();
    }

    private function connect(string $name, string $orgId, string $token, string $key, string $webhookId, TokenCipher $cipher): EventbriteConnection
    {
        $account = new Account($name);
        $connection = new EventbriteConnection(
            $account, $orgId, $cipher->encrypt($token), EventbriteConnection::hashWebhookKey($key), $webhookId, $this->clock->now(),
        );
        $this->em->persist($account);
        $this->em->persist($connection);

        return $connection;
    }

    /** @var list<Envelope> messages queued so far (the browser resets in-memory services between requests) */
    private array $queue = [];

    /** @var list<LogRecord> */
    private array $logRecords = [];

    /** @param array<mixed> $body */
    protected function postWebhook(string $key, array $body): int
    {
        $this->browser->request('POST', '/webhooks/eventbrite/'.$key, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $this->queue = array_values([...$this->queue, ...$transport->getSent()]);
        $transport->reset();
        $this->collectLogs();

        return $this->browser->getResponse()->getStatusCode();
    }

    private function collectLogs(): void
    {
        /** @var TestHandler $handler */
        $handler = static::getContainer()->get('test.monolog.eventbrite');
        $this->logRecords = array_values([...$this->logRecords, ...$handler->getRecords()]);
        $handler->clear();
    }

    /** @return array<string, mixed> */
    protected static function webhook(string $action, string $apiUrl, string $webhookId = 'wh-a'): array
    {
        return ['config' => ['action' => $action, 'webhook_id' => $webhookId, 'user_id' => '42'], 'api_url' => $apiUrl];
    }

    /** @return list<Envelope> */
    protected function queued(): array
    {
        return $this->queue;
    }

    /** Runs the queued messages the way the cron consumer would, then empties the queue. */
    protected function consumeQueue(): void
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $queue = $this->queue;
        $this->queue = [];
        try {
            foreach ($queue as $envelope) {
                $bus->dispatch($envelope->getMessage(), [new ReceivedStamp('async')]);
            }
        } finally {
            $this->collectLogs();
            $this->em->clear();
        }
    }

    /** @return array<string, mixed> Eventbrite event object */
    protected static function ebEvent(string $id, string $start = '2027-01-10T09:00:00Z', string $end = '2027-01-10T17:00:00Z'): array
    {
        return ['id' => $id, 'name' => ['text' => 'Workshop '.$id], 'start' => ['utc' => $start], 'end' => ['utc' => $end]];
    }

    /** @return array<string, mixed> Eventbrite attendee object */
    protected static function ebAttendee(string $id, string $eventId, bool $checkedIn = false, bool $cancelled = false): array
    {
        return [
            'id' => $id, 'event_id' => $eventId, 'checked_in' => $checkedIn, 'cancelled' => $cancelled, 'refunded' => false,
            'profile' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com'],
        ];
    }

    /** @return list<Registration> */
    protected function registrations(): array
    {
        return $this->em->getRepository(Registration::class)->findBy([], ['id' => 'ASC']);
    }

    /** @return list<Event> */
    protected function events(): array
    {
        return $this->em->getRepository(Event::class)->findBy([], ['id' => 'ASC']);
    }

    /** @return list<LogRecord> everything written to the "eventbrite" log channel during the test */
    protected function eventbriteLog(): array
    {
        $this->collectLogs();

        return $this->logRecords;
    }

    protected function logHasWarning(string $message): bool
    {
        foreach ($this->eventbriteLog() as $record) {
            if (Level::Warning === $record->level && str_contains($record->message, $message)) {
                return true;
            }
        }

        return false;
    }
}
