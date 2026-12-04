<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Tasks\Logging\StoppedRunLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\RecordingTaskLogRepository;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A stopped run keeps the live log its processes wrote as its saved log. */
final class StoppedRunLogTest extends TestCase
{
    use BuildsStoppedRunLogs;
    use CreatesTemporaryDirectories;

    public function testTheMovedAsideHalfComesFirstAndTheLiveLogEnds(): void
    {
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-9.log.1', "older\n");
        file_put_contents($directory . '/job-9.log', "newer\r\n");
        file_put_contents($directory . '/job-9.watch', '');
        file_put_contents($directory . '/job-9.children.log', "[1.0,\"already in the live log\"]\n");
        file_put_contents($directory . '/job-10.log', "another run\n");
        $repository = new RecordingTaskLogRepository();

        self::stoppedRunLog($directory, $repository)->keep(9);

        self::assertSame([[9, "older\nnewer"]], $repository->appended);
        self::assertSame(['job-10.log'], array_map(basename(...), glob($directory . '/job-*') ?: []));
    }

    /**
     * A live log past the limit keeps its end, from a whole line, under a first line that
     * says the rest is in the log files, so a long run's copy stays within what the cancel
     * request can hold.
     */
    public function testALongLiveLogKeepsItsEndFromAWholeLine(): void
    {
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-9.log.1', "one\ntwo\n");
        file_put_contents($directory . '/job-9.log', "three\nfour\n");
        $repository = new RecordingTaskLogRepository();

        self::stoppedRunLog($directory, $repository, maxBytes: 16)->keep(9);

        self::assertSame([[9, StoppedRunLog::CUT_LINE . "\ntwo\nthree\nfour"]], $repository->appended);
    }

    public function testALiveLogWithinTheLimitIsKeptWhole(): void
    {
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-9.log.1', "one\ntwo\n");
        file_put_contents($directory . '/job-9.log', "three\nfour\n");
        $repository = new RecordingTaskLogRepository();

        self::stoppedRunLog($directory, $repository, maxBytes: 19)->keep(9);

        self::assertSame([[9, "one\ntwo\nthree\nfour"]], $repository->appended);
    }

    public function testACurrentFileLongerThanTheLimitLeavesTheOlderHalfOut(): void
    {
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-9.log.1', "older\n");
        file_put_contents($directory . '/job-9.log', "three\nfour\n");
        $repository = new RecordingTaskLogRepository();

        self::stoppedRunLog($directory, $repository, maxBytes: 8)->keep(9);

        self::assertSame([[9, StoppedRunLog::CUT_LINE . "\nfour"]], $repository->appended);
    }

    public function testARunWithNoLiveLogSavesNothingAndStillEnds(): void
    {
        $directory = $this->createTemporaryDirectory('stopped-run');
        file_put_contents($directory . '/job-9.children.log', '');
        $repository = new RecordingTaskLogRepository();

        self::stoppedRunLog($directory, $repository)->keep(9);

        self::assertSame([[9, '']], $repository->appended, 'the repository is handed the empty log, which it ignores');
        self::assertSame([], glob($directory . '/job-9*') ?: []);
    }
}
