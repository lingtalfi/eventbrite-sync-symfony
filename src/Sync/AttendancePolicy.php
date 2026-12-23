<?php

declare(strict_types=1);

namespace App\Sync;

use App\Entity\Attendance;
use App\Entity\AttendanceSource;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;

/**
 * Single entry point for presence. It can come from a door scan (Eventbrite) or from a person,
 * and a person's entry has priority:
 *
 * - a scan during the event sets "present"; undoing a scan is ignored;
 * - a scan that arrives late, or contradicts a manual entry, only raises a review flag.
 */
final class AttendancePolicy
{
    public const string FLAG_CONFLICT = 'Door scan contradicts a manual entry';
    public const string FLAG_LATE_CHECK_IN = 'Late door scan, to be confirmed';

    public function applyEventbriteCheckIn(Registration $registration, bool $checkedIn, \DateTimeImmutable $now): void
    {
        if (!$checkedIn || RegistrationStatus::Cancelled === $registration->getStatus()) {
            return; // check-out, or not checked in yet: nothing to do
        }

        if (AttendanceSource::Manual === $registration->getAttendanceSource()) {
            if (Attendance::Present !== $registration->getAttendance()) {
                $registration->flagForReview(self::FLAG_CONFLICT);
            }

            return;
        }

        if (Attendance::Unknown !== $registration->getAttendance()) {
            return; // already present
        }

        if ($now > $registration->getEvent()->getEndsAt()) {
            $registration->flagForReview(self::FLAG_LATE_CHECK_IN);

            return;
        }

        $registration->recordAttendance(Attendance::Present, AttendanceSource::Eventbrite, null, $now);
    }

    public function setManually(Registration $registration, Attendance $attendance, string $userName, \DateTimeImmutable $now): void
    {
        $registration->recordAttendance($attendance, AttendanceSource::Manual, $userName, $now);
        $registration->clearReviewFlag();
    }
}
