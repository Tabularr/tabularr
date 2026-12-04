<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrScheduledRefreshes;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrRefreshPassGuard;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\TitleMoveWatch;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives the wait before a title folder move and the rescan after it over a scripted
 * command list, a scripted clock and a waiter that returns at once.
 */
#[AllowMockObjectsWithoutExpectations]
final class ServarrRefreshPassGuardTest extends TestCase
{
    private SpyLogger $logger;

    private ServarrCommandClient&MockObject $commands;

    private ServarrCommandWaiter&MockObject $waiter;

    private ServarrProcessor&MockObject $processor;

    private float $clock = 0.0;

    /** @var array{id: int, servarr_title_id: int, servarr_artist_id: null, foreign_album_id: null, connection_id: int}|null */
    private ?array $title = ['id' => 1, 'servarr_title_id' => 34, 'servarr_artist_id' => null, 'foreign_album_id' => null, 'connection_id' => 3];

    private ScanRequests $scanRequests = ScanRequests::App;

    private string $type = 'sonarr';

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
        $this->commands = $this->createMock(ServarrCommandClient::class);
        $this->waiter = $this->createMock(ServarrCommandWaiter::class);
        $this->processor = $this->createMock(ServarrProcessor::class);
    }

    public function testWaitsWhileAScheduledPassRunsThenWatchesFromTheNewestCommand(): void
    {
        $this->reads(
            self::refreshes(52, [self::pass(50, ServarrCommandStatus::Started)]),
            self::refreshes(55, [self::pass(50, ServarrCommandStatus::Completed)]),
        );
        $this->waiter->expects(self::once())->method('wait')
            ->with(self::anything(), self::pass(50, ServarrCommandStatus::Started), SettingsRegistry::SERVARR_REFRESH_PASS_WAIT_SECONDS)
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $watch = $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show']);

        self::assertSame([3 => 55], $watch->sinceCommandIds);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Info));
    }

    public function testAQueuedPassIsWaitedForToo(): void
    {
        $this->reads(
            self::refreshes(8, [self::pass(8, ServarrCommandStatus::Queued)]),
            self::refreshes(9, [self::pass(8, ServarrCommandStatus::Completed)]),
        );
        $this->waiter->expects(self::once())->method('wait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        self::assertSame([3 => 9], $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show'])->sinceCommandIds);
    }

    public function testNoRunningPassMovesAtOnce(): void
    {
        $this->reads(self::refreshes(9, [self::pass(4, ServarrCommandStatus::Completed)]));
        $this->waiter->expects(self::never())->method('wait');

        self::assertSame([3 => 9], $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show'])->sinceCommandIds);
    }

    public function testTwoTitlesOfOneConnectionWaitOnce(): void
    {
        $this->reads(self::refreshes(9, []));

        self::assertSame([3 => 9], $this->guard()->waitBeforeMove(['/media/Series/ANIME/One', '/media/Series/ANIME/Two'])->sinceCommandIds);
    }

    public function testATitleTheManagerDoesNotTrackWaitsForNothing(): void
    {
        $this->title = null;
        $this->commands->expects(self::never())->method('scheduledRefreshes');

        self::assertSame([], $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show'])->sinceCommandIds);
    }

    public function testAConnectionWithoutScanRequestsWaitsForNothing(): void
    {
        $this->scanRequests = ScanRequests::Off;
        $this->commands->expects(self::never())->method('scheduledRefreshes');

        self::assertSame([], $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show'])->sinceCommandIds);
    }

    public function testLidarrWaitsForNothing(): void
    {
        $this->type = 'lidarr';
        $this->commands->expects(self::never())->method('scheduledRefreshes');

        self::assertSame([], $this->guard()->waitBeforeMove(['/media/Music/Artist'])->sinceCommandIds);
    }

    public function testAPassStillRunningAtTheDeadlineCountsAsOneThatBeganDuringTheMove(): void
    {
        $this->reads(self::refreshes(60, [self::pass(50, ServarrCommandStatus::Started), self::pass(57, ServarrCommandStatus::Queued)]));
        $this->waiter->expects(self::once())->method('wait')->willReturnCallback(function (): Result {
            $this->clock += SettingsRegistry::SERVARR_REFRESH_PASS_WAIT_SECONDS;
            return Result::runtimeFailure('Sonarr command 50 (RefreshSeries) was still started after 3600 seconds.', LogLevel::Warning);
        });

        $watch = $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show']);

        self::assertSame([3 => 49], $watch->sinceCommandIds);
        self::assertStringContainsString('the move goes ahead', implode("\n", $this->logger->messagesAt(LogLevel::Info)));
    }

    public function testAnUnreadableQueueCountsEveryLaterPass(): void
    {
        $this->reads(Result::commandFailure('Could not read the command queue of Sonarr.', LogLevel::Notice));
        $this->waiter->expects(self::never())->method('wait');

        self::assertSame([3 => 0], $this->guard()->waitBeforeMove(['/media/Series/ANIME/Show'])->sinceCommandIds);
    }

    public function testRepairWaitsForAPassThatBeganDuringTheMoveThenRescansEachTitleOnce(): void
    {
        $this->reads(self::refreshes(61, [self::pass(50, ServarrCommandStatus::Completed), self::pass(60, ServarrCommandStatus::Started)]));
        $this->waiter->expects(self::once())->method('wait')
            ->with(self::anything(), self::pass(60, ServarrCommandStatus::Started), self::anything())
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $rescanned = [];
        $this->processor->expects(self::exactly(2))->method('rescan')->willReturnCallback(static function (string $path) use (&$rescanned): bool {
            $rescanned[] = $path;
            return true;
        });

        $this->guard()->repairAfterMove(new TitleMoveWatch([3 => 55]), ['/media/Series/ANIME/One', '/media/Series/ANIME/Two']);

        self::assertSame(['/media/Series/ANIME/One', '/media/Series/ANIME/Two'], $rescanned);
    }

    /** A rescan sent while the pass still runs loses to it, so the title is named in a warning. */
    public function testARepairWaitThatRunsOutWarnsByTitle(): void
    {
        $this->reads(self::refreshes(61, [self::pass(60, ServarrCommandStatus::Started)]));
        $this->waiter->expects(self::once())->method('wait')
            ->with(self::anything(), self::anything(), SettingsRegistry::SERVARR_REFRESH_PASS_REPAIR_WAIT_SECONDS)
            ->willReturn(Result::runtimeFailure('Sonarr command 60 (RefreshSeries) was still started after 14400 seconds.', LogLevel::Warning));
        $this->processor->expects(self::once())->method('rescan')->willReturn(true);

        $this->guard()->repairAfterMove(new TitleMoveWatch([3 => 55]), ['/media/Series/ANIME/Show']);

        $warnings = $this->logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('/media/Series/ANIME/Show was rescanned while Sonarr Main still ran scheduled RefreshSeries command 60', $warnings[0]);
    }

    public function testRepairRescansAtOnceWhenThePassHasAlreadyEnded(): void
    {
        $this->reads(self::refreshes(61, [self::pass(60, ServarrCommandStatus::Completed)]));
        $this->waiter->expects(self::never())->method('wait');
        $this->processor->expects(self::once())->method('rescan')->with('/media/Series/ANIME/Show')->willReturn(true);

        $this->guard()->repairAfterMove(new TitleMoveWatch([3 => 55]), ['/media/Series/ANIME/Show']);
    }

    public function testRepairLeavesTheTitleAloneWhenNoPassBeganDuringTheMove(): void
    {
        $this->reads(self::refreshes(61, [self::pass(50, ServarrCommandStatus::Completed)]));
        $this->processor->expects(self::never())->method('rescan');

        $this->guard()->repairAfterMove(new TitleMoveWatch([3 => 55]), ['/media/Series/ANIME/Show']);
    }

    public function testRepairSkipsAConnectionTheWatchDoesNotHold(): void
    {
        $this->commands->expects(self::never())->method('scheduledRefreshes');
        $this->processor->expects(self::never())->method('rescan');

        $this->guard()->repairAfterMove(new TitleMoveWatch([7 => 55]), ['/media/Series/ANIME/Show']);
    }

    public function testRepairWarnsWhenTheQueueCannotBeRead(): void
    {
        $this->reads(Result::commandFailure('Could not read the command queue of Sonarr.', LogLevel::Notice));
        $this->processor->expects(self::never())->method('rescan');

        $this->guard()->repairAfterMove(new TitleMoveWatch([3 => 55]), ['/media/Series/ANIME/Show']);

        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
    }

    /** @param Result<ServarrScheduledRefreshes> ...$answers */
    private function reads(Result ...$answers): void
    {
        $this->commands->method('scheduledRefreshes')->willReturnOnConsecutiveCalls(...array_values($answers));
    }

    /**
     * @param list<ServarrCommand> $passes
     * @return Result<ServarrScheduledRefreshes>
     */
    private static function refreshes(int $newest, array $passes): Result
    {
        return Result::successWithObject(new ServarrScheduledRefreshes($newest, $passes));
    }

    private static function pass(int $id, ServarrCommandStatus $status): ServarrCommand
    {
        return new ServarrCommand($id, 'RefreshSeries', $status);
    }

    private function guard(): ServarrRefreshPassGuard
    {
        $meta = ServarrTypeMeta::forType($this->type);
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(fn(string $path): ServarrContext => new ServarrContext(
            $meta,
            $path,
            'http://host',
            'api-key',
            3,
            'Sonarr Main',
            [],
            $this->scanRequests,
        ));
        $titles = self::createStub(MediaManagerSatelliteRepository::class);
        $titles->method('findTitleByPath')->willReturnCallback(fn(): Result => $this->title === null
            ? Result::success('No title found.', LogLevel::Debug)
            : Result::successWithArray($this->title));

        return new ServarrRefreshPassGuard(
            $this->logger,
            self::createStub(ResultHandler::class),
            $contexts,
            $titles,
            $this->commands,
            $this->waiter,
            $this->processor,
            fn(): float => $this->clock,
        );
    }
}
