<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\BootError;
use App\Core\Logging\LogPaths;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class BootErrorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Placeholder a static data provider leaves for the per-test temp root. */
    private const string TEMP_DIR_TOKEN = '{TEMP_DIR}';

    private string $tempDir;
    private string $tempConfigPath;

    /**
     * BootError's last-resort target, `{data root}/runtime/boot-error.log`.
     *
     * It used to be asserted against the *real* repo file, on the premise that the
     * path was a hard-coded constant with no setter. It never was one: it resolves
     * through {@see AppDataRoot::runtimeDir()}, and TABULARR_DATA_DIR moves it. Left as it
     * was, these tests scaffolded `<checkout>/data/runtime` on every run of the
     * suite. The decoy data root that makes a preview server started from this
     * checkout open an empty database and render every list blank.
     */
    private string $fallbackLog;

    /**
     * Every line BootError sends to stderr during this class, in call order.
     *
     * The sink is installed for the WHOLE class, not only by the cases that assert on it.
     * Nineteen cases here drive a class whose contract is "also write to stderr", and
     * fourteen of them wanted the file half. So 39,943 bytes of boot-error blocks and stack
     * traces went to the runner's real STDERR on every run. Infection reads a non-empty
     * STDERR as a failing suite and refuses the target while PHPUnit prints `OK` beside the
     * refusal (docs/TESTING.md "Mutation testing traps", trap 8), which is why all 24 files
     * of `src/Core/Logging` had never been mutated. Capturing beats silencing: the lines
     * become assertable, which is what {@see testCaptureWritesToBothLogFiles} and its
     * neighbors now do with them.
     *
     * @var list<string>
     */
    private array $stderrLines = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->stderrLines = [];
        BootError::setStderrSink(function (string $text): void {
            $this->stderrLines[] = $text;
        });

        $this->tempDir = $this->createTemporaryDirectory('booterror');

        // Give the fallback path somewhere disposable to land. The putenv alone is
        // not enough: resolve() memoizes for the process lifetime, so by the time
        // this test runs an earlier one has usually resolved already and the
        // override would never take.
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/data');
        AppDataRoot::resetForTests();
        $this->fallbackLog = $this->tempDir . '/data/runtime/boot-error.log';

        // Point BootError at a temp config instead of the real config.json.
        // This way the real config is never touched during tests. No
        // backup/restore dance and no risk of leaving garbage if a test
        // run is interrupted.
        $this->tempConfigPath = $this->tempDir . '/config.json';
        BootError::setConfigPath($this->tempConfigPath);
    }

    protected function tearDown(): void
    {
        // Reset BootError to its default config path so downstream tests
        // and production code are not affected.
        BootError::setConfigPath(null);
        // Process-wide static state: a leaked sink silences every test after this one.
        BootError::setStderrSink(null);

        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();


        parent::tearDown();
    }

    //
    //  Happy path: valid config → writes to both log files + stderr
    //

    /**
     * A capture leaves PHP's last error as it found it, because the shutdown function that
     * captures a fatal error runs before a task worker's guard, which reads that error to say
     * why the run failed. Here every file it tries refuses, as on a log folder it cannot write.
     */
    public function testACaptureLeavesTheLastErrorForTheNextShutdownFunction(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir(LogPaths::mainLogFile($logDir), 0777, true);
        mkdir(LogPaths::processLogFile($logDir, 'guarded-worker'), 0777, true);
        mkdir($this->fallbackLog, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        @file_get_contents($this->tempDir . '/the-error-the-guard-reads');
        $fatal = error_get_last();
        self::assertNotNull($fatal, 'the arrange step leaves an error');

        BootError::capture(new \ErrorException($fatal['message']), 'guarded-worker');
        self::assertSame($fatal, error_get_last(), 'capture');

        BootError::log('A line no file takes', 'guarded-worker');
        self::assertSame($fatal, error_get_last(), 'log');
    }

    /**
     * A capture that runs while this process holds the main log's lock through another
     * handle, as a sink interrupted under its lock does, waits a bounded time rather than
     * forever. Where the lock is advisory the line still lands, without the lock. On Windows
     * a held range refuses another handle's write, so there only the return is asserted.
     */
    public function testACaptureUnderAHeldLockReturnsInsteadOfWaitingForever(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);
        $mainLog = LogPaths::mainLogFile($logDir);
        $holder = fopen($mainLog, 'ab');
        self::assertIsResource($holder);
        self::assertTrue(flock($holder, LOCK_EX));

        $started = microtime(true);
        try {
            BootError::capture(new \RuntimeException('Captured under a held lock'), 'test-script');
        } finally {
            flock($holder, LOCK_UN);
            fclose($holder);
        }
        $waited = microtime(true) - $started;

        self::assertGreaterThanOrEqual(SettingsRegistry::BOOT_ERROR_LOCK_WAIT_SECONDS - 0.1, $waited, 'it asked for the lock for the whole wait');
        self::assertLessThan(SettingsRegistry::BOOT_ERROR_LOCK_WAIT_SECONDS + 2.0, $waited, 'it gave up on the lock rather than waiting for it');
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertStringContainsString('Captured under a held lock', (string) file_get_contents($mainLog));
        }
        self::assertStringContainsString('Captured under a held lock', (string) file_get_contents($logDir . '/test-script.log'), 'the process log, whose lock nobody held, takes the line');
    }

    public function testCaptureWritesToBothLogFiles(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);

        $this->createConfigJson([
            'log_dir' => $logDir,
        ]);

        $e = new \RuntimeException('Test boot error');
        BootError::capture($e, 'test-script');

        // The stderr half of the same write, from the class-wide sink. It is captured for
        // every case here so those bytes stay off the runner's STDERR; asserting it where
        // the file half is asserted is what makes the capture a test rather than a gag.
        self::assertCount(1, $this->stderrLines);
        self::assertStringContainsString('Test boot error', $this->stderrLines[0]);

        // The main log's name is derived through the resolver here and below, never
        // restated: it is declared once, in SettingsRegistry, and renaming it must
        // stay a one-line registry edit. (The override test keeps its literals. A
        // configured name is this test's own fixture, not the shared default.)
        $mainLog = LogPaths::mainLogFile($logDir);
        $processLog = $logDir . '/test-script.log';

        self::assertFileExists($mainLog, 'Main log should be created');
        self::assertFileExists($processLog, 'Process log should be created');

        $mainContent = (string) file_get_contents($mainLog);
        $processContent = (string) file_get_contents($processLog);

        // Both logs contain the BOOT-ERROR marker and exception details.
        self::assertStringContainsString('[BOOT-ERROR]', $mainContent);
        self::assertStringContainsString('[BOOT-ERROR]', $processContent);
        self::assertStringContainsString('Test boot error', $mainContent);
        self::assertStringContainsString('Test boot error', $processContent);
        self::assertStringContainsString('[test-script]', $mainContent);
        self::assertStringContainsString('[test-script]', $processContent);
        // Stack trace uses #0 format (PHP's getTraceAsString()).
        self::assertStringContainsString('#0', $mainContent);
    }

    public function testCaptureProducesCorrectFormat(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);

        $this->createConfigJson([
            'log_dir' => $logDir,
        ]);

        BootError::capture(new \RuntimeException('Format test'), 'worker');

        $mainLog = LogPaths::mainLogFile($logDir);
        $content = (string) file_get_contents($mainLog);

        // Format: [ERROR] Y-m-d H:i:s.v P [scriptName]: [BOOT-ERROR] message :: file:line
        // The timestamp carries millisecond precision + an explicit numeric offset,
        // matching the real Logger (configured host zone, never bare UTC).
        self::assertMatchesRegularExpression(
            '/^\[ERROR\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2} \[worker\]: \[BOOT-ERROR\] Format test :: .+:\d+$/m',
            $content,
        );

        // Trace lines follow (PHP's getTraceAsString() format: #0, #1, ...).
        self::assertStringContainsString('#0', $content);
    }

    public function testCaptureRespectsMainLogFilenameOverride(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);

        $this->createConfigJson([
            'log_dir'           => $logDir,
            'main_log_filename' => 'main.log',
        ]);

        BootError::capture(new \RuntimeException('Override test'), 'run');

        self::assertFileExists($logDir . '/main.log');
        self::assertFileDoesNotExist(LogPaths::mainLogFile($logDir));
    }

    /**
     *  End-to-end proof of the shared narrowing: whatever a hand-edited config.json puts
     * in these two keys, the file BootError actually writes is the file Config would have
     * named. Asserted against Config's own resolvers rather than a literal. A literal
     * would pin this test to today's coercion instead of to the agreement itself, which is
     * the property that matters. A bool used to split them: Config coerced `true` to `"1"`,
     * BootError rejected it and used `app.log`, and the boot error landed in a file the
     * Logger would never write to or rotate.
     *
     * @param mixed $rawDir      A `log_dir` value of a type JSON permits but a path is not
     *                           ({@see self::TEMP_DIR_TOKEN} stands in for the temp root,
     *                           which a static provider cannot reach)
     * @param mixed $rawFilename The same for `main_log_filename`
     */
    #[DataProvider('oddlyTypedLogSettings')]
    public function testCaptureNamesTheSameFileConfigWould(mixed $rawDir, mixed $rawFilename): void
    {
        if (is_string($rawDir)) {
            $rawDir = str_replace(self::TEMP_DIR_TOKEN, $this->tempDir, $rawDir);
        }

        // Resolve the directory the way Config::getLogDir() does. The configured value,
        // or {data root}/logs when it narrows to blank. Then create it, so resolution
        // rather than a missing directory decides where the line goes.
        $configured = LogPaths::configuredValue($rawDir);
        $expectedDir = $configured !== '' ? $configured : AppDataRoot::resolve() . '/logs';
        mkdir($expectedDir, 0777, true);

        $this->createConfigJson([
            'log_dir'           => $rawDir,
            'main_log_filename' => $rawFilename,
        ]);

        $marker = 'boot-error-typed-' . uniqid('', true);
        BootError::capture(new \RuntimeException($marker), 'run');

        $expected = LogPaths::mainLogFile($expectedDir, $rawFilename);

        self::assertStringContainsString(
            $marker,
            (string) file_get_contents($expected),
            'BootError must write to the main log Config names, not one of its own.',
        );
        self::assertFileDoesNotExist(
            $this->fallbackLog,
            'A resolvable log directory must not divert the line to the last-resort log.',
        );
    }

    /**
     * No relative `log_dir` case on purpose: a scalar like `true` narrows to the relative
     * path `1`, and exercising it would have the test create a stray directory in whatever
     * the working directory happens to be. Scalar coercion is pinned against Cast in
     * {@see LogPathsTest}; what needs proving end-to-end here is the agreement.
     *
     * @return array<string, array{mixed, mixed}>
     */
    public static function oddlyTypedLogSettings(): array
    {
        return [
            'bool filename'    => ['', true],
            'numeric filename' => ['', 7],
            'array filename'   => ['', ['app.log']],
            'null filename'    => ['', null],
            'padded filename'  => ['', '  padded.log  '],
            'padded dir'       => ['  ' . self::TEMP_DIR_TOKEN . '/padded-logs  ', ''],
            'array dir'        => [['/tmp'], ''],
            'null dir'         => [null, 'named.log'],
        ];
    }

    //
    //  Fallback path: broken / missing config
    //

    public function testCaptureFallsBackToTheRuntimeLogWhenConfigMissing(): void
    {
        // No config at all → resolveLogTargets bails → the line must still land
        // in the last-resort log. Asserting *where* it landed is the point: the
        // old version of this test only asserted that capture() didn't throw,
        // which stayed green even if the message vanished entirely.
        if (file_exists($this->tempConfigPath)) {
            unlink($this->tempConfigPath);
        }
        $marker = 'boot-error-missing-config-' . uniqid('', true);

        BootError::capture(new \RuntimeException($marker), 'test');

        $fallback = $this->readFallbackLog();
        self::assertStringContainsString($marker, $fallback);
        self::assertStringContainsString('[BOOT-ERROR]', $fallback);
        self::assertStringContainsString('[test]', $fallback);
    }

    public function testCaptureFallsBackToTheRuntimeLogWhenLogDirIsNotADirectory(): void
    {
        // resolveLogTargets checks `!is_dir($logDir) || !is_writable($logDir)`.
        // Pointing log_dir at a FILE trips the is_dir half deterministically on
        // every OS.
        //
        // Why not the read-only directory this test used to build: mkdir($dir, 0555)
        // does not make a directory unwritable on Windows. The mode is ignored, so
        // on the development host the fallback branch never executed and the test passed for the
        // wrong reason (it only ever asserted "didn't throw").
        $notADirectory = $this->tempDir . '/log_dir_is_actually_a_file';
        file_put_contents($notADirectory, 'not a directory');

        $this->createConfigJson(['log_dir' => $notADirectory]);
        $marker = 'boot-error-bad-logdir-' . uniqid('', true);

        BootError::capture(new \RuntimeException($marker), 'test');

        self::assertStringContainsString($marker, $this->readFallbackLog());
        // …and it did not try to write a primary log underneath the bogus path.
        self::assertFileDoesNotExist(LogPaths::mainLogFile($notADirectory));
    }

    public function testCaptureFallsBackToTheRuntimeLogWhenConfigIsMalformedJson(): void
    {
        // A half-written config.json is the realistic boot failure: json_decode
        // returns null, resolveLogTargets bails, the fallback carries the message.
        file_put_contents($this->tempConfigPath, '{"global_config": {"log_dir": ');
        $marker = 'boot-error-bad-json-' . uniqid('', true);

        BootError::capture(new \RuntimeException($marker), 'test');

        self::assertStringContainsString($marker, $this->readFallbackLog());
    }

    //
    //  logBlock(): several messages, one indivisible append
    //

    public function testLogBlockPrefixesEveryLineIndividually(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        BootError::logBlock(['|===|', '| Version: 1.2.3 |', '|===|'], 'index', 'INFO');

        $content = (string) file_get_contents(LogPaths::mainLogFile($logDir));
        $lines = array_values(array_filter(explode("\n", $content), static fn(string $l): bool => $l !== ''));

        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            // Each line stays greppable on its own. The block is not one long entry.
            self::assertStringStartsWith('[INFO] ', $line);
            self::assertStringContainsString('[index]:', $line);
        }
        self::assertStringContainsString('| Version: 1.2.3 |', $lines[1]);
    }

    /** A name a message marks is written as plain words to both log files and to stderr, because a log is plain text a person reads and sends. */
    public function testAMarkedNameIsWrittenAsPlainWords(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        BootError::log(NameMark::fromStars('Settings → Status says so, and *Optimize Databases* checks it.'), 'index');

        $written = [(string) file_get_contents(LogPaths::mainLogFile($logDir)), (string) file_get_contents($logDir . '/index.log'), implode('', $this->stderrLines)];
        foreach ($written as $text) {
            self::assertStringContainsString('Settings → Status says so, and Optimize Databases checks it.', $text);
        }
    }

    /**
     *  The reason logBlock() exists rather than a loop over log(): every FrankenPHP
     * worker thread writes into the same file at boot, and a per-line append lets
     * another thread's line land inside the banner box. One locked append per target
     * is what keeps the block contiguous.
     */
    public function testLogBlockWritesTheWholeBlockInOneAppend(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        $mainLog = LogPaths::mainLogFile($logDir);
        file_put_contents($mainLog, "[INFO] pre-existing line\n");

        BootError::logBlock(['first', 'middle', 'last'], 'index', 'INFO');

        $lines = array_values(array_filter(
            explode("\n", (string) file_get_contents($mainLog)),
            static fn(string $l): bool => $l !== '',
        ));

        self::assertSame('[INFO] pre-existing line', $lines[0]);
        self::assertStringContainsString('first', $lines[1]);
        self::assertStringContainsString('middle', $lines[2]);
        self::assertStringContainsString('last', $lines[3]);
        self::assertCount(4, $lines);
    }

    public function testLogBlockWritesToBothLogFiles(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        BootError::logBlock(['banner line'], 'index', 'INFO');

        self::assertStringContainsString('banner line', (string) file_get_contents(LogPaths::mainLogFile($logDir)));
        self::assertStringContainsString('banner line', (string) file_get_contents($logDir . '/index.log'));
    }

    /** A container's stderr is the log its user reads, so a block can be short there and whole in the files. */
    public function testLogBlockCanBeShortOnStderr(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);
        $stderr = [];
        BootError::setStderrSink(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        try {
            BootError::logBlock(['first', 'last'], 'index', 'INFO', ['short']);
            BootError::logBlock(['only in the files'], 'index', 'INFO', []);
            BootError::logBlock(['everywhere'], 'index', 'INFO');
        } finally {
            BootError::setStderrSink(null);
        }

        $files = (string) file_get_contents(LogPaths::mainLogFile($logDir));
        foreach (['first', 'last', 'only in the files', 'everywhere'] as $line) {
            self::assertStringContainsString($line, $files);
        }
        self::assertStringNotContainsString('short', $files);
        self::assertCount(2, $stderr);
        self::assertStringEndsWith("[index]: short\n", $stderr[0]);
        self::assertStringEndsWith("[index]: everywhere\n", $stderr[1]);
    }

    public function testLogBlockWritesNothingForAnEmptyBlock(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        BootError::logBlock([], 'index', 'INFO');

        self::assertFileDoesNotExist(LogPaths::mainLogFile($logDir));
    }

    /**
     * Reversed from the original contract, deliberately. The fallback file's mere
     * presence is reported by {@see \App\Core\Logging\BootErrorHealthCheck} as an ERROR
     * ("the app recorded an error while starting up"), and on a data root with no
     * config.json yet. A fresh install's first boot. Every INFO breadcrumb routed
     * here would greet the new install with a red badge. Informational lines settle for
     * stderr; anything WARNING or worse still lands in the file.
     */
    public function testLogBlockKeepsInfoLinesOutOfTheFallbackWhenConfigMissing(): void
    {
        BootError::logBlock(['boot-banner-' . uniqid('', true)], 'index', 'INFO');

        self::assertFileDoesNotExist($this->fallbackLog);
    }

    public function testLogBlockFallsBackToTheRuntimeLogForWarningsWhenConfigMissing(): void
    {
        $marker = 'boot-warning-fallback-' . uniqid('', true);

        BootError::logBlock([$marker], 'index', 'WARNING');

        self::assertStringContainsString($marker, $this->readFallbackLog());
    }

    /** log() is now a one-message block; its established format must not have moved. */
    public function testLogStillProducesASingleFormattedLine(): void
    {
        $logDir = $this->tempDir . '/logs';
        mkdir($logDir, 0777, true);
        $this->createConfigJson(['log_dir' => $logDir]);

        BootError::log('Worker boot: background services ok', 'index', 'INFO');

        $content = (string) file_get_contents(LogPaths::mainLogFile($logDir));

        self::assertMatchesRegularExpression(
            '/^\[INFO\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2} \[index\]: Worker boot: background services ok\n$/',
            $content,
        );
    }

    //
    //  The stderr seam
    //

    /**
     * Every line that reaches the log files reaches stderr too. Through the seam.
     *
     * The seam exists so a test whose subject reports through this class can keep those bytes
     * off the runner's real STDERR: Infection reads a non-empty STDERR as a failing suite and
     * refuses the whole directory while PHPUnit prints `OK` beside the refusal
     * (docs/TESTING.md "Mutation testing traps", trap 8). That is what kept
     * `DirectoryValidator` unmutatable.
     */
    public function testEveryLoggedLineAlsoReachesTheStderrSink(): void
    {
        $captured = [];
        BootError::setStderrSink(static function (string $text) use (&$captured): void {
            $captured[] = $text;
        });

        BootError::log('the sink saw this', 'index', 'WARNING');

        self::assertCount(1, $captured);
        self::assertStringContainsString('the sink saw this', $captured[0]);
        self::assertStringContainsString('[WARNING]', $captured[0]);
    }

    /**
     * A block is ONE call to the sink, not one per message. The same indivisibility
     * `logBlock()` gives each file target. A per-line sink write would let another
     * worker thread's line land in the middle of the startup banner on stderr, which is
     * the one place the banner is read on a detached runner.
     */
    public function testABlockReachesTheStderrSinkAsASingleWrite(): void
    {
        $captured = [];
        BootError::setStderrSink(static function (string $text) use (&$captured): void {
            $captured[] = $text;
        });

        BootError::logBlock(['first line', 'second line'], 'index', 'INFO');

        self::assertCount(1, $captured, 'a block must be one write, not one per message');
        self::assertStringContainsString('first line', $captured[0]);
        self::assertStringContainsString('second line', $captured[0]);
    }

    /** capture() goes through the same seam. Both writers, not just the message one. */
    public function testCaptureAlsoWritesThroughTheStderrSink(): void
    {
        $captured = [];
        BootError::setStderrSink(static function (string $text) use (&$captured): void {
            $captured[] = $text;
        });

        BootError::capture(new \RuntimeException('captured through the seam'), 'run');

        self::assertCount(1, $captured);
        self::assertStringContainsString('captured through the seam', $captured[0]);
        self::assertStringContainsString('[BOOT-ERROR]', $captured[0]);
    }

    /**
     * Null CLEARS the override rather than stacking a second one on top of it. The
     * replaced closure never fires again.
     *
     * The other half of the claim, that what null restores is the real stderr and not
     * a no-op, is asserted by {@see testTheDefaultSinkWritesToTheRealStderr}, whose
     * child nulls an installed sink before it logs. It has to live there: proving it
     * in-process means writing to the runner's own STDERR, which is the trap-8 leak
     * this class's sink exists to close.
     */
    public function testSettingTheSinkToNullClearsTheOverride(): void
    {
        $replaced = [];
        BootError::setStderrSink(static function (string $text) use (&$replaced): void {
            $replaced[] = $text;
        });
        BootError::setStderrSink(null);

        $successor = [];
        BootError::setStderrSink(static function (string $text) use (&$successor): void {
            $successor[] = $text;
        });
        BootError::log('this must not reach the replaced sink', 'index', 'INFO');

        self::assertSame([], $replaced, 'the cleared sink must not be called again');
        self::assertCount(1, $successor, 'and the line must still reach whatever is installed now');
    }

    /**
     *  The default sink IS stderr. Asserted from a child process, because that is the
     * only place the claim can be observed.
     *
     * A seam whose default is wrong is worse than no seam: this class is the app's only
     * output channel before the DI container exists, and a detached worker's stderr
     * redirect is its entire log. Asserting "the sink was called" would pass just as
     * happily against a stub that swallows, which is precisely the regression to catch.
     *
     * The child writes nothing to THIS process's STDERR. Proc_open gives it its own
     * pipe. So the test does not reintroduce the trap-8 leak it exists to remove.
     *
     * It reaches the default the way production never does but every test does: by
     * installing a swallowing sink and then nulling it. So this also carries the half
     * of {@see testSettingTheSinkToNullClearsTheOverride} that cannot be observed
     * in-process. If null left the swallower in place, or installed a no-op of its
     * own, the marker never reaches the child's stderr and this fails.
     */
    public function testTheDefaultSinkWritesToTheRealStderr(): void
    {
        $root = dirname(__DIR__, 4);
        $marker = 'default-sink-marker-' . bin2hex(random_bytes(4));

        $script = $this->tempDir . '/default-sink-child.php';
        file_put_contents($script, sprintf(
            "<?php\nrequire %s;\nputenv(%s);\n\\App\\Config\\AppDataRoot::resetForTests();\n"
            . "\\App\\Core\\Logging\\BootError::setConfigPath(%s);\n"
            . "\\App\\Core\\Logging\\BootError::setStderrSink(static fn (string \$t): null => null);\n"
            . "\\App\\Core\\Logging\\BootError::setStderrSink(null);\n"
            . "\\App\\Core\\Logging\\BootError::log(%s, 'child', 'ERROR');\n",
            var_export($root . '/vendor/autoload.php', true),
            var_export(\App\Config\AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/child-data', true),
            var_export($this->tempDir . '/no-such-config.json', true),
            var_export($marker, true),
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
            $marker,
            $stderr,
            'the default sink must write to the real STDERR — a detached worker has no other log',
        );
        self::assertStringNotContainsString($marker, $stdout, 'stderr, not stdout');
    }

    /**
     * The built-in server defines no STDERR constant, as FrankenPHP does not, and the line still
     * reaches the server's stderr, which is the journal under systemd.
     */
    public function testTheDefaultSinkReachesStderrUnderAServerSapi(): void
    {
        $root = dirname(__DIR__, 4);
        $marker = 'server-sink-marker-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/web');
        file_put_contents($this->tempDir . '/web/index.php', sprintf(
            "<?php\nrequire %s;\nputenv(%s);\n\\App\\Config\\AppDataRoot::resetForTests();\n"
            . "\\App\\Core\\Logging\\BootError::setConfigPath(%s);\n"
            . "echo defined('STDERR') ? 'defined' : 'undefined';\n"
            . "\\App\\Core\\Logging\\BootError::log(%s, 'index', 'INFO');\n",
            var_export($root . '/vendor/autoload.php', true),
            var_export(\App\Config\AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/server-data', true),
            var_export($this->tempDir . '/no-such-config.json', true),
            var_export($marker, true),
        ));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', $address, '-t', $this->tempDir . '/web', $this->tempDir . '/web/index.php'],
            [1 => ['file', $this->tempDir . '/server.out', 'w'], 2 => ['file', $this->tempDir . '/server.err', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        try {
            $body = false;
            $deadline = microtime(true) + 10;
            while ($body === false && microtime(true) < $deadline) {
                usleep(100_000);
                $body = @file_get_contents('http://' . $address . '/');
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        self::assertSame('undefined', $body, 'The server SAPI defines no STDERR constant.');
        self::assertStringContainsString($marker, (string) file_get_contents($this->tempDir . '/server.err'));
    }

    //
    //  Helpers
    //

    /**
     * Write the temp config.json with the given global_config overrides
     * merged into a minimal base. BootError reads this via setConfigPath().
     *
     * @param array<string, mixed> $globalOverrides Raw values, so a case may write a non-string
     *                                              to mimic a hand-edited config.json.
     */
    private function createConfigJson(array $globalOverrides): void
    {
        $base = [
            'global_config' => array_merge([
                'log_dir'       => '',
                'db_dir'        => $this->tempDir . '/db',
                'trash_dir'     => $this->tempDir . '/trash',
                'temp_dir'      => $this->tempDir . '/temp',
                'transcode_dir' => $this->tempDir . '/transcode',
            ], $globalOverrides),
            'libraries'     => [],
            'connections'   => [],
        ];

        file_put_contents($this->tempConfigPath, json_encode($base, JSON_PRETTY_PRINT));
    }

    /**
     * Read the last-resort log. Fails loudly rather than returning '' so a
     * missing file can never masquerade as "the marker isn't there".
     */
    private function readFallbackLog(): string
    {
        self::assertFileExists(
            $this->fallbackLog,
            'BootError should have created its fallback log at ' . $this->fallbackLog,
        );
        return (string) file_get_contents($this->fallbackLog);
    }
}
