<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Attendance;
use App\Entity\AttendanceSource;
use App\Entity\Account;
use App\Entity\Event;
use App\Entity\EventbriteConnection;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Sync\AttendancePolicy;
use PHPUnit\Framework\TestCase;

final class AttendancePolicyTest extends TestCase
{
    private AttendancePolicy $policy;
    private Registration $registration;
    private \DateTimeImmutable $during;

    protected function setUp(): void
    {
        $account = new Account('A');
        $connection = new EventbriteConnection($account, '1', 'x', 'h', 'w', new \DateTimeImmutable());
        $event = new Event($account, $connection, '555', 'Workshop', new \DateTimeImmutable('2027-01-10 09:00 UTC'), new \DateTimeImmutable('2027-01-10 17:00 UTC'));
        $this->registration = new Registration($account, $event, '777');
        $this->policy = new AttendancePolicy();
        $this->during = new \DateTimeImmutable('2027-01-10 10:00 UTC');
    }

    public function testAScanDuringTheEventSetsPresent(): void
    {
        $this->policy->applyEventbriteCheckIn($this->registration, true, $this->during);

        self::assertSame(Attendance::Present, $this->registration->getAttendance());
        self::assertSame(AttendanceSource::Eventbrite, $this->registration->getAttendanceSource());
        self::assertSame($this->during, $this->registration->getAttendanceSetAt());
    }

    public function testUndoingAScanKeepsThePresence(): void
    {
        $this->policy->applyEventbriteCheckIn($this->registration, true, $this->during);
        $this->policy->applyEventbriteCheckIn($this->registration, false, $this->during->modify('+1 hour'));

        self::assertSame(Attendance::Present, $this->registration->getAttendance());
        self::assertSame($this->during, $this->registration->getAttendanceSetAt());
    }

    public function testAScanAgainstAManualEntryIsFlaggedNotApplied(): void
    {
        $this->policy->setManually($this->registration, Attendance::NoShow, 'Grace', $this->during);
        $this->policy->applyEventbriteCheckIn($this->registration, true, $this->during->modify('+5 minutes'));

        self::assertSame(Attendance::NoShow, $this->registration->getAttendance());
        self::assertSame(AttendancePolicy::FLAG_CONFLICT, $this->registration->getReviewFlag());
    }

    public function testAScanMatchingAManualEntryIsNotAConflict(): void
    {
        $this->policy->setManually($this->registration, Attendance::Present, 'Grace', $this->during);
        $this->policy->applyEventbriteCheckIn($this->registration, true, $this->during);

        self::assertSame(AttendanceSource::Manual, $this->registration->getAttendanceSource());
        self::assertNull($this->registration->getReviewFlag());
    }

    public function testALateScanNeedsAConfirmation(): void
    {
        $this->policy->applyEventbriteCheckIn($this->registration, true, new \DateTimeImmutable('2027-01-12 10:00 UTC'));

        self::assertSame(Attendance::Unknown, $this->registration->getAttendance());
        self::assertSame(AttendancePolicy::FLAG_LATE_CHECK_IN, $this->registration->getReviewFlag());
    }

    public function testCancelledRegistrationsIgnoreCheckIns(): void
    {
        $this->registration->setStatus(RegistrationStatus::Cancelled);
        $this->policy->applyEventbriteCheckIn($this->registration, true, $this->during);

        self::assertSame(Attendance::Unknown, $this->registration->getAttendance());
    }

    public function testAManualEntryResolvesAPendingReview(): void
    {
        $this->policy->applyEventbriteCheckIn($this->registration, true, new \DateTimeImmutable('2027-01-12 10:00 UTC'));
        $this->policy->setManually($this->registration, Attendance::Present, 'Grace', new \DateTimeImmutable('2027-01-12 11:00 UTC'));

        self::assertNull($this->registration->getReviewFlag());
        self::assertSame('Grace', $this->registration->getAttendanceSetBy());
    }
}
