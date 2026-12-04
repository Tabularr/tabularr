<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * Ends every process a test or a test class started and left running.
 *
 * A process counts as the test's when it is in the job at the end and was not there when the
 * test began its preparation, unless its class's `setUpBeforeClass()` started it, because
 * that hook runs inside the first test's preparation. Such a fixture is the class's, and it
 * is ended when the class's suite finishes. A suite ends whatever started inside it. The
 * sweep runs once a test has failed or errored, before `tearDown()`, so a stray process no
 * longer holds the temporary folder the teardown removes, and again when the test finishes.
 */
final class LeakedProcessSweep
{
    /** @var array<int, true> */
    private array $atTestStart = [];

    /** @var array<int, true> */
    private array $classFixtures = [];

    /** @var list<array<int, true>> */
    private array $atSuiteStart = [];

    /** @var list<string> */
    private array $ended = [];

    /** @param string|null $logPath A file that gets one line per ended process, or null for none. */
    public function __construct(
        private readonly ProcessJob $job,
        private readonly ?string $logPath = null,
    ) {}

    public function suiteStarts(): void
    {
        $this->atSuiteStart[] = $this->snapshot();
    }

    public function testStarts(): void
    {
        $this->atTestStart = $this->snapshot();
    }

    /** Marks what `setUpBeforeClass()` started as the class's, which outlives this test. */
    public function classFixturesStarted(): void
    {
        foreach ($this->snapshot() as $pid => $true) {
            if (!isset($this->atTestStart[$pid])) {
                $this->classFixtures[$pid] = true;
            }
        }
    }

    /** Ends what the test left running, and says how many processes that was. */
    public function testEnds(string $testId): int
    {
        return $this->endAllBut($this->atTestStart + $this->classFixtures, $testId);
    }

    /**
     * Ends what started inside the suite and is still running. A data provider's suite keeps
     * the class's fixtures, which a test class's suite ends.
     */
    public function suiteEnds(string $suiteName, bool $isTestClass): int
    {
        $atStart = array_pop($this->atSuiteStart) ?? [];
        $count = $this->endAllBut($isTestClass ? $atStart : $atStart + $this->classFixtures, $suiteName);
        if ($isTestClass) {
            $this->classFixtures = [];
        }

        return $count;
    }

    /**
     * Every process this sweep ended, each as `<test or suite>: <what it was>`.
     *
     * @return list<string>
     */
    public function ended(): array
    {
        return $this->ended;
    }

    /** @param array<int, true> $keep */
    private function endAllBut(array $keep, string $owner): int
    {
        $count = 0;
        foreach ($this->job->members() as $pid) {
            if (isset($keep[$pid])) {
                continue;
            }
            $what = $this->job->end($pid);
            if ($what === null) {
                continue;
            }
            $line = $owner . ': ' . $what;
            $this->ended[] = $line;
            $count++;
            if ($this->logPath !== null) {
                file_put_contents($this->logPath, $line . "\n", FILE_APPEND | LOCK_EX);
            }
        }

        return $count;
    }

    /** @return array<int, true> */
    private function snapshot(): array
    {
        return array_fill_keys($this->job->members(), true);
    }
}
