<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Core\Models\LogLevel;
use App\MediaServer\Notify\RequestPacer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ThrowingOperation;

/**
 * The gap arithmetic and the lock file, with the clock and the sleep both faked.
 *
 * Every duration here is exact because {@see RecordingSleeper} makes the pacer's own wait
 * the thing that moves the clock. Nothing sleeps for real. The lock files are real: they
 * are the mechanism that carries the gap between task workers, so faking them would leave
 * the interesting half untested.
 */
final class RequestPacerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('request-pacer') . '/request-pacer';
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->directory . '/' . $entry);
            }
        }
    }

    /** A caller that must not wait is told to come back. */
    public function testPacingNowRunsOnlyOnceTheGapHasPassed(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);
        $ran = 0;
        $run = static function () use (&$ran): void {
            $ran++;
        };

        self::assertTrue($pacer->paceNow('plex', 1000, $run));
        self::assertFalse($pacer->paceNow('plex', 1000, $run));
        self::assertTrue($pacer->paceNow('jellyfin', 1000, $run));
        $clock->advanceMilliseconds(1000);
        self::assertTrue($pacer->paceNow('plex', 1000, $run));
        self::assertTrue($pacer->paceNow('plex', 0, $run), 'off means no gap');

        self::assertSame(4, $ran);
        self::assertSame([], $clock->sleeps);
    }

    /** Another process's request is under way, and waiting for it would be waiting. */
    public function testPacingNowDoesNotWaitForAnotherProcess(): void
    {
        $clock = new RecordingSleeper();
        $this->pacer($clock)->paceNow('plex', 1000, static function (): void {});
        $clock->advanceMilliseconds(5000);
        $handle = fopen((string) (glob($this->directory . '/*.lock') ?: [])[0], 'c+');
        self::assertIsResource($handle);
        flock($handle, LOCK_EX);

        self::assertFalse($this->pacer($clock)->paceNow('plex', 1000, static function (): void {
            self::fail('The lock is held.');
        }));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
        fclose($handle);
    }

    public function testPacingNowKeepsTheGapWithinTheProcessWithoutALock(): void
    {
        $clock = new RecordingSleeper();
        file_put_contents($this->directory, 'a file where the folder goes');
        $pacer = $this->pacer($clock, $this->directory . '/below');

        self::assertTrue($pacer->paceNow('plex', 1000, static function (): void {}));
        self::assertFalse($pacer->paceNow('plex', 1000, static function (): void {}));
        $clock->advanceMilliseconds(1000);
        self::assertTrue($pacer->paceNow('plex', 1000, static function (): void {}));
        self::assertSame([], $clock->sleeps);
        unlink($this->directory);
    }

    private function pacer(RecordingSleeper $clock, ?string $directory = null): RequestPacer
    {
        return new RequestPacer(
            $directory ?? $this->directory,
            $this->logger,
            $clock->now(...),
            $clock->sleep(...),
        );
    }

    private function lockPath(string $key): string
    {
        return $this->directory . '/' . sha1($key) . '.lock';
    }

    /** @return callable(): void */
    private function noop(): callable
    {
        return static function (): void {};
    }

    public function testTheFirstRequestForAKeyRunsWithoutWaiting(): void
    {
        $clock = new RecordingSleeper();
        $ran = 0;

        $waited = $this->pacer($clock)->pace('plex', 1000, static function () use (&$ran): void {
            $ran++;
        });

        self::assertSame(1, $ran, 'The operation is the point; a pacer that never runs it paces nothing.');
        self::assertSame([], $clock->sleeps);
        self::assertSame(0, $waited);
    }

    public function testASecondRequestWaitsOutOnlyWhatIsLeftOfTheGap(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);

        $pacer->pace('plex', 1000, $this->noop());
        $clock->advanceMilliseconds(200);
        $waited = $pacer->pace('plex', 1000, $this->noop());

        self::assertSame([800_000], $clock->sleeps);
        self::assertSame(800_000, $waited, 'pace() reports what it actually spent, so the caller can log it.');
    }

    public function testAGapAlreadyServedByElapsedTimeCostsNothing(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);

        $pacer->pace('plex', 1000, $this->noop());
        $clock->advanceMilliseconds(1500);

        self::assertSame(0, $pacer->pace('plex', 1000, $this->noop()));
        self::assertSame([], $clock->sleeps);
    }

    /**
     * The gap starts when the previous request FINISHED, not when it started.
     *
     * Measured from the start instead, a request that itself took 400ms would have 400ms
     * of its successor's gap already credited to it. So the server would get the next
     * one 600ms after being freed, not the full second the user asked for. The distinction
     * only shows up on a slow server, which is the one this feature exists for.
     */
    public function testTheGapRunsFromWhenTheRequestFinished(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);

        $pacer->pace('plex', 1000, static function () use ($clock): void {
            $clock->advanceMilliseconds(400);
        });
        $pacer->pace('plex', 1000, $this->noop());

        self::assertSame([1_000_000], $clock->sleeps);
    }

    public function testAZeroGapNeverWaits(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);
        $ran = 0;
        $count = static function () use (&$ran): void {
            $ran++;
        };

        // The reported wait must be exactly 0, not merely falsy: the notifier SUMS these
        // and logs a pacing line when the total is positive, so a non-zero here would
        // announce a wait that never happened on the one setting that means "do not wait".
        self::assertSame(0, $pacer->pace('plex', 0, $count));
        self::assertSame(0, $pacer->pace('plex', 0, $count));

        self::assertSame([], $clock->sleeps);
        self::assertSame(2, $ran, 'Off is not the same as silent.');
    }

    /**
     * A gap of 0 takes no lock and writes no file.
     *
     * Not an optimization. The lock is held across the request, so a pacer that still took
     * it at 0 would serialize every worker's requests to that server. Putting a queue in
     * front of the one setting whose meaning is "do not queue these". The file's absence is
     * how that is observable from outside.
     */
    public function testAZeroGapTakesNoLockAndLeavesNoFile(): void
    {
        $clock = new RecordingSleeper();

        $this->pacer($clock)->pace('plex', 0, $this->noop());

        self::assertFileDoesNotExist($this->lockPath('plex'));
        self::assertDirectoryDoesNotExist($this->directory);
    }

    /**
     * A negative gap is not reachable through the settings form, whose minimum is 0. It is
     * reachable through a hand-edited database row, and a negative sleep is a TypeError.
     */
    public function testANegativeGapIsTreatedAsNoGapRatherThanFailing(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);

        $pacer->pace('plex', -500, $this->noop());
        $pacer->pace('plex', -500, $this->noop());

        self::assertSame([], $clock->sleeps);
    }

    /**
     * Two media servers are two separate machines with two separate queues. Pacing them
     * against each other would halve the throughput of both for no one's benefit.
     */
    public function testEachKeyIsPacedIndependently(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);

        $pacer->pace('plex', 1000, $this->noop());
        $pacer->pace('jellyfin', 1000, $this->noop());
        self::assertSame([], $clock->sleeps, 'A different key has no previous request to wait behind.');

        $pacer->pace('plex', 1000, $this->noop());
        self::assertSame([1_000_000], $clock->sleeps);
    }

    /**
     * The whole reason the instant lives in a file: two task workers notifying one
     * server must queue behind each other.
     *
     * Two pacers over one directory stand in for two processes. They share nothing else,
     * exactly as `bin/task-worker.php` instances do. With the timing held on the instance
     * the second one has no previous request to wait behind and fires immediately, which
     * is the flood this feature exists to prevent.
     */
    public function testTwoPacersOverOneDirectoryPaceAsOne(): void
    {
        $clock = new RecordingSleeper();
        $first = $this->pacer($clock);
        $second = $this->pacer($clock);

        $first->pace('plex', 1000, $this->noop());
        $clock->advanceMilliseconds(300);
        $waited = $second->pace('plex', 1000, $this->noop());

        self::assertSame([700_000], $clock->sleeps);
        self::assertSame(700_000, $waited);
    }

    /**
     * A request that failed still occupied the server, and a failing server is the one
     * least able to take the next request immediately. The finish instant is recorded in a
     * `finally` for that reason, and the exception still reaches the caller.
     */
    public function testAThrownRequestStillStartsTheGapAndStillPropagates(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock);
        $exploding = new ThrowingOperation();

        $this->expectException(RuntimeException::class);

        // `finally` rather than `catch`: the exception has to keep going. A pacer that
        // swallowed it would turn a failed notification into a silent success, and this
        // still runs while it is in flight.
        try {
            $pacer->pace('plex', 1000, $exploding);
        } finally {
            self::assertSame(1, $exploding->calls);
            self::assertSame(
                (string) $clock->now(),
                trim((string) file_get_contents($this->lockPath('plex'))),
                'The failed request wrote its finish instant, so the next worker waits behind it too.',
            );
            $pacer->pace('plex', 1000, $this->noop());
            self::assertSame([1_000_000], $clock->sleeps);
        }
    }

    /**
     * The lock is held across the wait AND the request. One request per server in
     * flight machine-wide, but it must not outlive `pace()`.
     *
     * A handle left locked would stall every later notification to that server until the
     * worker exited, turning a pacing feature into an outage.
     */
    public function testTheLockIsReleasedOncePaceReturns(): void
    {
        $clock = new RecordingSleeper();

        $this->pacer($clock)->pace('plex', 1000, $this->noop());

        $handle = fopen($this->lockPath('plex'), 'c+');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'The pacer still holds the lock.');
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * The property: the lock is held WHILE the request runs, so one
     * request per server is in flight machine-wide.
     *
     * Releasing it after the wait and before the request would keep every published
     * duration intact. The gaps still measure, two pacers still queue, the file still
     * carries the instant, and lose the entire point. Two workers would each wait their
     * turn and then fire together.
     *
     * The probe is a second handle in this same process, which is exactly what makes it a
     * valid test: `flock()` is per handle, not per process, on both platforms. That is
     * also why {@see RequestPacer::pace()} carries its re-entrancy warning. This test
     * deliberately performs the non-blocking half of the deadlock it describes.
     */
    public function testTheLockIsHeldWhileTheRequestRuns(): void
    {
        $clock = new RecordingSleeper();
        $ran = 0;

        $this->pacer($clock)->pace('plex', 1000, function () use (&$ran): void {
            $ran++;

            $probe = fopen($this->lockPath('plex'), 'c+');
            self::assertIsResource($probe);
            self::assertFalse(
                flock($probe, LOCK_EX | LOCK_NB),
                'The lock was free while the request was in flight, so another task worker '
                . 'could have sent its own request alongside this one.',
            );
            fclose($probe);
        });

        self::assertSame(1, $ran, 'The request never ran, so the assertion inside it never happened.');
    }

    /**
     * A clock correction, or a file written by a host that disagrees about the time, makes
     * the stored instant later than now. There is nothing trustworthy to subtract, so the
     * whole gap is waited rather than none of it. Erring towards the setting the user
     * chose instead of towards the flood.
     */
    public function testAStoredInstantInTheFutureWaitsTheWholeGap(): void
    {
        $clock = new RecordingSleeper();
        mkdir($this->directory, 0775, true);
        file_put_contents($this->lockPath('plex'), (string) ($clock->now() + 5_000_000));

        $waited = $this->pacer($clock)->pace('plex', 1000, $this->noop());

        self::assertSame([1_000_000], $clock->sleeps);
        self::assertSame(1_000_000, $waited);
    }

    /**
     * An empty or unparseable file is "no previous request", never an instant of zero,
     * which would make the next request wait out a gap measured from 1970 and, at a large
     * setting, look like a hang.
     *
     * @param string $stored what the lock file already holds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableFileContents')]
    public function testAnUnusableLockFileCountsAsNoPreviousRequest(string $stored): void
    {
        $clock = new RecordingSleeper();
        mkdir($this->directory, 0775, true);
        file_put_contents($this->lockPath('plex'), $stored);

        self::assertSame(0, $this->pacer($clock)->pace('plex', 1000, $this->noop()));
        self::assertSame([], $clock->sleeps);
    }

    /** @return array<string, array{string}> */
    public static function unusableFileContents(): array
    {
        return [
            'empty'      => [''],
            'whitespace' => ["  \n"],
            'not a number' => ['banana'],
            'negative'   => ['-42'],
            'zero'       => ['0'],
            'float'      => ['1234.5'],
        ];
    }

    /**
     * Degraded pacing is worth having; refusing to notify because a lock file could not
     * be opened would turn a permissions problem into a feature that silently stopped.
     *
     * The directory here cannot be created because a regular file sits where one of its
     * parents would go. The gap still holds inside this process, and the operator is told
     * once. Once per key, not once per request, because a batch would otherwise write the
     * same warning a hundred times.
     */
    /** A directory that cannot be created, because a regular file sits in its path. */
    private function unusableDirectory(): string
    {
        mkdir($this->directory, 0775, true);
        $blocker = $this->directory . '/blocker';
        file_put_contents($blocker, 'not a folder');

        return $blocker . '/pacing';
    }

    public function testAnUnusableLockDirectoryStillPacesWithinThisProcessAndWarnsOnce(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock, $this->unusableDirectory());
        $ran = 0;
        $count = static function () use (&$ran): void {
            $ran++;
        };

        $pacer->pace('plex', 1000, $count);
        $clock->advanceMilliseconds(400);
        $waited = $pacer->pace('plex', 1000, $count);

        // Degraded, not disabled: the requests still go out. Asserting only the gap would
        // pass just as well against a pacer that quietly sent nothing.
        self::assertSame(2, $ran, 'The degraded path still runs the request.');
        self::assertSame([600_000], $clock->sleeps, 'The gap still holds within the process.');
        self::assertSame(600_000, $waited);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
     * The degraded path keeps the same promise about a failed request as the locked one:
     * the finish instant is recorded in a `finally`, and the exception still propagates.
     */
    public function testADegradedThrownRequestStillStartsTheGapAndStillPropagates(): void
    {
        $clock = new RecordingSleeper();
        $pacer = $this->pacer($clock, $this->unusableDirectory());
        $exploding = new ThrowingOperation();

        $this->expectException(RuntimeException::class);

        try {
            $pacer->pace('plex', 1000, $exploding);
        } finally {
            self::assertSame(1, $exploding->calls);
            $pacer->pace('plex', 1000, $this->noop());
            self::assertSame([1_000_000], $clock->sleeps);
        }
    }

    /**
     * The warning names neither the key nor anything read out of it. The key is a media
     * server's base URL; keeping it out of the message keeps this class off the list of
     * things log redaction has to get right.
     *
     * Asserted whole rather than by substring: half a sentence still contains "pacing".
     */
    public function testTheDegradedWarningNamesTheDirectoryAndNotTheServer(): void
    {
        $clock = new RecordingSleeper();
        $directory = $this->unusableDirectory();

        $this->pacer($clock, $directory)->pace('http://plex.example:32400', 1000, $this->noop());

        self::assertSame(
            [
                'Spacing media server requests within this process only: '
                . 'the pacing folder could not be created under ' . \App\Core\Utils\PathNormalizer::forDisplay($directory) . '. '
                . 'Other task workers will not wait behind it.',
            ],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * The default clock is the real wall clock, read in microseconds.
     *
     * PHP-DI leaves optional parameters at their defaults, so this is the pair autowiring
     * produces, and a constructor that only worked with the test's closures would ship
     * broken. Two readings taken outside the call bracket the recorded instant, so the
     * bound holds however long the host takes to reach it. A clock in another unit, or a
     * monotonic one, lands outside the bracket.
     */
    public function testTheDefaultClockRecordsTheRealWallClockInMicroseconds(): void
    {
        $pacer = new RequestPacer($this->directory, $this->logger);
        $ran = 0;

        $before = (int) floor(microtime(true) * 1_000_000);
        $pacer->pace('plex', 5, static function () use (&$ran): void {
            $ran++;
        });
        $after = (int) floor(microtime(true) * 1_000_000);

        $recorded = (int) trim((string) file_get_contents($this->lockPath('plex')));

        self::assertSame(1, $ran);
        self::assertGreaterThanOrEqual($before, $recorded, 'The real clock wrote the instant.');
        self::assertLessThanOrEqual($after, $recorded);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'The real lock file worked.');
    }

    /**
     * The default sleep spends the wait it is handed.
     *
     * A stored instant 60 seconds ahead fixes the wait at the whole gap, whatever the host
     * spends reaching it. Two real requests in a row leave the gap less the lock round trip,
     * and that round trip took 2 s under 64-way CPU load on this machine on 2026-09-15.
     * The elapsed time carries a lower bound only, because scheduling delay adds to a sleep
     * and never subtracts from it.
     */
    public function testTheDefaultSleepSpendsTheWaitItIsGiven(): void
    {
        mkdir($this->directory, 0775, true);
        file_put_contents(
            $this->lockPath('plex'),
            (string) ((int) floor(microtime(true) * 1_000_000) + 60_000_000),
        );
        $pacer = new RequestPacer($this->directory, $this->logger);
        $ran = 0;

        $started = hrtime(true);
        $waited = $pacer->pace('plex', 20, static function () use (&$ran): void {
            $ran++;
        });
        $elapsed = hrtime(true) - $started;

        self::assertSame(1, $ran);
        self::assertSame(20_000, $waited);
        self::assertGreaterThanOrEqual(10_000_000, $elapsed, 'A sleep that returns at once costs under a millisecond.');
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'The real lock file worked.');
    }
}
