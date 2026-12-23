<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Local copy of an Eventbrite attendee. The sync refreshes contact fields; presence
 * goes through AttendancePolicy, which protects manual entries.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_attendee_per_event', columns: ['event_id', 'eb_attendee_id'])]
class Registration
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $firstName = '';

    #[ORM\Column(length: 100)]
    private string $lastName = '';

    #[ORM\Column(length: 180)]
    private string $email = '';

    #[ORM\Column(enumType: RegistrationStatus::class)]
    private RegistrationStatus $status = RegistrationStatus::Registered;

    #[ORM\Column(enumType: Attendance::class)]
    private Attendance $attendance = Attendance::Unknown;

    #[ORM\Column(nullable: true, enumType: AttendanceSource::class)]
    private ?AttendanceSource $attendanceSource = null;

    /** User who entered the presence by hand, null for a door scan. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $attendanceSetBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $attendanceSetAt = null;

    /** Reason why someone should look at this row, null when there is none. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reviewFlag = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Account $account,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Event $event,
        #[ORM\Column(length: 64)]
        private string $ebAttendeeId,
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

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getEbAttendeeId(): string
    {
        return $this->ebAttendeeId;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function updateContact(string $firstName, string $lastName, string $email): void
    {
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->email = $email;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function setStatus(RegistrationStatus $status): void
    {
        $this->status = $status;
    }

    public function getAttendance(): Attendance
    {
        return $this->attendance;
    }

    public function getAttendanceSource(): ?AttendanceSource
    {
        return $this->attendanceSource;
    }

    public function getAttendanceSetBy(): ?string
    {
        return $this->attendanceSetBy;
    }

    public function getAttendanceSetAt(): ?\DateTimeImmutable
    {
        return $this->attendanceSetAt;
    }

    public function getReviewFlag(): ?string
    {
        return $this->reviewFlag;
    }

    /** @internal Use AttendancePolicy, which holds the rules. */
    public function recordAttendance(Attendance $attendance, AttendanceSource $source, ?string $setBy, \DateTimeImmutable $at): void
    {
        $this->attendance = $attendance;
        $this->attendanceSource = $source;
        $this->attendanceSetBy = $setBy;
        $this->attendanceSetAt = $at;
    }

    /** @internal Use AttendancePolicy, which holds the rules. */
    public function flagForReview(string $reason): void
    {
        $this->reviewFlag = $reason;
    }

    public function clearReviewFlag(): void
    {
        $this->reviewFlag = null;
    }
}
