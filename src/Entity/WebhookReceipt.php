<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Trace of an accepted webhook, used to reject replays of the same message
 * inside a short window. Holds a fingerprint and IDs only, no payload.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_webhook_fingerprint', columns: ['fingerprint', 'received_at'])]
class WebhookReceipt
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private EventbriteConnection $connection,
        #[ORM\Column(length: 64)]
        private string $fingerprint,
        #[ORM\Column]
        private \DateTimeImmutable $receivedAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConnection(): EventbriteConnection
    {
        return $this->connection;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }
}
