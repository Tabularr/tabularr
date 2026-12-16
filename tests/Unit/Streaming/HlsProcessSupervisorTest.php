<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Streaming\HlsProcessSupervisor;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class HlsProcessSupervisorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** How long a child process may take to start and report, so a crowded machine is not a failure. */
    private const int CHILD_START_SECONDS = 120;

    /** How long cleanup waits for a stopped child, bounded because a reused PID looks alive. */
    private const int CHILD_EXIT_SECONDS = 10;

    /** How long a stand-in encoder runs when its test never releases it. */
    private const int ENCODER_MAX_SECONDS = 600;

    private HlsProcessSupervisor $supervisor;

    protected function setUp(): void
    {
        $this->supervisor = new HlsProcessSupervisor(new ResultHandler(new SpyLogger()));
    }

    // readPidFromLock()

    public function testReadPidFromLockReturnsPid(): void
    {
        $tmpFile = $this->createTemporaryFile('hls_test', 'hls_test.tmp');
        file_put_contents($tmpFile, "pid:12345\n");

        $pid = $this->supervisor->readPidFromLock($tmpFile);
        self::assertSame(12345, $pid);

        unlink($tmpFile);
    }

    /**
     * A lock that outlived a restart names a pid another process has since. Its start mark
     * tells the two apart, so the lock reads as stale and a stop leaves that process alone.
     */
    public function testALockWhosePidAnotherProcessHasIsStaleAndNeverStopped(): void
    {
        $own = ProcessIdentity::current();
        $tmpFile = $this->createTemporaryFile('hls_test', 'hls_reused.tmp');

        file_put_contents($tmpFile, HlsProcessSupervisor::lockText(new ProcessIdentity($own->pid, 'boot:1')));
        self::assertNull($this->supervisor->readPidFromLock($tmpFile));
        self::assertFalse($this->supervisor->stopProcessFromLock($tmpFile), 'the process that has the pid now is not signaled');

        file_put_contents($tmpFile, 'pid:' . $own->pid);
        self::assertSame($own->pid, $this->supervisor->readPidFromLock($tmpFile), 'a lock without a mark still names its pid');
        self::assertFalse($this->supervisor->stopProcessFromLock($tmpFile), 'but it is never signaled');

        file_put_contents($tmpFile, HlsProcessSupervisor::lockText($own));
        self::assertSame($own->pid, $this->supervisor->readPidFromLock($tmpFile));

        unlink($tmpFile);
    }

    public function testAnEncoderHasEndedOnceItsPidIsGoneOrItWasStopped(): void
    {
        $own = ProcessIdentity::current();
        $lock = $this->createTemporaryFile('hls_test', 'hls_ended.tmp');
        $ended = function (string $text) use ($lock): bool {
            file_put_contents($lock, $text);

            return $this->supervisor->hasEnded($lock);
        };

        self::assertFalse($ended('ts:1790000000'), 'The encoder has yet to start.');
        self::assertFalse($ended(HlsProcessSupervisor::lockText($own)));
        self::assertTrue($ended(HlsProcessSupervisor::lockText(new ProcessIdentity($own->pid, 'boot:1'))), 'Another process has the pid now.');
        self::assertTrue($ended('stopped:1790000000'));
    }

    /** Only an encoder nobody stopped can have read its file to the end. */
    public function testAnEncoderEndedByItselfWhenItsPidIsGoneAndNothingStoppedIt(): void
    {
        $own = ProcessIdentity::current();
        $lock = $this->createTemporaryFile('hls_test', 'hls_by_itself.tmp');
        $byItself = function (string $text) use ($lock): bool {
            file_put_contents($lock, $text);

            return $this->supervisor->endedByItself($lock);
        };

        self::assertTrue($byItself(HlsProcessSupervisor::lockText(new ProcessIdentity($own->pid, 'boot:1'))));
        self::assertFalse($byItself(HlsProcessSupervisor::lockText($own)));
        self::assertFalse($byItself('ts:1790000000'));
        self::assertFalse($byItself('stopped:1790000000'));
    }

    /**
     * ffmpeg closes its list of segments as a stop ends it. A request that read the lock before the
     * stop was written down would take that for the end of the file.
     */
    public function testAStopIsWrittenDownBeforeTheEncoderIsSignaled(): void
    {
        $lock = $this->createTemporaryFile('hls_test', 'hls_stop_order.tmp');
        $supervisor = new class (new ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))) extends HlsProcessSupervisor {
            public string $lock = '';
            public ?bool $looksEnded = null;

            #[\Override]
            protected function presenceOf(ProcessIdentity $process, bool $bySpawning): \App\Core\Process\ProcessPresence
            {
                return $bySpawning ? \App\Core\Process\ProcessPresence::Running : \App\Core\Process\ProcessPresence::Gone;
            }

            #[\Override]
            public function stopPid(int $pid): void
            {
                $this->looksEnded = $this->endedByItself($this->lock);
            }
        };
        $supervisor->lock = $lock;
        file_put_contents($lock, HlsProcessSupervisor::lockText(new ProcessIdentity(42, 'boot:1')));

        self::assertTrue($supervisor->stopProcessFromLock($lock));
        self::assertFalse($supervisor->looksEnded);
    }

    public function testReadPidFromLockReturnsNullForMissingFile(): void
    {
        $pid = $this->supervisor->readPidFromLock('/nonexistent/path/hls.lock');
        self::assertNull($pid);
    }

    public function testReadPidFromLockReturnsNullForEmptyContent(): void
    {
        $tmpFile = $this->createTemporaryFile('hls_test', 'hls_test.tmp');
        file_put_contents($tmpFile, '');

        $pid = $this->supervisor->readPidFromLock($tmpFile);
        self::assertNull($pid);

        unlink($tmpFile);
    }

    public function testReadPidFromLockReturnsNullForInvalidFormat(): void
    {
        $tmpFile = $this->createTemporaryFile('hls_test', 'hls_test.tmp');
        file_put_contents($tmpFile, "ts:1234567890\n");

        $pid = $this->supervisor->readPidFromLock($tmpFile);
        self::assertNull($pid);

        unlink($tmpFile);
    }

    public function testReadPidFromLockRejectsTheTimestampPlaceholderRatherThanParsingItAsAPid(): void
    {
        // A lock holds 'ts:<epoch>' between claiming the session and ffmpeg reporting its
        // PID. Parsing the epoch as a PID would target an unrelated process.
        $tmpFile = $this->createTemporaryFile('hls_test', 'hls_test.tmp');
        file_put_contents($tmpFile, 'ts:' . time());

        self::assertNull($this->supervisor->readPidFromLock($tmpFile));

        unlink($tmpFile);
    }

    public function testCancellationPreventsALaterProcessLaunch(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_canceled');
        $lockPath = $sessionDir . DIRECTORY_SEPARATOR . '.hls.lock';
        $childMarker = $sessionDir . DIRECTORY_SEPARATOR . 'child-ran';

        self::assertFalse($this->supervisor->cancelSession($sessionDir));
        self::assertTrue($this->supervisor->isSessionCanceled($sessionDir));

        $command = CommandLine::create(PHP_BINARY)
            ->with('-r', 'file_put_contents(' . var_export($childMarker, true) . ', "ran");');
        $this->supervisor->launchDetached($command, $lockPath);

        self::assertFileDoesNotExist($childMarker);
        self::assertFileExists($lockPath);
    }

    public function testConcurrentStartsKeepOneEncoderAndOneAddressablePid(): void
    {
        $logger = new SpyLogger();
        $supervisor = new HlsProcessSupervisor(new ResultHandler($logger));
        $sessionDir = $this->createTemporaryDirectory('hls_start_race');
        $lockPath = $sessionDir . '/.hls.lock';
        $playlistPath = $sessionDir . '/playlist.m3u8';
        $readyPath = $sessionDir . '/contender-ready';
        $resultPath = $sessionDir . '/contender-result';
        $encoderPidPath = $sessionDir . '/encoder-pid';
        $releasePath = $sessionDir . '/release';
        $scriptPath = $sessionDir . '/contender.php';
        $autoloadPath = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents($scriptPath, '<?php require ' . var_export($autoloadPath, true) . ';'
            . '$supervisor = new \\App\\Streaming\\HlsProcessSupervisor(new \\App\\Core\\Utils\\ResultHandler(new \\Tests\\Support\\Logging\\SpyLogger()));'
            . 'file_put_contents($argv[3], "ready");'
            . '$lock = $supervisor->acquireSessionLock($argv[1]);'
            . 'file_put_contents($argv[4], is_file($argv[2]) ? "skipped" : "duplicate");'
            . '$supervisor->releaseSessionLock($lock);');

        $sessionLock = $supervisor->acquireSessionLock($lockPath);
        self::assertIsResource($sessionLock);
        $pipes = [];
        $contender = proc_open(
            [PHP_BINARY, $scriptPath, $lockPath, $playlistPath, $readyPath, $resultPath],
            [0 => ['pipe', 'r'], 1 => ['file', $sessionDir . '/contender-out', 'w'], 2 => ['file', $sessionDir . '/contender-err', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($contender);
        fclose($pipes[0]);

        try {
            self::awaitChildFile($readyPath, static fn(): bool => proc_get_status($contender)['running'], 'contender');
            self::assertFileDoesNotExist($resultPath);

            $supervisor->launchDetached(self::encoderCommand($encoderPidPath, $releasePath), $lockPath, $sessionLock);
            file_put_contents($playlistPath, '#EXTM3U');
        } finally {
            $supervisor->releaseSessionLock($sessionLock);
        }

        $pid = null;
        try {
            self::assertSame(0, proc_close($contender), (string) @file_get_contents($sessionDir . '/contender-err'));
            self::assertSame('skipped', file_get_contents($resultPath));
            $pid = $supervisor->readPidFromLock($lockPath);
            self::assertNotNull($pid, 'The spawn failed: ' . self::loggedMessages($logger));
            $encoderPid = self::awaitChildFile($encoderPidPath, static fn(): bool => $supervisor->isPidRunning($pid), 'encoder');
            self::assertSame((string) $pid, $encoderPid);
            self::assertTrue($supervisor->isPidRunning($pid));
        } finally {
            self::stopEncoders($supervisor, $releasePath, [$lockPath], [$pid]);
        }
    }

    /**
     * A seek stops the running encoder through the lock its request holds. Windows lets nobody read
     * a locked file by its name, not even that request, so a stop that read the lock by its name
     * found no pid there and the encoder ran on to the end of the film.
     */
    public function testASeekStopsTheRunningEncoderThroughTheLockItHolds(): void
    {
        $logger = new SpyLogger();
        $supervisor = new HlsProcessSupervisor(new ResultHandler($logger));
        $sessionDir = $this->createTemporaryDirectory('hls_seek_stop');
        $lockPath = $sessionDir . '/.hls.lock';
        $releasePath = $sessionDir . '/release';
        $supervisor->launchDetached(self::encoderCommand($sessionDir . '/encoder-pid', $releasePath), $lockPath);
        $pid = $supervisor->readPidFromLock($lockPath);
        try {
            self::assertNotNull($pid, 'The spawn failed: ' . self::loggedMessages($logger));
            self::awaitChildFile($sessionDir . '/encoder-pid', static fn(): bool => $supervisor->isPidRunning($pid), 'encoder');

            $requestLock = $supervisor->acquireSessionLock($lockPath);
            self::assertIsResource($requestLock);
            try {
                self::assertTrue($supervisor->stopProcessFromLock($lockPath, $requestLock));
            } finally {
                $supervisor->releaseSessionLock($requestLock);
            }
            $until = microtime(true) + 10.0;
            while ($supervisor->isPidRunning($pid) && microtime(true) < $until) {
                usleep(50000);
            }
            self::assertFalse($supervisor->isPidRunning($pid), 'the encoder runs on after the seek');
        } finally {
            self::stopEncoders($supervisor, $releasePath, [$lockPath], [$pid]);
        }
    }

    public function testCancelingOneSessionLeavesAnotherEncoderRunning(): void
    {
        $logger = new SpyLogger();
        $supervisor = new HlsProcessSupervisor(new ResultHandler($logger));
        $root = $this->createTemporaryDirectory('hls_two_sessions');
        $first = $root . '/first';
        $second = $root . '/second';
        mkdir($first);
        mkdir($second);
        $releasePath = $root . '/release';
        $firstLock = $first . '/.hls.lock';
        $secondLock = $second . '/.hls.lock';
        $supervisor->launchDetached(self::encoderCommand($first . '/encoder-pid', $releasePath), $firstLock);
        $supervisor->launchDetached(self::encoderCommand($second . '/encoder-pid', $releasePath), $secondLock);

        $firstPid = null;
        $secondPid = null;
        try {
            $firstPid = $supervisor->readPidFromLock($firstLock);
            $secondPid = $supervisor->readPidFromLock($secondLock);
            self::assertNotNull($firstPid, 'The first spawn failed: ' . self::loggedMessages($logger));
            self::assertNotNull($secondPid, 'The second spawn failed: ' . self::loggedMessages($logger));
            self::assertNotSame($firstPid, $secondPid);
            self::assertSame((string) $firstPid, self::awaitChildFile($first . '/encoder-pid', static fn(): bool => $supervisor->isPidRunning($firstPid), 'first encoder'));
            self::assertSame((string) $secondPid, self::awaitChildFile($second . '/encoder-pid', static fn(): bool => $supervisor->isPidRunning($secondPid), 'second encoder'));

            self::assertTrue($supervisor->cancelSession($first));
            self::assertTrue($supervisor->isPidRunning($secondPid));
        } finally {
            $supervisor->cancelSession($second);
            self::stopEncoders($supervisor, $releasePath, [$firstLock, $secondLock], [$firstPid, $secondPid]);
        }
    }

    public function testARefusedSpawnIsLoggedAndLeavesTheLockWithoutAPid(): void
    {
        $logger = new SpyLogger();
        $supervisor = new class (new ResultHandler($logger)) extends HlsProcessSupervisor {
            #[Override]
            protected function spawnDetached(CommandLine $cmd): Result
            {
                return Result::commandFailure('The operating system refused the encoder.');
            }
        };
        $lockPath = $this->createTemporaryDirectory('hls_refused') . '/.hls.lock';

        $supervisor->launchDetached(CommandLine::create(PHP_BINARY), $lockPath);

        self::assertNull($supervisor->readPidFromLock($lockPath));
        self::assertStringStartsWith('ts:', (string) file_get_contents($lockPath));
        self::assertCount(1, $logger->entries);
        self::assertSame(LogLevel::Error, $logger->entries[0]['level']);
        self::assertSame('The operating system refused the encoder.', $logger->entries[0]['message']);
    }

    /** What the supervisor logged, which names the reason when a spawn failed. */
    private static function loggedMessages(SpyLogger $logger): string
    {
        return implode(' | ', array_map(
            static fn(array $entry): string => is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'],
            $logger->entries,
        ));
    }

    /** A stand-in encoder that reports its own PID and runs until the test releases it. */
    private static function encoderCommand(string $pidPath, string $releasePath): CommandLine
    {
        // The PID is written under a temporary name and renamed, so a reader never sees half
        // of it. The deadline only bounds a child whose test died before releasing it.
        return CommandLine::create(PHP_BINARY)->with('-r', sprintf(
            '$pid = %1$s; file_put_contents($pid . ".tmp", (string)getmypid()); rename($pid . ".tmp", $pid);'
            . ' $until = time() + %3$d; while (!is_file(%2$s) && time() < $until) { usleep(50000); }',
            var_export($pidPath, true),
            var_export($releasePath, true),
            self::ENCODER_MAX_SECONDS,
        ));
    }

    /**
     * Returns what a child wrote to a file, waiting for as long as the child is alive.
     *
     * A child that exits without writing fails the test at once and is named, because a crowded
     * machine can end a process during its startup.
     *
     * @param \Closure(): bool $isAlive
     */
    private static function awaitChildFile(string $path, \Closure $isAlive, string $child): string
    {
        $deadline = microtime(true) + self::CHILD_START_SECONDS;
        $nextLivenessCheck = 0.0;
        while (true) {
            $content = @file_get_contents($path);
            if (is_string($content) && $content !== '') {
                return $content;
            }

            $now = microtime(true);
            if ($now >= $deadline) {
                self::fail(sprintf('The %s wrote nothing to %s within %d s.', $child, basename($path), self::CHILD_START_SECONDS));
            }
            if ($now >= $nextLivenessCheck) {
                if (!$isAlive()) {
                    $content = @file_get_contents($path);
                    if (is_string($content) && $content !== '') {
                        return $content;
                    }
                    self::fail(sprintf('The %s exited before it wrote %s.', $child, basename($path)));
                }
                $nextLivenessCheck = $now + 1.0;
            }
            usleep(10000);
        }
    }

    /**
     * Stops the encoders a test started and waits for them to exit.
     *
     * The kill comes before the release. A released encoder exits on its own, and Windows can
     * hand its PID to a new process before the kill, which would then stop an unrelated process.
     * The wait is for the lock handle each child inherited, which keeps the temporary directory
     * from being removed until the child is gone.
     *
     * @param list<string> $lockPaths
     * @param list<?int> $pids
     */
    private static function stopEncoders(HlsProcessSupervisor $supervisor, string $releasePath, array $lockPaths, array $pids): void
    {
        foreach ($lockPaths as $lockPath) {
            $supervisor->stopProcessFromLock($lockPath);
        }
        file_put_contents($releasePath, 'release');

        $deadline = microtime(true) + self::CHILD_EXIT_SECONDS;
        foreach ($pids as $pid) {
            while ($pid !== null && $supervisor->isPidRunning($pid) && microtime(true) < $deadline) {
                usleep(100000);
            }
        }
    }

    // isPidRunning()

    public function testIsPidRunningRecognizesThisProcess(): void
    {
        $ownPid = getmypid();
        self::assertIsInt($ownPid);

        self::assertTrue($this->supervisor->isPidRunning($ownPid));
    }

    public function testIsPidRunningRejectsNonPositivePids(): void
    {
        self::assertFalse($this->supervisor->isPidRunning(0));
        self::assertFalse($this->supervisor->isPidRunning(-1));
    }

    // stopPid()

    public function testStopPidIgnoresNonPositivePidsWithoutTouchingTheOs(): void
    {
        // readPidFromLock() returns null rather than 0, but a caller casting a
        // missing value to int would land here. `kill 0` signals the entire
        // process group, which under FrankenPHP is the web server itself.
        $this->expectNotToPerformAssertions();

        $this->supervisor->stopPid(0);
        $this->supervisor->stopPid(-1);
    }
}
