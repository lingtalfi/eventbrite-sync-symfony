<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\EventbriteConnection;
use App\Entity\WebhookReceipt;
use App\Eventbrite\ApiPath;
use App\Message\ProcessEventbriteWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public endpoint registered at Eventbrite, one URL per connection:
 * /webhooks/eventbrite/{key}, where {key} is a random secret only Eventbrite knows.
 *
 * Eventbrite does not sign its webhooks, so the payload is treated as a signal only:
 *   1. find the connection from the secret key (only its hash is stored), check the webhook ID;
 *   2. accept only api_urls on Eventbrite's host and on an allow-listed path;
 *   3. reject a replay of the same message within the replay window;
 *   4. queue IDs only and answer 202 at once; the consumer re-fetches the real object.
 *
 * Every rejected message still gets a 202 (nothing to learn for a prober, no retry storm
 * from Eventbrite), makes no outbound request, changes no data and is logged with IDs only.
 */
#[AsController]
final readonly class EventbriteWebhookController
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $eventbriteLogger,
        #[Autowire('%app.webhook_replay_window%')]
        private string $replayWindow,
    ) {
    }

    #[Route('/webhooks/eventbrite/{key}', name: 'eventbrite_webhook', methods: ['POST'], requirements: ['key' => '[A-Za-z0-9_-]{32,128}'])]
    public function __invoke(string $key, Request $request): Response
    {
        $accepted = new Response(null, Response::HTTP_ACCEPTED);

        $connection = $this->em->getRepository(EventbriteConnection::class)
            ->findOneBy(['webhookKeyHash' => EventbriteConnection::hashWebhookKey($key), 'active' => true]);
        if (null === $connection) {
            return $this->reject($accepted, 'unknown connection');
        }

        $body = json_decode($request->getContent(), true);
        $action = \is_array($body) ? (string) ($body['config']['action'] ?? '') : '';
        $apiUrl = \is_array($body) ? (string) ($body['api_url'] ?? '') : '';
        $webhookId = \is_array($body) ? (string) ($body['config']['webhook_id'] ?? '') : '';

        if (!hash_equals($connection->getWebhookId(), $webhookId)) {
            return $this->reject($accepted, 'webhook id mismatch', $connection);
        }

        $path = ApiPath::fromUntrustedUrl($apiUrl);
        if (null === $path) {
            return $this->reject($accepted, 'api_url not allowed', $connection);
        }

        $now = $this->clock->now();
        $fingerprint = hash('sha256', $connection->getId().'|'.$action.'|'.$apiUrl);
        $recent = $this->em->createQueryBuilder()
            ->select('COUNT(r.id)')->from(WebhookReceipt::class, 'r')
            ->where('r.connection = :c AND r.fingerprint = :f AND r.receivedAt > :since')
            ->setParameter('c', $connection)
            ->setParameter('f', $fingerprint)
            ->setParameter('since', $now->modify('-'.$this->replayWindow))
            ->getQuery()->getSingleScalarResult();
        if ($recent > 0) {
            return $this->reject($accepted, 'replay', $connection);
        }

        $this->em->persist(new WebhookReceipt($connection, $fingerprint, $now));
        $this->em->flush();

        $this->bus->dispatch(new ProcessEventbriteWebhook((int) $connection->getId(), $action, $path->object, $path->requestPath()));
        $this->eventbriteLogger->info('Webhook queued', ['connection' => $connection->getId(), 'action' => $action]);

        return $accepted;
    }

    private function reject(Response $response, string $reason, ?EventbriteConnection $connection = null): Response
    {
        $this->eventbriteLogger->warning('Webhook rejected', ['reason' => $reason, 'connection' => $connection?->getId()]);

        return $response;
    }
}
