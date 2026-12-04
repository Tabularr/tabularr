<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Process;

use PHPUnit\Framework\TestCase;
use Tests\Support\Process\LeakedProcessSweep;
use Tests\Support\Process\RecordingProcessJob;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which processes the leaked process sweep ends, against a job whose members a case sets.
 */
final class LeakedProcessSweepTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAProcessATestLeftRunningIsEndedAndOneFromBeforeItStays(): void
    {
        $job = self::job([10]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->testStarts();
        $job->running[] = 11;

        self::assertSame(1, $sweep->testEnds('ATest::testOne'));
        self::assertSame([10], $job->running);
        self::assertSame(['ATest::testOne: pid 11'], $sweep->ended());
    }

    public function testATestThatStoppedWhatItStartedEndsNothing(): void
    {
        $job = self::job([10]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->testStarts();
        $job->running[] = 11;
        $job->running = [10];

        self::assertSame(0, $sweep->testEnds('ATest::testOne'));
        self::assertSame([], $sweep->ended());
    }

    public function testAProcessThatExitedBeforeItCouldBeEndedIsNotCounted(): void
    {
        $job = self::job([]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->testStarts();
        $job->running = [12, 13];
        $job->exiting = [12];

        self::assertSame(1, $sweep->testEnds('ATest::testOne'));
        self::assertSame(['ATest::testOne: pid 13'], $sweep->ended());
    }

    public function testWhatSetUpBeforeClassStartedOutlivesEachTestAndEndsWithItsClass(): void
    {
        $job = self::job([]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->suiteStarts();
        $sweep->testStarts();
        $job->running[] = 20;
        $sweep->classFixturesStarted();
        $job->running[] = 21;

        self::assertSame(1, $sweep->testEnds('ATest::testOne'));
        self::assertSame([20], $job->running);

        $sweep->testStarts();
        self::assertSame(0, $sweep->testEnds('ATest::testTwo'));
        self::assertSame(1, $sweep->suiteEnds('ATest', true));
        self::assertSame([], $job->running);
    }

    public function testADataProviderSuiteKeepsTheClassFixturesItsFirstCaseStarted(): void
    {
        $job = self::job([]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->suiteStarts();
        $sweep->suiteStarts();
        $sweep->testStarts();
        $job->running[] = 30;
        $sweep->classFixturesStarted();
        $sweep->testEnds('ATest::testOne#0');

        self::assertSame(0, $sweep->suiteEnds('ATest::testOne', false));
        self::assertSame([30], $job->running);
        self::assertSame(1, $sweep->suiteEnds('ATest', true));
    }

    public function testASuiteEndsWhatStartedInsideItAndKeepsWhatRanBefore(): void
    {
        $job = self::job([40]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->suiteStarts();
        $job->running[] = 41;

        self::assertSame(1, $sweep->suiteEnds('Directory', false));
        self::assertSame([40], $job->running);
    }

    public function testTheClassFixturesOfAFinishedClassAreNotKeptForTheNext(): void
    {
        $job = self::job([]);
        $sweep = new LeakedProcessSweep($job);

        $sweep->suiteStarts();
        $sweep->testStarts();
        $job->running[] = 50;
        $sweep->classFixturesStarted();
        $sweep->suiteEnds('ATest', true);

        $sweep->suiteStarts();
        $sweep->testStarts();
        $job->running[] = 50;

        self::assertSame(1, $sweep->testEnds('BTest::testOne'));
    }

    public function testEachEndedProcessIsAppendedToTheLog(): void
    {
        $log = $this->createTemporaryDirectory('leaked-process-log') . '/leaks.txt';
        file_put_contents($log, "earlier\n");
        $job = self::job([]);
        $sweep = new LeakedProcessSweep($job, $log);

        $sweep->testStarts();
        $job->running = [60, 61];
        $sweep->testEnds('ATest::testOne');

        self::assertSame("earlier\nATest::testOne: pid 60\nATest::testOne: pid 61\n", file_get_contents($log));
    }

    /** @param list<int> $running */
    private static function job(array $running): RecordingProcessJob
    {
        $job = new RecordingProcessJob();
        $job->running = $running;

        return $job;
    }
}
