<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One account connected to one Eventbrite organisation.
 *
 * - The OAuth token is stored encrypted (see TokenCipher); it never leaves the server.
 * - The webhook URL registered at Eventbrite contains a random per-connection key.
 *   Only its SHA-256 is stored, so a database leak does not reveal valid webhook URLs.
 * - An organisation can be connected to one account only (unique index).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_eb_organization', columns: ['organization_id'])]
#[ORM\UniqueConstraint(name: 'uniq_webhook_key_hash', columns: ['webhook_key_hash'])]
class EventbriteConnection
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncAt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Account $account,
        #[ORM\Column(length: 64)]
        private string $organizationId,
        #[ORM\Column(type: 'text')]
        private string $encryptedToken,
        #[ORM\Column(length: 64)]
        private string $webhookKeyHash,
        #[ORM\Column(length: 64)]
        private string $webhookId,
        #[ORM\Column]
        private \DateTimeImmutable $connectedAt,
    ) {
    }

    public static function hashWebhookKey(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): Account
    {
        return $this->account;
    }

    public function getOrganizationId(): string
    {
        return $this->organizationId;
    }

    public function getEncryptedToken(): string
    {
        return $this->encryptedToken;
    }

    public function getWebhookId(): string
    {
        return $this->webhookId;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function getConnectedAt(): \DateTimeImmutable
    {
        return $this->connectedAt;
    }

    public function getLastSyncAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncAt;
    }

    public function markSynced(\DateTimeImmutable $at): void
    {
        $this->lastSyncAt = $at;
    }
}
