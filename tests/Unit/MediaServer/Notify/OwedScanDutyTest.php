<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Config;
use App\Core\Models\LogLevel;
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

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('owed-scans');
        $this->logger = new SpyLogger();
        $this->sleeper = new RecordingSleeper();
        $this->clock = new SettableMonotonicClock();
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

        return new OwedScanDuty($this->ledgers(), $notifier, new RequestPacer($this->directory . '/pacing', $this->logger, $this->sleeper->now(...), $this->sleeper->sleep(...)), $config, $this->clock, $this->logger);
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
        $duty = new OwedScanDuty($this->ledgers(), $notifier, new RequestPacer($this->directory . '/pacing', $this->logger), self::createStub(Config::class), $this->clock, $this->logger);

        self::pass($duty);

        self::assertSame([], $this->files());
        self::assertSame(['What a stopped run owed a media server was not sent: unreadable'], $this->logger->messagesAt(LogLevel::Error));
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
