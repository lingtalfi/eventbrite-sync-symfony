<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Event;
use App\Entity\EventbriteConnection;
use App\Entity\WebhookReceipt;
use App\Eventbrite\EventbriteClient;
use App\Eventbrite\Exception\EventbriteNotFound;
use App\Eventbrite\Exception\EventbritePermissionLost;
use App\Eventbrite\Exception\EventbriteTemporaryError;
use App\Sync\RegistrationSync;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Safety net for lost webhooks: re-reads the attendees of current events, page by page,
 * and upserts them. Run from cron (or the Symfony Scheduler). Webhooks give speed, this gives
 * reliability. One failing event or connection never stops the others.
 */
#[AsCommand(name: 'app:eventbrite:reconcile', description: 'Re-read attendees of active events from Eventbrite')]
final class ReconcileCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EventbriteClient $eventbrite,
        private readonly RegistrationSync $sync,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $eventbriteLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days-back', null, InputOption::VALUE_REQUIRED, 'Include events that ended this many days ago', '7');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = $this->clock->now();
        $since = $now->modify(\sprintf('-%d days', (int) $input->getOption('days-back')));
        $failures = 0;

        $connections = $this->em->getRepository(EventbriteConnection::class)->findBy(['active' => true]);
        foreach ($connections as $connection) {
            $events = $this->em->createQueryBuilder()
                ->select('e')->from(Event::class, 'e')
                ->where('e.connection = :c AND e.endsAt >= :since')
                ->orderBy('e.startsAt', 'ASC')
                ->setParameter('c', $connection)
                ->setParameter('since', $since)
                ->getQuery()->getResult();

            foreach ($events as $event) {
                try {
                    $count = $this->reconcileEvent($connection, $event);
                    $io->writeln(\sprintf('connection %d, event %s: %d attendees', $connection->getId(), $event->getEbEventId(), $count));
                } catch (EventbriteNotFound|EventbritePermissionLost|EventbriteTemporaryError $e) {
                    ++$failures;
                    $this->eventbriteLogger->warning('Reconciliation failed for event', [
                        'connection' => $connection->getId(),
                        'eb_event' => $event->getEbEventId(),
                        'reason' => $e::class,
                    ]);
                    $io->warning(\sprintf('connection %d, event %s: %s', $connection->getId(), $event->getEbEventId(), $e->getMessage()));
                }
            }

            $connection->markSynced($now);
            $this->em->flush();
        }

        // Webhook receipts only serve replay detection: drop the ones older than a day.
        $this->em->createQueryBuilder()
            ->delete(WebhookReceipt::class, 'r')
            ->where('r.receivedAt < :before')
            ->setParameter('before', $now->modify('-1 day'))
            ->getQuery()->execute();

        return 0 === $failures ? Command::SUCCESS : Command::FAILURE;
    }

    private function reconcileEvent(EventbriteConnection $connection, Event $event): int
    {
        $count = 0;
        $continuation = null;
        do {
            $page = $this->eventbrite->get(
                $connection,
                \sprintf('/v3/events/%s/attendees/', $event->getEbEventId()),
                null === $continuation ? [] : ['continuation' => $continuation],
            );
            foreach (\is_array($page['attendees'] ?? null) ? $page['attendees'] : [] as $attendee) {
                $this->sync->upsertAttendee($connection, $attendee);
                ++$count;
            }
            $this->em->flush();

            $pagination = \is_array($page['pagination'] ?? null) ? $page['pagination'] : [];
            $continuation = ($pagination['has_more_items'] ?? false) ? (string) ($pagination['continuation'] ?? '') : null;
        } while (null !== $continuation && '' !== $continuation);

        return $count;
    }
}
