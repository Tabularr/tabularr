<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\MetadataProvider\MetadataProviderRateLimiter;
use App\MetadataProvider\MetadataProviderRateLimiters;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MetadataProviderRateLimiterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int GAP = 1_000_000 / MetadataProviderRateLimiter::REQUESTS_PER_SECOND;

    public function testTheFirstTurnNeverWaits(): void
    {
        $clock = new RecordingSleeper();

        (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TmdbModule::TYPE)->waitTurn();

        self::assertSame([], $clock->sleeps);
    }

    public function testBackToBackTurnsWaitTheWholeGap(): void
    {
        $clock = new RecordingSleeper();
        $limiter = (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TmdbModule::TYPE);

        $limiter->waitTurn();
        $limiter->waitTurn();
        $limiter->waitTurn();

        self::assertSame([self::GAP, self::GAP], $clock->sleeps);
    }

    public function testTimeAlreadyPassedCountsTowardTheGap(): void
    {
        $clock = new RecordingSleeper();
        $limiter = (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TmdbModule::TYPE);

        $limiter->waitTurn();
        $clock->advanceMilliseconds(20);
        $limiter->waitTurn();
        $clock->advanceMilliseconds(500);
        $limiter->waitTurn();

        self::assertSame([self::GAP - 20_000], $clock->sleeps);
    }

    /**
     * A batch goes out at once, so a batch of 12 and a batch of 20 after its slots put 32 requests
     * into one second. The second batch waits until the first has left the second before it, so no
     * second holds more than the limit, and a batch that fits takes no longer than before.
     */
    public function testNoSecondHoldsMoreRequestsThanTheLimit(): void
    {
        $clock = new RecordingSleeper();
        $limiter = (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TvdbModule::TYPE);
        $sentAt = [];
        foreach ([12, 20, 5, 1, 1, 19, 3, 20] as $batch) {
            $limiter->waitTurns($batch);
            array_push($sentAt, ...array_fill(0, $batch, $clock->now()));
        }

        foreach (array_unique($sentAt) as $start) {
            $inSecond = count(array_filter($sentAt, static fn(int $at): bool => $at >= $start && $at < $start + 1_000_000));
            self::assertLessThanOrEqual(MetadataProviderRateLimiter::REQUESTS_PER_SECOND, $inSecond, 'The second from ' . $start . ' us');
        }
    }

    /**
     * A provider pass sends its requests in batches of {@see SettingsRegistry::METADATA_PROVIDER_CONCURRENCY},
     * and two batches go out within one second only when together they fit the limit, so a batch
     * size that does not divide the limit leaves the rest of each second unused. With batches of 12
     * at 20 a second each batch waited a whole second, and every pass sent 12 requests a second. A
     * pass of 600 requests whose round trips take 100 ms must take the 30 s the limit allows.
     */
    public function testBatchesOfTheConcurrencyKeepTheWholeRate(): void
    {
        $clock = new RecordingSleeper();
        $limiter = (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TmdbModule::TYPE);
        $requests = 30 * MetadataProviderRateLimiter::REQUESTS_PER_SECOND;
        $sent = 0;
        while ($sent < $requests) {
            $batch = min(SettingsRegistry::METADATA_PROVIDER_CONCURRENCY, $requests - $sent);
            $limiter->waitTurns($batch);
            $sent += $batch;
            $clock->advanceMilliseconds(100);
        }

        self::assertLessThanOrEqual(30_000_000 + 1_000_000, $clock->now(), 'The pass took longer than 600 requests at the limit allow.');
    }

    /** A batch larger than the limit waits for a second with no request in it. */
    public function testABatchLargerThanTheLimitWaitsForAnEmptySecond(): void
    {
        $clock = new RecordingSleeper();
        $limiter = (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)))->for(TvdbModule::TYPE);

        $limiter->waitTurns(3);
        $first = $clock->now();
        $limiter->waitTurns(30);

        self::assertGreaterThanOrEqual($first + 1_000_000, $clock->now());
    }

    public function testThePerSecondBudgetStaysBelowTmdbsDocumentedCeiling(): void
    {
        self::assertLessThan(40, MetadataProviderRateLimiter::REQUESTS_PER_SECOND);
    }

    public function testEachProviderTypeHasItsOwnLimiterAndKeepsIt(): void
    {
        $clock = new RecordingSleeper();
        $limiters = new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...));

        $limiters->for(TmdbModule::TYPE)->waitTurn();
        $limiters->for(TvdbModule::TYPE)->waitTurn();
        self::assertSame([], $clock->sleeps, 'One provider\'s turn never spends the other\'s budget.');

        $limiters->for(TmdbModule::TYPE)->waitTurn();
        self::assertSame([self::GAP], $clock->sleeps, 'A provider\'s second turn waits on its first.');
        self::assertSame($limiters->for(TvdbModule::TYPE), $limiters->for(TvdbModule::TYPE));
        self::assertNotSame($limiters->for(TmdbModule::TYPE), $limiters->for(TvdbModule::TYPE));
    }

    /**
     * A scan's provider lane, a web worker, and the connection monitor are three processes that ask
     * one provider, so their limiters share one schedule through the turn file, and the second
     * process's first turn waits for the first process's turn.
     */
    public function testTwoProcessesTakeTheirTurnsFromOneSchedule(): void
    {
        $folder = $this->folder();
        // Each process sleeps on its own, so each has a clock of its own that starts at the same instant.
        $laneClock = new RecordingSleeper();
        $workerClock = new RecordingSleeper();
        $lane = (new MetadataProviderRateLimiters($laneClock->now(...), $laneClock->sleep(...), $folder))->for(TmdbModule::TYPE);
        $worker = (new MetadataProviderRateLimiters($workerClock->now(...), $workerClock->sleep(...), $folder))->for(TmdbModule::TYPE);

        $lane->waitTurns(3);
        $worker->waitTurn();
        self::assertSame([3 * self::GAP], $workerClock->sleeps, 'The worker waits for the three slots the lane took.');
        $laneClock->advanceMilliseconds(150);
        $lane->waitTurn();
        self::assertSame([self::GAP], $laneClock->sleeps, 'The lane waits for the worker\'s slot.');
        $other = (new MetadataProviderRateLimiters($workerClock->now(...), $workerClock->sleep(...), $folder))->for(TvdbModule::TYPE);
        $other->waitTurn();
        self::assertSame([3 * self::GAP], $workerClock->sleeps, 'Another provider keeps a file of its own.');
    }

    /** A 429's pause holds every process's turns back, because the provider counts them all. */
    public function testAPauseForA429HoldsTheOtherProcessesBack(): void
    {
        $folder = $this->folder();
        $laneClock = new RecordingSleeper();
        $workerClock = new RecordingSleeper();
        $lane = (new MetadataProviderRateLimiters($laneClock->now(...), $laneClock->sleep(...), $folder))->for(TmdbModule::TYPE);
        $worker = (new MetadataProviderRateLimiters($workerClock->now(...), $workerClock->sleep(...), $folder))->for(TmdbModule::TYPE);

        $lane->pause(2);
        $worker->waitTurn();

        self::assertSame([2_000_000], $laneClock->sleeps);
        self::assertSame([2_000_000], $workerClock->sleeps);
    }

    /**
     * A time in the file further ahead than any turn reserves, as after a restart of the machine that
     * started its monotonic clock over, is read as none, so no turn waits for it.
     */
    public function testATimeFarAheadInTheFileIsReadAsNone(): void
    {
        $folder = $this->folder();
        $clock = new RecordingSleeper();
        $limiters = new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...), $folder);
        file_put_contents($folder . '/' . TmdbModule::TYPE . '.turn', (string) PHP_INT_MAX);

        $limiters->for(TmdbModule::TYPE)->waitTurn();
        self::assertSame([], $clock->sleeps);
        file_put_contents($folder . '/' . TmdbModule::TYPE . '.turn', 'not a time');
        $clock->advanceMilliseconds(500);
        (new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...), $folder))->for(TmdbModule::TYPE)->waitTurn();
        self::assertSame([], $clock->sleeps);
    }

    /**
     * Two real processes that each take ten turns of one provider at once take nineteen gaps
     * between them, about 0.95 s, where a limit kept in each process alone let both finish in
     * nine gaps, about 0.45 s.
     */
    public function testTwoRealProcessesKeepTheRateTogether(): void
    {
        $folder = $this->folder();
        $script = $folder . '/turns.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' file_put_contents($argv[2], "ready"); while (!is_file($argv[3])) { usleep(1000); }'
            . ' $limiter = (new App\MetadataProvider\MetadataProviderRateLimiters(null, null, $argv[1]))->for("themoviedb");'
            . ' for ($i = 0; $i < 10; $i++) { $limiter->waitTurn(); }');
        $go = $folder . '/go';
        $children = [];
        foreach ([1, 2] as $n) {
            $children[$n] = proc_open([PHP_BINARY, $script, $folder, $folder . '/ready-' . $n, $go], [], $pipes);
            self::assertIsResource($children[$n]);
        }
        $deadline = microtime(true) + 30;
        while ((!is_file($folder . '/ready-1') || !is_file($folder . '/ready-2')) && microtime(true) < $deadline) {
            usleep(1000);
        }
        $start = hrtime(true);
        touch($go);
        $codes = array_map(static fn($child): int => proc_close($child), $children);
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertSame([1 => 0, 2 => 0], $codes);
        self::assertGreaterThanOrEqual(19 * self::GAP / 1e6 - 0.02, $elapsed, 'The two processes shared one schedule.');
    }

    /**
     * A turn that waits for another process to let go of the turn file reads the clock once it holds
     * the lock, because a time read before the wait is late by the whole wait. Here the other process
     * holds the lock for 500 ms with the next slot free 200 ms after it took the lock, so the slot is
     * long past when this turn holds the lock, and this turn goes at once, with its own slot one gap
     * after the moment it read the clock. A turn that read the clock before the wait slept for most of
     * those 200 ms after the wait and left the file naming a slot that had passed, so the next turn of
     * any process went at once beside it. The sleeps are recorded rather than timed, so a loaded
     * machine cannot change the answer.
     */
    public function testATurnThatWaitsForTheLockReadsTheClockOnceItHoldsIt(): void
    {
        $folder = $this->folder();
        $turnFile = $folder . '/' . TmdbModule::TYPE . '.turn';
        $script = $folder . '/hold.php';
        file_put_contents($script, '<?php $h = fopen($argv[1], "c+b"); flock($h, LOCK_EX);'
            . ' ftruncate($h, 0); fwrite($h, (string) (intdiv(hrtime(true), 1000) + 200000)); fflush($h);'
            . ' file_put_contents($argv[2], "held"); usleep(500000); $released = intdiv(hrtime(true), 1000);'
            . ' flock($h, LOCK_UN); fclose($h); file_put_contents($argv[3], (string) $released);');
        $child = proc_open([PHP_BINARY, $script, $turnFile, $folder . '/held', $folder . '/released'], [], $pipes);
        self::assertIsResource($child);
        $deadline = microtime(true) + 30;
        while (!is_file($folder . '/held') && microtime(true) < $deadline) {
            usleep(1000);
        }
        $sleeps = [];

        (new MetadataProviderRateLimiters(null, static function (int $microseconds) use (&$sleeps): void {
            $sleeps[] = $microseconds;
        }, $folder))->for(TmdbModule::TYPE)->waitTurn();
        proc_close($child);

        self::assertSame([], $sleeps, 'The slot had passed when this turn held the lock.');
        $released = (int) file_get_contents($folder . '/released');
        self::assertGreaterThanOrEqual($released + self::GAP, (int) file_get_contents($turnFile), 'The next slot is one gap after the lock was let go, or later.');
    }

    /**
     * A turn waits at most {@see SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS} for another process to
     * let go of the turn file, and then takes its turn from this process's own schedule. On a lab guest
     * whose turn file was on an NFS share, a waiting turn's blocking lock was retried with NFS's own
     * back-off and waited 30.6 s once, so six processes made 7.4 requests a second where they make 20.
     * Here the other process holds the lock for 6 s, and the turn goes long before it lets go.
     */
    public function testATurnWaitsForTheTurnFileOnlyAShortWhile(): void
    {
        $folder = $this->folder();
        $script = $folder . '/hold.php';
        file_put_contents($script, '<?php $h = fopen($argv[1], "c+b"); flock($h, LOCK_EX);'
            . ' file_put_contents($argv[2], "held"); sleep(6); flock($h, LOCK_UN); fclose($h);');
        $child = proc_open([PHP_BINARY, $script, $folder . '/' . TmdbModule::TYPE . '.turn', $folder . '/held'], [], $pipes);
        self::assertIsResource($child);
        $deadline = microtime(true) + 30;
        while (!is_file($folder . '/held') && microtime(true) < $deadline) {
            usleep(1000);
        }

        $start = hrtime(true);
        (new MetadataProviderRateLimiters(null, static function (int $microseconds): void {}, $folder))->for(TmdbModule::TYPE)->waitTurn();
        $waited = (hrtime(true) - $start) / 1e9;
        proc_close($child);

        self::assertLessThan(4.0, $waited, 'The turn did not wait for the 6 s the other process held the file.');
        self::assertGreaterThanOrEqual(SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS / 1e6 - 0.05, $waited, 'It tried the lock for the whole while first.');
    }

    private function folder(): string
    {
        return $this->createTemporaryDirectory('provider-turns');
    }
}
