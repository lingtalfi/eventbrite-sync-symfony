<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Event;
use App\Entity\WebhookReceipt;
use App\Tests\Support\IntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The scheduled safety net: catches registrations whose webhook was lost.
 */
final class ReconcileCommandTest extends IntegrationTestCase
{
    public function testAMissedRegistrationAppearsAfterReconciliationAcrossPages(): void
    {
        $this->addEvent('555');
        $this->api
            ->on('/v3/events/555/attendees/', ['attendees' => [self::ebAttendee('1', '555')], 'pagination' => ['has_more_items' => true, 'continuation' => 'page2']])
            ->on('/v3/events/555/attendees/?continuation=page2', ['attendees' => [self::ebAttendee('2', '555')], 'pagination' => ['has_more_items' => false]]);

        self::assertSame(Command::SUCCESS, $this->runReconcile());

        self::assertSame(['1', '2'], array_map(fn ($r) => $r->getEbAttendeeId(), $this->registrations()));
    }

    public function testOneFailingEventDoesNotStopTheOthers(): void
    {
        $this->addEvent('555');
        $this->addEvent('556', '2027-01-11T09:00:00Z');
        $this->api
            ->on('/v3/events/555/attendees/', ['error' => 'INTERNAL_ERROR'], 500)
            ->on('/v3/events/556/attendees/', ['attendees' => [self::ebAttendee('9', '556')], 'pagination' => ['has_more_items' => false]]);

        self::assertSame(Command::FAILURE, $this->runReconcile(), 'the failure is reported');

        self::assertSame(['9'], array_map(fn ($r) => $r->getEbAttendeeId(), $this->registrations()), 'the healthy event is synced');
    }

    public function testOldEventsAreLeftAlone(): void
    {
        $this->addEvent('400', '2026-11-01T09:00:00Z');

        self::assertSame(Command::SUCCESS, $this->runReconcile());
        self::assertSame([], $this->api->requests);
    }

    public function testOldWebhookReceiptsArePurged(): void
    {
        $this->em->persist(new WebhookReceipt($this->connectionA, 'old', $this->clock->now()->modify('-2 days')));
        $this->em->persist(new WebhookReceipt($this->connectionA, 'recent', $this->clock->now()->modify('-5 minutes')));
        $this->em->flush();

        $this->runReconcile();

        $left = array_map(fn (WebhookReceipt $r) => $r->getFingerprint(), $this->em->getRepository(WebhookReceipt::class)->findAll());
        self::assertSame(['recent'], $left);
    }

    private function addEvent(string $ebId, string $start = '2027-01-10T09:00:00Z'): void
    {
        $startsAt = new \DateTimeImmutable($start);
        $this->em->persist(new Event($this->connectionA->getAccount(), $this->connectionA, $ebId, 'Workshop '.$ebId, $startsAt, $startsAt->modify('+8 hours')));
        $this->em->flush();
    }

    private function runReconcile(): int
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:eventbrite:reconcile'));
        $tester->execute([]);
        $this->em->clear();

        return $tester->getStatusCode();
    }
}
