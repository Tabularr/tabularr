<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Config;
use App\Core\Background\DeferredService;
use App\Core\Background\DutyServiceNotMade;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\MediaManagerChangeSinks;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\OwedRequest;
use App\MediaServer\Notify\OwedRequests;
use App\MediaServer\Notify\OwedScanDuty;
use App\MediaServer\Notify\RemovalLedger;
use App\MediaServer\Notify\RemovalLedgerContents;
use App\MediaServer\Notify\RemovalLedgers;
use App\MediaServer\Notify\RequestPacer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ThrowingOperation;

/** The background runner sends what a stopped run owed, one request a pass, and never waits for it. */
final class OwedScanDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;
    private SpyLogger $logger;
    private RecordingSleeper $sleeper;
    private SettableMonotonicClock $clock;

    /** @var list<string> */
    private array $sent = [];

    /** @var list<string> */
    private array $throws = [];

    private bool $serverAnswers = true;

    /** @var list<string> The title folders Sonarr and Radarr were asked to rescan. */
    private array $rescanned = [];

    private MediaManagerChangeSink $mediaManagers;

    /** The guard the duty asks the disk through, one that answers every question unless a test makes a share silent. */
    private UnreachableRootGuard $guard;

    protected function setUp(): void
    {
        $sink = self::createStub(MediaManagerChangeSink::class);
        $sink->method('afterInPlaceChange')->willReturnCallback(function (array $paths): void {
            foreach ($paths as $path) {
                $this->rescanned[] = \App\Core\Utils\Cast::toString($path);
            }
        });
        $this->mediaManagers = $sink;
        $this->directory = $this->createTemporaryDirectory('owed-scans');
        $this->logger = new SpyLogger();
        $this->sleeper = new RecordingSleeper();
        $this->clock = new SettableMonotonicClock();
        $this->guard = ProbeGuardFactory::probesEverything();
    }

    private function ledgers(): RemovalLedgers
    {
        return new RemovalLedgers($this->directory . '/owed', $this->logger);
    }

    /** Leaves a ledger behind, as a run does that is stopped. */
    private function stoppedRun(string ...$held): void
    {
        $ledger = $this->ledgers()->start();
        self::assertInstanceOf(RemovalLedger::class, $ledger);
        foreach ($held as $key) {
            $ledger->held('plex', $key);
        }
        $ledger->release();
        foreach (glob($this->directory . '/owed/*') ?: [] as $file) {
            touch($file, time() - 60);
        }
    }

    private function duty(int $gapMs = 1000): OwedScanDuty
    {
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('requestsOwedBy')->willReturnCallback(fn(RemovalLedgerContents $contents): OwedRequests => new OwedRequests(array_map(
            fn(array $held): OwedRequest => new OwedRequest('http://plex', $held['connectionId'], $held['key'], function () use ($held): null {
                $this->sent[] = $held['key'];
                if (in_array($held['key'], $this->throws, true)) {
                    (new ThrowingOperation())();
                }

                return null;
            }),
            $contents->held,
        ), $this->serverAnswers));
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($gapMs);

        return new OwedScanDuty($this->ledgers(), $notifier, new RequestPacer($this->directory . '/pacing', $this->logger, $this->sleeper->now(...), $this->sleeper->sleep(...)), $config, $this->clock, $this->logger, $this->mediaManagers, $this->guard);
    }

    private static function pass(OwedScanDuty $duty): void
    {
        self::assertFalse($duty->tick()->isFailure());
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->directory . '/owed/*') ?: [];
    }

    public function testEachRequestLeavesOnceWithTheGapBetweenThem(): void
    {
        $this->stoppedRun('section 7', 'section 8');
        $duty = $this->duty();

        self::pass($duty);
        self::assertSame(['section 7'], $this->sent);
        self::pass($duty);
        self::assertSame(['section 7'], $this->sent, 'the gap has not passed');
        self::assertSame(1, $duty->secondsUntilNextTick());
        $this->sleeper->advanceMilliseconds(1000);
        self::pass($duty);
        self::assertSame(['section 7', 'section 8'], $this->sent);
        self::assertSame([], $this->sleeper->sleeps, 'the runner never waits');
        self::assertSame([], $this->files());

        $this->clock->advance(60.0);
        self::pass($duty);
        self::pass($this->duty());
        self::assertSame(['section 7', 'section 8'], $this->sent);
    }

    /** The next runner sends what the last one did not, and nothing a second time. */
    public function testARunnerThatEndsLeavesTheRestToTheNext(): void
    {
        $this->stoppedRun('section 7', 'section 8');
        $duty = $this->duty();
        self::pass($duty);
        $duty->shutdown();
        $duty->shutdown();
        foreach ($this->files() as $file) {
            touch($file, time() - 60);
        }
        $this->sleeper->advanceMilliseconds(1000);

        self::pass($this->duty());

        self::assertSame(['section 7', 'section 8'], $this->sent);
        self::assertSame([], $this->files());
    }

    public function testARequestThatFailsIsNotSentAgainAndDoesNotStopTheNext(): void
    {
        $this->throws = ['section 7'];
        $this->stoppedRun('section 7', 'section 8');
        $duty = $this->duty(0);

        self::pass($duty);
        self::pass($duty);

        self::assertSame(['section 7', 'section 8'], $this->sent);
        self::assertSame(['Notification failed for http://plex: offline'], $this->logger->messagesAt(LogLevel::Error));
    }

    public function testALedgerThatCannotBeReadIsNotReadForever(): void
    {
        $this->stoppedRun('section 7');
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('requestsOwedBy')->willThrowException(new \RuntimeException('unreadable'));
        $duty = new OwedScanDuty($this->ledgers(), $notifier, new RequestPacer($this->directory . '/pacing', $this->logger), self::createStub(Config::class), $this->clock, $this->logger, $this->mediaManagers, $this->guard);

        self::pass($duty);

        self::assertSame([], $this->files());
        self::assertSame(['What a stopped run owed a media server was not sent: unreadable'], $this->logger->messagesAt(LogLevel::Error));
    }

    /**
     * What sends the requests is made when a ledger first waits. When it cannot be made, the ledger
     * is let go with what it owes, and the duty made after it sends that.
     */
    public function testALedgerWaitsWhileWhatSendsItsRequestsCannotBeMade(): void
    {
        $this->stoppedRun('section 7');
        $attempts = 0;
        $sinks = $this->mediaManagers;
        $this->mediaManagers = DeferredService::of(MediaManagerChangeSinks::class, static function () use (&$attempts, $sinks): MediaManagerChangeSinks {
            if (++$attempts === 1) {
                (new ThrowingOperation())();
            }

            return new MediaManagerChangeSinks($sinks);
        });

        $heard = null;
        try {
            self::pass($this->duty());
            // @phpstan-ignore catch.swallowedException (the test reads the failure it caught)
        } catch (DutyServiceNotMade $failure) {
            $heard = $failure;
        }
        self::assertSame('offline', $heard?->getMessage(), 'The runner hears that the duty could not be made.');
        self::assertCount(1, $this->files());
        self::assertSame([], $this->sent);

        self::pass($this->duty());

        self::assertSame(['section 7'], $this->sent);
        self::assertSame([], $this->files());
    }

    /** A run stopped with the whole machine is looked at before the media server is up again. */
    public function testAServerThatDoesNotAnswerIsAskedAgainAfterFiveMinutes(): void
    {
        $this->serverAnswers = false;
        $this->stoppedRun('section 7');
        $duty = $this->duty();
        self::pass($duty);
        self::assertSame([], $this->sent);
        self::assertCount(1, $this->files());
        self::assertCount(1, $this->ledgers()->abandoned(), 'the lock is given up');

        $this->serverAnswers = true;
        $this->clock->advance(299.0);
        self::pass($duty);
        self::assertSame([], $this->sent);
        $this->clock->advance(15.0);
        self::pass($duty);

        self::assertSame(['section 7'], $this->sent);
        self::assertSame([], $this->files());
    }

    /** What can be sent is sent then, and the file goes. */
    public function testAServerThatDoesNotAnswerIsAskedForAnHour(): void
    {
        $this->serverAnswers = false;
        $this->stoppedRun('section 7');
        $duty = $this->duty();
        for ($seconds = 0; $seconds < 3600; $seconds += 300) {
            self::pass($duty);
            self::assertSame([], $this->sent, $seconds . ' s');
            $this->clock->advance(300.0);
        }

        self::pass($duty);

        self::assertSame(['section 7'], $this->sent);
        self::assertSame([], $this->files());
    }

    /** A title folder that holds a file, as one does that a stopped run moved only part of. */
    private function holdingAFile(string $name): string
    {
        $folder = $this->directory . '/media/' . $name;
        mkdir($folder . '/Season 01', 0777, true);
        file_put_contents($folder . '/Season 01/e2.mkv', '');

        return $folder;
    }

    /** Leaves the ledger of a stopped run that wrote down these moves, and runs the duty over it. */
    private function rescansOf(callable $write): void
    {
        $ledger = $this->ledgers()->start();
        self::assertInstanceOf(RemovalLedger::class, $ledger);
        $write($ledger);
        $ledger->release();
        foreach ($this->files() as $file) {
            touch($file, time() - 60);
        }
        $duty = $this->duty(0);
        for ($pass = 0; $pass < 3; $pass++) {
            self::pass($duty);
        }
        self::assertSame([], $this->files());
    }

    /**
     * Sonarr or Radarr is asked to rescan each title folder a stopped run moved part of a title out
     * of, and the folder the files went to, once each, and not for a move Sonarr or Radarr made, as
     * the finished run asks them.
     */
    public function testSonarrAndRadarrRescanTheTitlesAStoppedRunMovedFilesOutOfAndInto(): void
    {
        $outside = $this->holdingAFile('outside/One');
        $two = $this->holdingAFile('tv/Two');
        $three = $this->holdingAFile('tv/Three');
        $one = $this->directory . '/media/tv/One';

        $this->rescansOf(static function (RemovalLedger $ledger) use ($outside, $two, $three, $one): void {
            $ledger->moving($outside, $one, true, true);
            $ledger->moving($two, $one, false, true);
            $ledger->moving($three, $one . 'Four', false, false);
        });

        // A title moved in part keeps its old path in Sonarr, so it is rescanned there and sees
        // its files gone.
        self::assertSame([$outside, $one, $two], $this->rescanned);
    }

    /**
     * A title whose files a stopped run changed in place and did not ask about, as a series left between two
     * seasons, is rescanned by Sonarr or Radarr in its folder, once, and a title the run told them of already,
     * or one the run asked no media manager about, is not.
     */
    public function testSonarrAndRadarrRescanATitleAStoppedRunChangedInPlace(): void
    {
        $series = $this->holdingAFile('tv/Series');
        $told = $this->holdingAFile('tv/Told');
        $notAsked = $this->holdingAFile('tv/NotAsked');

        $this->rescansOf(static function (RemovalLedger $ledger) use ($series, $told, $notAsked): void {
            $ledger->changedInPlace($series, true);
            $ledger->changedInPlace($series, true);
            $ledger->changedInPlace($told, true);
            $ledger->mediaManagersTold([$told]);
            $ledger->changedInPlace($notAsked, false);
        });

        self::assertSame([$series], $this->rescanned);
    }

    /**
     * A title folder a stopped run moved every file out of is told through its new folder, as
     * {@see \App\Tasks\System\StoppedMoveTitles} tells it, so the duty asks for no rescan of it,
     * and none of the folder Sonarr would read as empty.
     */
    public function testATitleAStoppedRunMovedWholeIsNotRescanned(): void
    {
        $left = $this->directory . '/media/tv/Left';
        mkdir($left . '/Season 01', 0777, true);

        $this->rescansOf(fn(RemovalLedger $ledger) => $ledger->moving($left, $this->directory . '/media/foreign/Left', true, true));

        self::assertSame([], $this->rescanned);
    }

    /**
     * A run killed in the middle of a batch wrote the title folders of the whole batch down, and a title
     * none of whose files left its folder was not changed, so it is asked about nowhere, while a title one
     * of whose files moved is.
     */
    public function testATitleABatchWroteDownButNeverMovedIsNotRescanned(): void
    {
        $moved = $this->holdingAFile('tv/Moved');
        $stayed = $this->holdingAFile('tv/Stayed');
        $movedTo = $this->directory . '/media/foreign/Moved';
        mkdir($movedTo . '/Season 01', 0777, true);
        file_put_contents($moved . '/Season 01/e1.mkv', '');

        $this->rescansOf(function (RemovalLedger $ledger) use ($moved, $stayed, $movedTo): void {
            $ledger->planned([
                ['from' => $moved, 'to' => $movedTo, 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$moved/Season 01/e1.mkv", "$movedTo/Season 01/e1.mkv"], ["$moved/Season 01/e2.mkv", "$movedTo/Season 01/e2.mkv"]]],
                ['from' => $stayed, 'to' => $this->directory . '/media/foreign/Stayed', 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$stayed/Season 01/e2.mkv", $this->directory . '/media/foreign/Stayed/Season 01/e2.mkv']]],
            ]);
            self::assertTrue(rename("$moved/Season 01/e1.mkv", "$movedTo/Season 01/e1.mkv"));
        });

        self::assertSame([$moved, $movedTo], $this->rescanned);
    }

    /**
     * A title folder whose file records the run kept is rescanned by Finish Stopped Renames before it
     * gives them back, so the duty asks only for the folder a title moved in part left.
     */
    public function testATitleFolderFinishStoppedRenamesRescansIsNotRescannedAgain(): void
    {
        $renamed = $this->holdingAFile('tv/Renamed');
        $left = $this->holdingAFile('tv/Left');
        $held = $this->holdingAFile('tv/Held');

        $this->rescansOf(static function (RemovalLedger $ledger) use ($renamed, $left, $held): void {
            $ledger->recordsKept($renamed);
            $ledger->moving($renamed, $renamed, false, true);
            $ledger->recordsKept($held);
            $ledger->moving($left, $held, false, true);
        });

        self::assertSame([$left], $this->rescanned);
    }

    /**
     * A stopped move into a share that does not answer is left for the next look, and the duty asks the
     * share only through the guard, so the background runner goes on with its other duties rather than
     * wait on a hard mount. Once the share answers, the titles the run moved are rescanned.
     */
    public function testAStoppedMoveIntoASilentShareWaitsWithoutTheRunnerReadingTheShare(): void
    {
        $share = '//nas882/media';
        $from = $this->holdingAFile('tv/Moved');
        $to = $share . '/tv/Moved';
        $disk = new InProcessDiskQuestions();
        $this->guard = ProbeGuardFactory::silentShare($share, $disk);

        $ledger = $this->ledgers()->start();
        self::assertInstanceOf(RemovalLedger::class, $ledger);
        $ledger->planned([['from' => $from, 'to' => $to, 'arrived' => true, 'asksMediaManagers' => true, 'files' => [["$from/Season 01/e1.mkv", "$to/Season 01/e1.mkv"]]]]);
        $ledger->release();
        foreach ($this->files() as $file) {
            touch($file, time() - 60);
        }
        $duty = $this->duty(0);
        for ($pass = 0; $pass < 3; $pass++) {
            self::pass($duty);
        }

        self::assertSame([], $this->rescanned, 'Nothing is asked about a run whose share gave no answer.');
        self::assertCount(1, $this->files(), 'The run is left for the next look.');
        self::assertContains($share, $disk->asked, 'The share is asked through the guard, from a child.');
        self::assertSame(['What a stopped run owed a media server, Sonarr, or Radarr waits until the share it moved files on answers again.'], $this->logger->messagesAt(LogLevel::Notice));

        $this->guard = ProbeGuardFactory::probesEverything();
        $this->clock->advance(16.0);
        $duty = $this->duty(0);
        for ($pass = 0; $pass < 5; $pass++) {
            self::pass($duty);
        }

        self::assertSame([$from, $to], $this->rescanned, 'The share answers, so the title the run moved in part is rescanned.');
    }

    /** A title the run told Sonarr and Radarr of before it was stopped is not rescanned again. */
    public function testATitleTheRunToldSonarrAndRadarrOfIsNotRescannedAgain(): void
    {
        $one = $this->holdingAFile('tv/One');
        $two = $this->holdingAFile('tv/Two');

        $this->rescansOf(function (RemovalLedger $ledger) use ($one, $two): void {
            $ledger->moving($one, $this->directory . '/media/foreign/One', false, true);
            $ledger->moving($two, $this->directory . '/media/foreign/Two', false, true);
            $ledger->mediaManagersTold([$one]);
        });

        self::assertSame([$two, $this->directory . '/media/foreign/Two'], $this->rescanned);
    }

    public function testARunThatOwedNothingLeavesNothing(): void
    {
        $this->stoppedRun();

        self::pass($this->duty());

        self::assertSame([], $this->files());
        self::assertSame([], $this->sent);
    }

    public function testItLooksAgainAfterAQuarterOfAMinute(): void
    {
        $duty = $this->duty();
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::pass($duty);
        self::assertSame(15, $duty->secondsUntilNextTick());
        $this->stoppedRun('section 7');
        self::pass($duty);
        self::assertSame([], $this->sent);

        $this->clock->advance(15.0);
        self::pass($duty);

        self::assertSame(['section 7'], $this->sent);
    }
}
