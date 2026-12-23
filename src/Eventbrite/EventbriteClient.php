<?php

declare(strict_types=1);

namespace App\Eventbrite;

use App\Entity\EventbriteConnection;
use App\Eventbrite\Exception\EventbriteNotFound;
use App\Eventbrite\Exception\EventbritePermissionLost;
use App\Eventbrite\Exception\EventbriteTemporaryError;
use App\Security\TokenCipher;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Thin wrapper over Eventbrite API v3.
 *
 * $eventbriteClient is a scoped HttpClient (config/packages/framework.yaml) whose base URI is
 * fixed to https://www.eventbriteapi.com: callers pass paths only, so this class cannot be
 * pointed at another host. Errors are translated into three cases the sync can act on:
 * object deleted, permission lost, temporary failure (retried by Messenger with backoff).
 */
final readonly class EventbriteClient
{
    public function __construct(
        private HttpClientInterface $eventbriteClient,
        private TokenCipher $tokenCipher,
    ) {
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    public function get(EventbriteConnection $connection, string $path, array $query = []): array
    {
        if (!str_starts_with($path, '/v3/')) {
            throw new \InvalidArgumentException('Only Eventbrite v3 paths are allowed.');
        }

        try {
            $response = $this->eventbriteClient->request('GET', $path, [
                'auth_bearer' => $this->tokenCipher->decrypt($connection->getEncryptedToken()),
                'query' => $query,
            ]);
            $status = $response->getStatusCode();

            return match (true) {
                200 === $status => $response->toArray(),
                404 === $status => throw new EventbriteNotFound($path),
                401 === $status, 403 === $status => throw new EventbritePermissionLost($status),
                default => throw new EventbriteTemporaryError(\sprintf('HTTP %d', $status)),
            };
        } catch (TransportExceptionInterface $e) {
            throw new EventbriteTemporaryError('Transport error', previous: $e);
        }
    }
}
