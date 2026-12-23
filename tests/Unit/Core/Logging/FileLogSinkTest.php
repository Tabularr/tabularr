<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Utils\DisplayUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\FullDiskStream;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class FileLogSinkTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    /**
     * The suspension notices a sink built by {@see noticeSink()} emitted, in order.
     *
     * Three cases here drive a sink into suspension on purpose, and the notice is the one
     * thing it writes outside the log file. So those bytes went to the runner's real STDERR.
     * Infection reads a non-empty STDERR as a failing suite and refuses the whole target
     * while PHPUnit prints `OK` beside the refusal (docs/TESTING.md "Mutation testing traps",
     * trap 8). Capturing them beats silencing them: the notice is now asserted, which nothing
     * did.
     *
     * @var list<string>
     */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('filesink');
        $this->notices = [];
    }

    /**
     * The stderr sink to hand a case that will suspend, recording into {@see $notices}.
     *
     * @return \Closure(string): void
     */
    private function noticeSink(): \Closure
    {
        return function (string $text): void {
            $this->notices[] = $text;
        };
    }

    /** File logging resumes when the local retry cooldown expires. */
    public function testSuspendedSinkRetriesAtTheMonotonicCooldownBoundary(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $parent = $this->tempDir . '/blocked-parent';
        file_put_contents($parent, 'blocked');
        $path = $parent . '/app.log';
        $sink = new FileLogSink(
            $clock,
            $this->makeConfig(),
            $this->makeRunOptions(),
            $path,
            retryCooldownSeconds: 10,
            stderrSink: $this->noticeSink(),
        );
        $record = $this->record(LogLevel::Info, 'retry');
        $sink->write($record);
        $sink->write($record);
        self::assertCount(1, $this->notices);
        unlink($parent);
        mkdir($parent);
        $clock->advance(9.75);
        $sink->write($record);
        self::assertFileDoesNotExist($path);
        $clock->advance(0.25);
        $sink->write($record);
        $sink->close();
        self::assertStringContainsString('retry', (string) file_get_contents($path));
    }

    protected function tearDown(): void
    {
        // Recursive: the rotation-recovery cases let the sink create its own parent
        // directory, and a flat unlink+rmdir would leave the temp tree behind on every
        // run rather than failing loudly about it.
        self::removeTree($this->tempDir);
    }

    private static function removeTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                self::removeTree($entry);
                continue;
            }
            @unlink($entry);
        }
        @rmdir($dir);
    }

    public function testWritesLineInConfiguredZoneWithOffsetAndMillis(): void
    {
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);

        $sink->write($this->record(LogLevel::Info, 'hello world', '2026-07-11 14:32:05.123 +02:00'));

        $this->assertStringContainsString(
            '[INFO] 2026-07-11 14:32:05.123 +02:00: hello world',
            (string) file_get_contents($path),
        );
    }

    public function testMainLogLineAddsSourceTagAndPid(): void
    {
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);

        $sink->write($this->record(LogLevel::Warning, 'boom'));

        $this->assertStringContainsString('[worker:4242]: boom', (string) file_get_contents($path));
    }

    public function testHonorsRecordLevelWithoutAnyFloor(): void
    {
        // app.log no longer floors at Info (owner decision 2026-07-12): a sink writes
        // whatever the Logger's threshold let through, including debug.
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);

        $sink->write($this->record(LogLevel::Debug, 'chatty'));
        $sink->write($this->record(LogLevel::Info, 'important'));

        $contents = (string) file_get_contents($path);
        $this->assertStringContainsString('chatty', $contents);
        $this->assertStringContainsString('important', $contents);
    }

    public function testDoesNotWriteWhenLoggingDisabled(): void
    {
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['isWriteLogFile' => false]), $this->makeRunOptions(['isWriteLogFile' => false]), $path);

        $sink->write($this->record(LogLevel::Info, 'nope'));

        $this->assertFileDoesNotExist($path);
    }

    public function testDryRunStillLogs(): void
    {
        // Locked decision 6: dry runs are logged like real runs; FileLogSink never
        // consults isDryRun.
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['isDryRun' => true]), $this->makeRunOptions(['isDryRun' => true]), $path);

        $sink->write($this->record(LogLevel::Info, 'dry run decision'));

        $this->assertStringContainsString('dry run decision', (string) file_get_contents($path));
    }

    /**
     * A write that fails under the lock reaches no error handler. The CLI handler hands a
     * notice to BootError, which appends to app.log through a second handle, and that handle
     * waited on this one's lock forever and wedged every process that logs.
     */
    public function testAWriteToAFullDiskRaisesNothingWhileItHoldsTheLock(): void
    {
        $sink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            FullDiskStream::SCHEME . '://logs/app.log',
            true,
            null,
            $this->noticeSink(),
        );

        $reached = FullDiskStream::diagnosticsDuring(function () use ($sink): void {
            $sink->write($this->record(LogLevel::Info, 'one'));
            $sink->write($this->record(LogLevel::Info, 'two'));
        });

        $this->assertSame([], $reached);
        $this->assertFalse(FullDiskStream::locked());
        // Both writes count as failures, so the sink suspends itself and says so once.
        $this->assertCount(1, $this->notices);
    }

    /** The suspension note on a full stderr raises nothing, so it cannot end a task worker. */
    public function testTheSuspensionNoteOnAFullStderrRaisesNothing(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('Needs /dev/full, which fails every write with no space left.');
        }
        $script = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . ' set_error_handler(static function (int $severity): bool { if (!(error_reporting() & $severity)) { return false; } exit(9); });'
            . ' (\App\Core\Logging\FileLogSink::defaultStderrSink())("note\n");'
            . ' exit(0);';
        $process = proc_open([...\App\Core\Process\PhpCliCommand::prefix(), '-r', $script], [2 => ['file', '/dev/full', 'w']], $pipes);
        $this->assertIsResource($process);

        $this->assertSame(0, proc_close($process));
    }

    /** A child process holds no handle on the log, so no lock outlives the writer in it. */
    public function testAChildProcessDoesNotInheritTheLogHandle(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Reads a child\'s descriptors through /proc, which only Linux has.');
        }
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);
        $sink->write($this->record(LogLevel::Info, 'held open'));

        $process = proc_open(['ls', '-l', '/proc/self/fd'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $descriptors = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertStringContainsString('/proc/', $descriptors);
        $this->assertStringNotContainsString($path, $descriptors);
    }

    public function testWriteFailureLatchesThisSinkButLeavesOtherSinksWorking(): void
    {
        // Target the temp DIRECTORY itself: fopen('ab') on a directory fails, so this
        // sink can never write. Two writes exercise the failure path (it suspends
        // itself after the second). The class contract is "never throws".
        $badSink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            $this->tempDir,
            false,
            null,
            $this->noticeSink(),
        );
        $badSink->write($this->record(LogLevel::Info, 'one'));
        $badSink->write($this->record(LogLevel::Info, 'two'));

        // The failure produced no bogus log file. The directory target is untouched,
        // not silently redirected to some sibling path.
        $this->assertSame([], glob($this->tempDir . '.log') ?: []);

        // The suspension is per-instance, not a process-wide kill switch: a healthy sink
        // opened afterwards still logs. This is the load-bearing property under
        // FrankenPHP worker mode. One unwritable log target must never silence every
        // other logger for the life of the (never-restarting) process. A regression to
        // a static `disabled` flag would fail here.
        $goodPath = $this->tempDir . '/good.log';
        $goodSink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $goodPath);
        $goodSink->write($this->record(LogLevel::Info, 'healthy line'));

        $this->assertStringContainsString('healthy line', (string) file_get_contents($goodPath));
    }

    public function testARotationLeavesItsNewArchivePlain(): void
    {
        $path = $this->tempDir . '/script.log';
        // Pre-fill past the 1 MB cap so the next line triggers a rotation.
        file_put_contents($path, str_repeat('x', 1024 * 1024 + 100));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));

        $archives = $this->archives();
        $this->assertCount(1, $archives, 'rotation produced exactly one archive');
        $this->assertStringEndsNotWith('.gz', $archives[0], 'another process may still be writing into it');
        $this->assertStringContainsString('xxxxx', (string) file_get_contents($archives[0]));

        $current = (string) file_get_contents($path);
        $this->assertStringContainsString('fresh line', $current);
        $this->assertStringNotContainsString('xxxxx', $current);
    }

    /**
     * Another process appending to the same log keeps its handle on the renamed file until
     * its own recheck. Session 136 found 40 lines of an Emby lane missing at one rotation,
     * and a large library's second purge lost 165,000 lines this way in one scan log.
     */
    public function testALineAnotherWriterAddsAfterTheRotationIsKept(): void
    {
        $path = $this->tempDir . '/library-scan.log';
        $config = $this->makeConfig(['maxLogFileMb' => 1]);
        $options = $this->makeRunOptions(['maxLogFileMb' => 1]);
        $sibling = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $config, $options, $path);
        $sibling->write($this->record(LogLevel::Info, 'sibling before'));
        file_put_contents($path, str_repeat('x', 1024 * 1024 + 100), FILE_APPEND);

        $rotator = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $config, $options, $path);
        $rotator->write($this->record(LogLevel::Info, 'rotator after'));
        $sibling->write($this->record(LogLevel::Info, 'sibling after'));
        $sibling->close();
        $rotator->close();

        $all = '';
        foreach ([$path, ...$this->archives()] as $file) {
            $all .= (string) file_get_contents((str_ends_with($file, '.gz') ? 'compress.zlib://' : '') . $file);
        }
        $this->assertStringContainsString('sibling before', $all);
        $this->assertStringContainsString('rotator after', $all);
        $this->assertStringContainsString('sibling after', $all, 'the line went into an archive the rotation deleted');
    }

    public function testARotationCompressesTheArchivesThatHaveSettled(): void
    {
        // Proves the archive is really deflated rather than merely renamed to .gz:
        // 1 MB of repeating text compresses to a few KB.
        $path = $this->tempDir . '/script.log';
        $settled = $path . '.' . gmdate('Ymd-His', time() - SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS - 5);
        file_put_contents($settled, str_repeat('compress me ', 90000)); // ~1.08 MB
        $young = $path . '.' . gmdate('Ymd-His', time() - SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS + 30);
        file_put_contents($young, 'still taking lines');
        file_put_contents($path, str_repeat('x', 1024 * 1024 + 100));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));

        $this->assertFileDoesNotExist($settled);
        $this->assertFileExists($settled . '.gz');
        $this->assertLessThan(100 * 1024, (int) filesize($settled . '.gz'), 'archive should be an order of magnitude smaller');
        $this->assertStringContainsString('compress me', (string) file_get_contents('compress.zlib://' . $settled . '.gz'));
        $this->assertFileExists($young);
        $this->assertCount(3, $this->archives(), 'the settled one compressed, the young one and the new one plain');
    }

    public function testASettledArchiveKeepsItsModificationTime(): void
    {
        // Retention is decided on mtime. If gzip stamped the archive with the
        // compression time instead, every archive would restart its clock at
        // rotation and nothing would ever age out of the log directory.
        $path = $this->tempDir . '/script.log';
        $settled = $path . '.' . gmdate('Ymd-His', time() - SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS - 5);
        file_put_contents($settled, 'old lines');
        $old = time() - 86400 * 10;
        touch($settled, $old);
        file_put_contents($path, str_repeat('x', 1024 * 1024 + 100));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));

        clearstatcache();
        $this->assertSame($old, filemtime($settled . '.gz'));
    }

    /**
     * A process writes its first lines before it loads the database settings, and the cap
     * waits for them. The file is past the registry default of 10 MB and under the user's
     * 100 MB, so it stays whole until the user's cap is the one being read.
     */
    public function testTheCapWaitsForTheProcessToLoadItsDatabaseSettings(): void
    {
        $path = $this->tempDir . '/library-scan.log';
        $default = SettingsRegistry::defaultInt('logging.max_log_file_mb');
        file_put_contents($path, str_repeat('x', $default * 1024 * 1024 + 100));
        $config = self::configBeforeItsDatabaseSettings();
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->makeRunOptions(), $path);

        $sink->write($this->record(LogLevel::Info, 'opening the database'));
        self::assertSame([], $this->archives(), 'the registry default is not the cap to apply');

        $config->setDatabaseSettings(['logging.max_log_file_mb' => '100']);
        $sink->write($this->record(LogLevel::Info, 'settings loaded'));
        self::assertSame([], $this->archives(), 'the file is under the cap the user chose');

        $config->setDatabaseSettings(['logging.max_log_file_mb' => '1']);
        $sink->write($this->record(LogLevel::Info, 'cap lowered'));
        $sink->close();
        $archives = $this->archives();
        self::assertCount(1, $archives);
        $archived = (string) file_get_contents($archives[0]);
        self::assertStringContainsString('opening the database', $archived);
        self::assertStringContainsString('settings loaded', $archived);
        self::assertStringContainsString('cap lowered', (string) file_get_contents($path));
    }

    public function testRotatesFromOwnWritesViaTrackedSize(): void
    {
        // No pre-fill: the sink's own appends must cross the 1 MB cap through its
        // in-memory size tracking (it no longer stats the file per line). Kills:
        // forgetting to advance the tracked size after a write. The fast path
        // would then never see the cap coming and rotation would silently stop.
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);

        $chunk = str_repeat('y', 64 * 1024);
        for ($i = 0; $i < 17; $i++) { // ≈ 1.06 MB of writes against a 1 MB cap
            $sink->write($this->record(LogLevel::Info, $chunk));
        }

        $this->assertCount(1, $this->archives());
        clearstatcache();
        $this->assertLessThan(1024 * 1024, (int) filesize($path), 'current file restarted fresh after rotation');
    }

    public function testTwoRotationsInTheSameSecondKeepBothArchives(): void
    {
        // The old scheme rotated to a fixed `.1` and overwrote the previous archive.
        // Same-second rotations must now land side by side instead of eating each
        // other. This is what makes a retention window meaningful.
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);

        $chunk = str_repeat('z', 256 * 1024);
        for ($i = 0; $i < 12; $i++) { // several full 1 MB cycles, all within one second
            $sink->write($this->record(LogLevel::Info, $chunk));
        }

        // Under the old fixed-`.1` scheme this would be 1 however many times it rotated.
        $this->assertGreaterThanOrEqual(2, count($this->archives()));

        // The sink caches the handle it writes through, and on Windows an open handle
        // refuses the unlink of the file under it.
        $sink->close();
    }

    public function testSinkKeepsWorkingWhenAnotherProcessRotatedTheFileFirst(): void
    {
        // A sibling worker sharing app.log wins the race and the file is simply gone
        // when this sink tries to rename it. That is a completed rotation, not a write
        // failure: counting it as one would suspend the sink after two.
        $path = $this->tempDir . '/app.log';
        file_put_contents($path, str_repeat('x', 1024 * 1024 + 100));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['maxLogFileMb' => 1]), $this->makeRunOptions(['maxLogFileMb' => 1]), $path);
        // Sink observed the oversized file, then the "other process" takes it away.
        rename($path, $this->tempDir . '/app.log.20260724-040000');

        $sink->write($this->record(LogLevel::Info, 'after the race'));
        $sink->write($this->record(LogLevel::Info, 'still logging'));

        $current = (string) file_get_contents($path);
        $this->assertStringContainsString('after the race', $current);
        $this->assertStringContainsString('still logging', $current, 'the sink must not have suspended itself');
    }

    public function testReopensAfterAnExternalRotatorRenamesTheFile(): void
    {
        // The production failure this exists for: logrotate renames app.log and creates
        // a fresh one, but the handle follows the inode, not the name. Under FrankenPHP
        // worker mode the process lives for days, so every later line went into the
        // renamed file and the live app.log stayed empty. On 2026-08-01 that took
        // a large library's logging out for a week. The sink must notice and reattach.
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);
        $sink->write($this->record(LogLevel::Info, 'before the rotation'));

        rename($path, $this->tempDir . '/app.log.1');

        // The recheck rides the size cadence, so the reattachment costs at most
        // LOG_SINK_SIZE_RECHECK_BYTES of output. This writes past that.
        $chunk = str_repeat('q', 32 * 1024);
        for ($i = 0; $i < 10; $i++) {
            $sink->write($this->record(LogLevel::Info, $chunk));
        }
        $sink->write($this->record(LogLevel::Info, 'after the rotation'));

        $this->assertStringContainsString(
            'after the rotation',
            (string) file_get_contents($path),
            'the sink kept writing into the renamed file instead of reattaching to the name',
        );
        $this->assertStringContainsString(
            'before the rotation',
            (string) file_get_contents($this->tempDir . '/app.log.1'),
            'the pre-rotation lines belong to the archive, not to the new file',
        );
    }

    public function testReopensWhenAnExternalRotatorTakesTheFileWithoutReplacingIt(): void
    {
        // logrotate without `create`, or a plain `mv`: nothing takes the name's place.
        // Detaching still has to be noticed. The sink recreates the file itself.
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);
        $sink->write($this->record(LogLevel::Info, 'first'));

        rename($path, $this->tempDir . '/app.log.moved');
        $this->assertFileDoesNotExist($path);

        $chunk = str_repeat('r', 32 * 1024);
        for ($i = 0; $i < 10; $i++) {
            $sink->write($this->record(LogLevel::Info, $chunk));
        }
        $sink->write($this->record(LogLevel::Info, 'recreated'));

        $this->assertStringContainsString('recreated', (string) file_get_contents($path));
    }

    public function testRotatesAFileWhoseFirstLineIsAWeekOld(): void
    {
        // A slow log never reaches the size cap, and only an archive expires, so without
        // this its lines outlive any retention setting.
        $path = $this->tempDir . '/prune-history-and-logs.log';
        $age = SettingsRegistry::LOG_ROTATION_AGE_DAYS * 86400 + 60;
        file_put_contents($path, self::lineAged($age, 'last week') . self::lineAged(3600, 'an hour ago'));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));
        $sink->close();

        $archives = $this->archives();
        $this->assertCount(1, $archives, 'a week-old first line rotates the file whatever its size');
        $this->assertStringContainsString('last week', (string) file_get_contents('compress.zlib://' . $archives[0]));
        $current = (string) file_get_contents($path);
        $this->assertStringContainsString('fresh line', $current);
        $this->assertStringNotContainsString('last week', $current);
    }

    public function testKeepsAFileWhoseFirstLineIsUnderAWeekOld(): void
    {
        $path = $this->tempDir . '/prune-history-and-logs.log';
        $age = SettingsRegistry::LOG_ROTATION_AGE_DAYS * 86400 - 3600;
        file_put_contents($path, self::lineAged($age, 'six days ago'));

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));
        $sink->close();

        $this->assertSame([], $this->archives());
        $this->assertStringContainsString('six days ago', (string) file_get_contents($path));
    }

    public function testAFileThatDoesNotStartWithALogLineRotatesBySizeAlone(): void
    {
        // Something other than this app wrote the first line, so its age is unknown. Its
        // mtime is the last write, which says nothing about the oldest line.
        $path = $this->tempDir . '/vendor.log';
        file_put_contents($path, 'vendor tool v2 started' . PHP_EOL);
        touch($path, time() - 86400 * 400);

        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);
        $sink->write($this->record(LogLevel::Info, 'fresh line'));
        $sink->close();

        $this->assertSame([], $this->archives());
        $this->assertStringContainsString('vendor tool v2 started', (string) file_get_contents($path));
    }

    public function testAQuietSinkRecreatesItsFileOnceTheTimeRecheckIsDue(): void
    {
        // A web worker holds database_errors.log for days and writes to it rarely, far
        // below the byte recheck. The maintenance sweep deletes the idle file. The next
        // error must land in a file someone can read, not in the deleted one.
        $path = $this->tempDir . '/database_errors.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);
        $sink->write($this->record(LogLevel::Error, 'first error'));

        $this->assertTrue(@unlink($path), 'the handle must not block the sweep deleting the file');
        self::expireRecheck($sink);
        $sink->write($this->record(LogLevel::Error, 'next error'));
        $sink->close();

        $this->assertStringContainsString('next error', (string) file_get_contents($path));
    }

    public function testAQuietSinkRotatesByAgeOnceTheTimeRecheckIsDue(): void
    {
        // The age test runs on the real stat only, so a long-lived sink that never
        // reaches the byte recheck depends on the time recheck to see a first line age.
        $path = $this->tempDir . '/app.log';
        file_put_contents($path, self::lineAged(3600, 'an hour ago'));
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);
        $sink->write($this->record(LogLevel::Info, 'still young'));
        $this->assertSame([], $this->archives());

        // The file ages a week while the sink holds it open. Rewriting the first line in
        // place stands in for the clock, and it keeps the size, so the handle still looks
        // attached and only the age can rotate the file.
        $aged = self::lineAged(SettingsRegistry::LOG_ROTATION_AGE_DAYS * 86400 + 60, 'an hour ago');
        $body = (string) file_get_contents($path);
        file_put_contents($path, $aged . substr($body, strlen($aged)));
        $sink->write($this->record(LogLevel::Info, 'within the minute'));
        $this->assertSame([], $this->archives(), 'no real stat is due yet, so the age is not seen');

        self::expireRecheck($sink);
        $sink->write($this->record(LogLevel::Info, 'a week later'));
        $sink->close();

        $this->assertCount(1, $this->archives());
        $this->assertStringContainsString('a week later', (string) file_get_contents($path));
        $this->assertStringNotContainsString('within the minute', (string) file_get_contents($path));
    }

    public function testKeepsOneHandleWhileTheFileIsUntouched(): void
    {
        // The guard against overcorrecting: if the identity check were wrong about its
        // own file it would close and reopen on every recheck, and. Worse. A stale
        // tracked size after a phantom "rotation" would break the real cap. Writing
        // well past the recheck cadence against an untouched file must still land every
        // line, in order, in one file.
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);

        $chunk = str_repeat('s', 32 * 1024);
        for ($i = 0; $i < 20; $i++) { // 640 KB. Several rechecks
            $sink->write($this->record(LogLevel::Info, $chunk));
        }
        $sink->write($this->record(LogLevel::Info, 'final line'));

        $this->assertSame([], $this->archives(), 'no rotation was due under the 50 MB cap');
        $this->assertStringContainsString('final line', (string) file_get_contents($path));
        $this->assertGreaterThan(640 * 1024, (int) filesize($path), 'every chunk landed in the one file');
    }

    public function testSuspensionAfterRepeatedFailuresIsACooldownNotAPermanentLatch(): void
    {
        // The old flag was permanent, so a momentarily unwritable target silenced that
        // log for the life of the process. Days, under worker mode. With the cooldown
        // served, a target that has come back must be picked up again with no restart.
        $path = $this->tempDir . '/blocked/app.log';
        $sink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            $path,
            false,
            0,
            $this->noticeSink(),
        );

        // The parent is a *file*, so mkdir and fopen both fail: two writes suspend it.
        file_put_contents($this->tempDir . '/blocked', 'in the way');
        $sink->write($this->record(LogLevel::Info, 'lost one'));
        $sink->write($this->record(LogLevel::Info, 'lost two'));
        $this->assertFileDoesNotExist($path);

        // The obstruction clears; with a zero cooldown the next write retries at once.
        unlink($this->tempDir . '/blocked');
        $sink->write($this->record(LogLevel::Info, 'back in business'));

        $this->assertStringContainsString('back in business', (string) file_get_contents($path));
    }

    /**
     * The suspension announces itself ONCE, whatever a wedged target does afterwards.
     *
     * The cooldown re-arms indefinitely, so a target that stays broken suspends again on
     * every retry. And a note per suspension is a line a minute, for the life of a
     * process that never restarts, drowning the console someone is reading to work out
     * why logging went quiet. It also has to be emitted at all: the sink is otherwise
     * silent by design, and this is the only thing that says a log stopped growing
     * because it could not be written rather than because nothing happened.
     */
    public function testTheSuspensionIsAnnouncedExactlyOnceHoweverLongTheTargetStaysBroken(): void
    {
        $path = $this->tempDir . '/blocked/app.log';
        $sink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            $path,
            false,
            0,
            $this->noticeSink(),
        );

        file_put_contents($this->tempDir . '/blocked', 'in the way');
        for ($i = 0; $i < 6; $i++) {
            $sink->write($this->record(LogLevel::Info, 'lost ' . $i));
        }

        self::assertCount(1, $this->notices);
        self::assertStringContainsString($path, $this->notices[0], 'the note must name the target that went quiet');
    }

    /** One failure is a retry, not a suspension. Nothing is announced yet. */
    public function testASingleFailureAnnouncesNothing(): void
    {
        $path = $this->tempDir . '/blocked/app.log';
        $sink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            $path,
            false,
            0,
            $this->noticeSink(),
        );

        file_put_contents($this->tempDir . '/blocked', 'in the way');
        $sink->write($this->record(LogLevel::Info, 'lost one'));

        self::assertSame([], $this->notices);
    }

    /**
     *  With no sink supplied, the note reaches the REAL stderr. Asserted from a child
     * process, because that is the only place the claim can be observed.
     *
     * A seam whose default swallows is worse than no seam: this note is the sole signal
     * that a log target has gone away, and "the sink was called" would pass just as
     * happily against a stub that discards. The child builds the sink the way production
     * does. Five arguments, no sink. So it exercises the `??` binding as well as the
     * default itself. It writes nothing to THIS process's STDERR, because proc_open gives
     * it its own pipe, so asserting this does not reintroduce the trap-8 leak the seam
     * exists to close.
     */
    public function testWithNoSinkSuppliedTheNoticeReachesTheRealStderr(): void
    {
        $blocked = $this->tempDir . '/blocked-child';
        file_put_contents($blocked, 'in the way');

        $script = $this->tempDir . '/default-sink-child.php';
        file_put_contents($script, sprintf(
            "<?php\nrequire %s;\n"
            . "\$config = new class extends \\App\\Config\\Config {\n"
            . "    public function __construct() {}\n"
            . "    public function settingInt(string \$key): int { return 50; }\n"
            . "};\n"
            . "\$sink = new \\App\\Core\\Logging\\FileLogSink(\n"
            . "    new \\App\\Core\\Utils\\SystemMonotonicClock(),\n"
            . "    \$config,\n"
            . "    \\Tests\\Support\\RunOptionsFactory::with([]),\n"
            . "    %s,\n"
            . "    false,\n"
            . "    0,\n"
            . ");\n"
            . "\$record = new \\App\\Core\\Logging\\LogRecord(\n"
            . "    \\App\\Core\\Models\\LogLevel::Info, 'x', '2026-07-11 14:32:05.123 +02:00', 'worker', 4242\n"
            . ");\n"
            . "\$sink->write(\$record);\n\$sink->write(\$record);\n",
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            var_export($blocked . '/app.log', true),
        ));

        $process = proc_open(
            [PHP_BINARY, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'could not spawn the child interpreter');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertStringContainsString(
            'file logging suspended',
            $stderr,
            'the default sink must reach the real STDERR — it is the only notice a wedged log target gives. '
            . "Child stdout was: {$stdout}",
        );
    }

    public function testStaysQuietWhileTheCooldownIsUnserved(): void
    {
        // The other half of the contract: the retry is rate-limited, not attempted per
        // line. With the default cooldown the sink must not touch a target that came
        // back a millisecond later. Otherwise a broken disk means a failed open per
        // log line.
        $path = $this->tempDir . '/blocked/app.log';
        $sink = new FileLogSink(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->makeConfig(),
            $this->makeRunOptions(),
            $path,
            false,
            null,
            $this->noticeSink(),
        );

        file_put_contents($this->tempDir . '/blocked', 'in the way');
        $sink->write($this->record(LogLevel::Info, 'lost one'));
        $sink->write($this->record(LogLevel::Info, 'lost two'));

        unlink($this->tempDir . '/blocked');
        $sink->write($this->record(LogLevel::Info, 'too soon'));

        $this->assertFileDoesNotExist($path);
    }

    /**
     * Every rotated archive in the temp dir, live `.log` files excluded.
     *
     * @return list<string>
     * @phpstan-impure the directory changes between calls
     */
    private function archives(): array
    {
        $found = [];
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            if (\App\Core\Logging\LogArchive::isArchive($file)) {
                $found[] = $file;
            }
        }
        sort($found);

        return $found;
    }

    public function testStripsAnsiColorFromTheScriptLogLine(): void
    {
        $path = $this->tempDir . '/script.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path);

        $sink->write($this->record(LogLevel::Info, self::coloredMessage()));

        $contents = (string) file_get_contents($path);
        $this->assertStringNotContainsString("\e", $contents);
        // The point of the strip: a path-anchored grep has to match the line, which
        // it cannot when seven escape bytes sit between "File: " and the path.
        $this->assertStringContainsString('File: /media/Show S01E01.mkv', $contents);
    }

    public function testStripsAnsiColorFromTheMainLogLine(): void
    {
        // toMainLogLine() is a second render path; a strip applied to only one of the
        // two would still pass the test above.
        $path = $this->tempDir . '/app.log';
        $sink = new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $path, true);

        $sink->write($this->record(LogLevel::Info, self::coloredMessage()));

        $contents = (string) file_get_contents($path);
        $this->assertStringNotContainsString("\e", $contents);
        $this->assertStringContainsString('[worker:4242]: File: /media/Show S01E01.mkv', $contents);
    }

    private static function coloredMessage(): string
    {
        $display = new DisplayUtils();

        return 'File: ' . $display->color('dark gray') . '/media/Show S01E01.mkv' . $display->colorReset();
    }

    /**
     * A record stamped now by default. A stamp a week old is a first line the sink rotates
     * by age, so a fixed date here would make every case that writes twice rotate.
     */
    private function record(LogLevel $level, string $message, ?string $timestamp = null): LogRecord
    {
        $timestamp ??= (new \DateTimeImmutable())->format('Y-m-d H:i:s.v P');

        return new LogRecord($level, $message, $timestamp, 'worker', 4242);
    }

    /** A log line as this app writes it, stamped `$ageSeconds` ago. */
    private static function lineAged(int $ageSeconds, string $message): string
    {
        $stamp = (new \DateTimeImmutable('@' . (time() - $ageSeconds)))
            ->setTimezone(new \DateTimeZone('America/Los_Angeles'))
            ->format('Y-m-d H:i:s.v P');

        return '[INFO] ' . $stamp . ': ' . $message . PHP_EOL;
    }

    /** Moves the sink's last stat back past the time recheck, as a quiet minute would. */
    private static function expireRecheck(FileLogSink $sink): void
    {
        $property = new \ReflectionProperty(FileLogSink::class, 'statAt');
        $property->setValue($sink, (hrtime(true) / 1_000_000_000) - SettingsRegistry::LOG_SINK_RECHECK_SECONDS - 1);
    }

    /** A real Config that has not loaded its database settings, as a process at its first line. */
    private static function configBeforeItsDatabaseSettings(): Config
    {
        return new class extends Config {
            public function __construct() {}
        };
    }

    /**
     * The installation half of the sink's inputs. The rotation cap and nothing else.
     *
     * @param array{isWriteLogFile?: bool, isDryRun?: bool, maxLogFileMb?: int} $overrides
     */
    private function makeConfig(array $overrides = []): Config
    {
        $config = self::createStub(Config::class);
        // FileLogSink reads logging.max_log_file_mb through Config::settingInt(), once the
        // process has loaded its database settings.
        $config->method('hasDatabaseSettings')->willReturn(true);
        $config->method('settingInt')->willReturn($overrides['maxLogFileMb'] ?? 50);
        return $config;
    }

    /**
     * The process's half of the sink's inputs. Whether a log file takes the process's lines is the
     * only thing the sink asks; `dry_run` is passed through so a test can pin that a dry run still logs.
     *
     * @param array{isWriteLogFile?: bool, isDryRun?: bool, maxLogFileMb?: int} $overrides
     */
    private function makeRunOptions(array $overrides = []): RunOptions
    {
        return RunOptionsFactory::fromCli([
            'write-log-file' => $overrides['isWriteLogFile'] ?? true,
            'dry-run' => $overrides['isDryRun'] ?? false,
        ]);
    }
}
