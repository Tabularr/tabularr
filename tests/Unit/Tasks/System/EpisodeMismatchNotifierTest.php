<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryWrite;
use App\Notifications\NotificationFlusher;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationSubscription;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use App\Tasks\System\EpisodeMismatchNotifier;
use App\Tasks\System\MediaServersReadAgain;
use PHPUnit\Framework\TestCase;

/**
 * One event per media server for the files no event has named, kept before its files count as
 * named, and none while nobody asks for it.
 */
final class EpisodeMismatchNotifierTest extends TestCase
{
    /** @var list<string> What was written, in order. */
    private array $steps = [];

    private bool $writeFails = false;

    private ?MediaServersReadAgain $readAgain = null;

    public function testEachServersFilesAreOneEventKeptBeforeTheyCountAsNamed(): void
    {
        $outbox = $this->outbox(true);
        $this->notifier($outbox, $this->shown())->notify();

        self::assertSame([
            'assign',
            'keep A: Plex shows the wrong episode for 2 files and no episode for 2 files: Some Show S01E01, Some Show S01E02, Some Show S01E03, and 1 more.',
            'announced A',
            'keep B: Emby shows the wrong episode for 1 file: Some Show S01E01.',
            'announced B',
        ], $this->steps);
        self::assertSame([[], 0], $outbox->drain(), 'Nothing waits in memory.');
    }

    public function testAnEventThatIsNotKeptNamesNoFile(): void
    {
        $this->writeFails = true;
        $this->notifier($this->outbox(true), $this->shown())->notify();

        self::assertSame(['assign'], array_values(array_filter($this->steps, static fn(string $step): bool => !str_starts_with($step, 'keep'))));
    }

    /** Metadata Matches counts a server again whether or not a target asks. */
    public function testAServerTurnedOnIsJudgedFirstWithOrWithoutATarget(): void
    {
        $readAgain = $this->createMock(MediaServersReadAgain::class);
        $readAgain->expects(self::exactly(2))->method('judge')->with(['plex-2'], '2026-11-25 08:00:00');
        $this->readAgain = $readAgain;

        $this->notifier($this->outbox(false), $this->shown())->notify(['plex-2'], '2026-11-25 08:00:00');
        $this->notifier($this->outbox(true), $this->shown())->notify(['plex-2'], '2026-11-25 08:00:00');
    }

    public function testNothingIsReadWhileNoTargetAsks(): void
    {
        $this->notifier($this->outbox(false), $this->shown())->notify();

        self::assertSame([], $this->steps);
    }

    private function shown(): ShownEpisodeRepository
    {
        $shown = self::createStub(ShownEpisodeRepository::class);
        $shown->method('assignEvents')->willReturnCallback(function (): Result {
            $this->steps[] = 'assign';

            return Result::successWithInt(5);
        });
        $shown->method('unannounced')->willReturn(Result::successWithArray([
            ['eventId' => 'A', 'server' => 'Plex', 'another' => 2, 'unmatched' => 2, 'titles' => 1],
            ['eventId' => 'B', 'server' => 'Emby', 'another' => 1, 'unmatched' => 0, 'titles' => 1],
        ]));
        $shown->method('page')->willReturnCallback(static fn(array $kinds, int $limit, int $offset, ?int $titleId, ?string $eventId): Result => Result::successWithArray($eventId === 'A'
            ? [self::row(1, 2, 'Plex', ShownEpisodeKind::Another, 1), self::row(2, 2, 'Plex', ShownEpisodeKind::Another, 2), self::row(3, 2, 'Plex', ShownEpisodeKind::Unmatched, 3)]
            : [self::row(5, 9, 'Emby', ShownEpisodeKind::Another, 1)]));
        $shown->method('announced')->willReturnCallback(function (array $kinds, string $eventId): Result {
            $this->steps[] = 'announced ' . $eventId;

            return Result::successWithInt(1);
        });

        return $shown;
    }

    private function notifier(NotificationOutbox $outbox, ShownEpisodeRepository $shown): EpisodeMismatchNotifier
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('all')->willReturn(Result::successWithArray([new NotificationTarget(1, 'Hook', WebhookTargetModule::KIND, true, [], [], [], null, null, '', '')]));
        $targets->method('enabledSubscriptions')->willReturn(Result::successWithArray([new NotificationSubscription(1, 'episode.mismatch', [])]));
        $deliveries = self::createStub(NotificationDeliveryRepository::class);
        $deliveries->method('insertDrafts')->willReturnCallback(function (array $drafts): Result {
            foreach ($drafts as $draft) {
                self::assertInstanceOf(NotificationDeliveryDraft::class, $draft);
                $this->steps[] = 'keep ' . $draft->eventId . ': ' . Cast::toString(Json::decodeObjectOrEmpty($draft->body)['message'] ?? '');
            }

            return $this->writeFails ? Result::databaseFailure('Locked.') : Result::successWithObject(new NotificationDeliveryWrite(count($drafts), [], 0));
        });
        $payloads = self::createStub(NotificationPayloads::class);
        $payloads->method('render')->willReturn(Result::successWithArray([]));
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(Result::successWithBool(true));
        $types = new NotificationTargetTypes([WebhookTargetModule::class], [WebhookTargetSender::class => new WebhookTargetSender()]);

        return new EpisodeMismatchNotifier(
            $outbox,
            new NotificationFlusher($outbox, $targets, $deliveries, $payloads, $launcher, $types, $handler, $logger),
            $shown,
            $this->readAgain ?? self::createStub(MediaServersReadAgain::class),
            $config,
            $handler,
        );
    }

    private function outbox(bool $wanted): NotificationOutbox
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('isWanted')->willReturn($wanted);

        return new NotificationOutbox($targets);
    }

    private static function row(int $id, int $connectionId, string $server, ShownEpisodeKind $kind, int $number): ShownEpisodeRow
    {
        return new ShownEpisodeRow($id, 1, 'Some Show', 2024, 'plex', $server, $connectionId, '7', (string) $id, $kind, 1, $number, 'A', 'B', null, '2026-11-24 12:00:00');
    }
}
