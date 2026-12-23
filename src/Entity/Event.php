<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_event_per_connection', columns: ['connection_id', 'eb_event_id'])]
class Event
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Account $account,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private EventbriteConnection $connection,
        #[ORM\Column(length: 64)]
        private string $ebEventId,
        #[ORM\Column(length: 255)]
        private string $title,
        #[ORM\Column]
        private \DateTimeImmutable $startsAt,
        #[ORM\Column]
        private \DateTimeImmutable $endsAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): Account
    {
        return $this->account;
    }

    public function getConnection(): EventbriteConnection
    {
        return $this->connection;
    }

    public function getEbEventId(): string
    {
        return $this->ebEventId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getEndsAt(): \DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function updateFromEventbrite(string $title, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): void
    {
        $this->title = $title;
        $this->startsAt = $startsAt;
        $this->endsAt = $endsAt;
    }

    /** A "live" event is one that has started and is not over yet. */
    public function isLiveAt(\DateTimeImmutable $now): bool
    {
        return $now >= $this->startsAt && $now <= $this->endsAt;
    }
}
