<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\AppDataRoot;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\BootError;
use App\Core\Logging\BootErrorHealthCheck;
use App\Core\Logging\BootErrorLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Read access to the one log the UI could never show.
 *
 * `runtime/boot-error.log` is written when the configured log directory could not be
 * resolved, which is exactly when an operator most needs to read something. And
 * {@see \App\Core\Logging\LogDirectoryLister} enumerates that configured directory, so
 * the file has never appeared under Settings → Logs at all.
 *
 * These cases write to the real resolved path rather than a fixture path, because the
 * class's whole job is to agree with {@see BootError} about where that is; a test that
 * supplied its own path would pass while pointing at a file nothing writes.
 */
final class BootErrorLogTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private BootErrorLog $log;
    private string $path = '';
    private string $dataRoot = '';
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        // The data root is pointed at a temp directory for two reasons. The obvious one
        // is that these cases write and clear the boot-error log, and the real one on
        // this machine is a diagnostic nobody should lose to a test run.
        //
        // The load-bearing one is that resolving AppDataRoot without an override
        // scaffolds a `data/` directory inside the checkout. A decoy the phpunit.xml
        // guard fails the build over, because a preview server later started without
        // TABULARR_DATA_DIR opens the empty database inside it and renders every list as blank.
        // The putenv alone is not enough: resolve() memoizes for the process lifetime,
        // so an earlier test has usually resolved already and the override never takes.
        $this->dataRoot = $this->createTemporaryDirectory('boot-error-log');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->dataRoot);
        AppDataRoot::resetForTests();

        // Every line these cases write goes to stderr as well as to the file. That is
        // BootError's contract. Left on the real STDERR, Infection reads it as a failing
        // suite and refuses the whole target while PHPUnit prints `OK` beside the refusal
        // (docs/TESTING.md "Mutation testing traps", trap 8). The file half is what is under
        // test here; BootErrorTest owns the stderr half.
        BootError::setStderrSink(static function (string $text): void {});

        $this->log = new BootErrorLog();
        $this->path = $this->log->path();
        @mkdir(dirname($this->path), 0o777, true);
    }

    /**
     * Clearing a log that was never written creates nothing.
     *
     * `clear()` truncates rather than unlinks so a concurrent panic write cannot race it
     *. But that reasoning applies to a file that exists. Writing an empty one where
     * there was none puts a `boot-error.log` in the runtime directory of an install that
     * has never had a boot error, which is the file {@see BootErrorHealthCheck} watches
     * for; the size check keeps the badge off, and the file is still a lie on disk.
     */
    public function testClearingWhenThereIsNoLogCreatesNoFile(): void
    {
        @unlink($this->path);

        $result = $this->log->clear();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($this->path);
    }

    protected function tearDown(): void
    {
        // Process-wide static state: a leaked sink silences every test after this one.
        BootError::setStderrSink(null);

        @rmdir(dirname($this->path));

        if ($this->previousDataDir === false) {
            putenv(AppDataRoot::ENV_VAR);
        } else {
            putenv(AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        }
        AppDataRoot::resetForTests();
    }

    public function testReportsNothingWhenNoBootErrorWasRecorded(): void
    {
        self::assertFalse($this->log->hasEntries());
        self::assertNull($this->log->lastWrittenAt());
        self::assertSame([], $this->log->tail());
    }

    public function testReadsBackTheLinesItWasGiven(): void
    {
        file_put_contents($this->path, "first line\nsecond line\n");

        self::assertTrue($this->log->hasEntries());
        self::assertSame(['first line', 'second line'], $this->log->tail());
        self::assertIsInt($this->log->lastWrittenAt());
    }

    /** A boot log is a tail, not a file dump: enough for a stack trace, bounded. */
    public function testTailIsCappedAtFortyLinesAndKeepsTheNewest(): void
    {
        $lines = [];
        for ($i = 1; $i <= 60; $i++) {
            $lines[] = 'line ' . $i;
        }
        file_put_contents($this->path, implode("\n", $lines) . "\n");

        $tail = $this->log->tail();

        self::assertCount(40, $tail);
        self::assertSame('line 21', $tail[0]);
        self::assertSame('line 60', $tail[39]);
    }

    /**
     * Cleared by truncation, not deletion. BootError appends with LOCK_EX and never
     * creates the directory, so leaving the empty file in place keeps the target it
     * expects instead of racing a concurrent panic write.
     */
    public function testClearEmptiesTheFileWithoutRemovingIt(): void
    {
        file_put_contents($this->path, "boom\n");

        $result = $this->log->clear();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($this->path);
        self::assertFalse($this->log->hasEntries());
    }

    /** An empty file is what clear() leaves behind; reporting it would be unacknowledgeable. */
    public function testAnEmptyFileIsNotTreatedAsARecordedError(): void
    {
        file_put_contents($this->path, '');

        self::assertFalse($this->log->hasEntries());
    }

    public function testClearingWhenThereIsNothingToClearSucceeds(): void
    {
        $result = $this->log->clear();

        self::assertTrue($result->isSuccess());
    }

    public function testHealthCheckStaysSilentUntilSomethingIsRecorded(): void
    {
        self::assertSame([], (new BootErrorHealthCheck($this->log))->issues());
    }

    /**
     * An INFO breadcrumb must never create the fallback file. bin/migrate.php logs
     * through BootError because it runs pre-DI, and on a data root with no config.json
     * yet. A fresh install's first boot. The normal targets are unresolvable. Routing
     * that breadcrumb into boot-error.log would make {@see BootErrorHealthCheck} greet
     * a brand-new install with a red "recorded an error while starting up" badge over a
     * line that says "[INFO] Starting schema migration."
     */
    public function testAnInfoLineDoesNotBecomeARecordedBootError(): void
    {
        // No config.json exists under the temp data root, so the normal log targets
        // cannot resolve. Exactly the situation that used to trigger the fallback.
        BootError::log('Starting schema migration.', 'migrate', 'INFO');

        self::assertFalse($this->log->hasEntries());
    }

    /** WARNING and worse still reach the fallback. The floor must not lose faults. */
    public function testAWarningStillLandsInTheFallbackFile(): void
    {
        BootError::log('Could not take the migration lock.', 'migrate', 'WARNING');

        self::assertTrue($this->log->hasEntries());
        self::assertStringContainsString(
            'Could not take the migration lock',
            implode("\n", $this->log->tail()),
        );
    }

    /**
     * An error, not a warning: a missing binary is a feature that will not run, while
     * this is the app saying it could not assemble itself. And saying so in a file the
     * operator would otherwise have to already know about to find.
     */
    public function testHealthCheckReportsAnErrorNamingTheFile(): void
    {
        file_put_contents($this->path, "[ERROR] [BOOT-ERROR] something broke\n");

        $issues = (new BootErrorHealthCheck($this->log))->issues();

        self::assertCount(1, $issues);
        self::assertSame('boot.errors', $issues[0]->key);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
        self::assertStringContainsString($this->path, $issues[0]->message);
        self::assertTrue($issues[0]->hasAction());
    }
}
