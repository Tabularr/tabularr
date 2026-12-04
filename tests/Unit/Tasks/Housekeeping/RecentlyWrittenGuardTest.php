<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\RetiredArtifactRemover;
use App\Tasks\Housekeeping\SessionFileSweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Both sides of "recently written", for the two sweepers that own one.
 *
 * {@see RetiredArtifactRemover} and {@see SessionFileSweeper} each delete files nothing
 * else in the app looks at, and each is held back by a single `>= $cutoff` comparison.
 * An Infection run named them as the behavioral residue of `src/Tasks/System`: a test that
 * writes a file "60 seconds old" and one "30 days old" proves nothing about where the
 * line is, so the comparison could be moved, inverted, or turned into a strict one
 * without any test noticing.
 *
 * Where the line sits is the whole safety argument. One second inside it, a file the
 * retired process may still be writing is kept; one second outside, a 38 MB log nothing
 * will ever revisit is removed. This file pins both, for both sweepers.
 */
final class RecentlyWrittenGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $logDir = '';

    /**
     * The one "now" that ages each file and that each sweeper judges it against.
     *
     * Reading the clock twice lets a second pass between the two, and a file written exactly
     * at the cutoff then reads as a second past it.
     */
    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $this->root = $this->createTemporaryDirectory('recentlywritten') . '/recentlywritten';
        $this->logDir = $this->root . '/logs';
        mkdir($this->root . '/runtime/sessions', 0777, true);
        mkdir($this->logDir, 0777, true);

        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    // Retired logs

    /**
 * The retired-log age gate, one second either side of it. Exactly at the cutoff the
 * file is still "recently written". The window is inclusive, because the cost of
 * being one second early is deleting a log a process is mid-way through writing.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function retiredLogAges(): iterable
    {
        $window = SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS;

        yield 'a second inside the window' => [$window - 1, true];
        yield 'exactly at the window' => [$window, true];
        yield 'a second outside the window' => [$window + 1, false];
        yield 'long outside the window' => [$window * 30, false];
    }

    #[DataProvider('retiredLogAges')]
    public function testARetiredLogIsRemovedOnlyOnceItIsOlderThanTheWindow(int $ageSeconds, bool $kept): void
    {
        $log = $this->writeAged($this->logDir . '/scheduler.log', $ageSeconds);

        $result = $this->remover()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame($kept ? 0 : 1, $result->getValue());
        $kept ? self::assertFileExists($log) : self::assertFileDoesNotExist($log);
    }

    /**
 * The directory gate reads the NEWEST mtime under the tree, not the directory's own
 * or the first file's. A directory whose stdout redirect was appended to a minute
 * ago is live however old the rest of its contents are.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function retiredDirectoryAges(): iterable
    {
        $window = SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS;

        yield 'the newest file is inside the window' => [$window - 1, true];
        yield 'the newest file is exactly at the window' => [$window, true];
        yield 'the newest file is outside the window' => [$window + 1, false];
    }

    #[DataProvider('retiredDirectoryAges')]
    public function testARetiredRuntimeDirectoryIsRemovedByItsNewestFile(int $newestAgeSeconds, bool $kept): void
    {
        $old = SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS * 30;
        $directory = $this->root . '/runtime/scheduler';
        mkdir($directory, 0777, true);
        // An old file beside a newer one: the newer one is what decides. The directory's
        // own mtime is aged LAST, because writing into it refreshes it.
        $this->writeAged($directory . '/old.log', $old);
        $this->writeAged($directory . '/recent.log', $newestAgeSeconds);
        touch($directory, $this->now - $old);

        $result = $this->remover()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame($kept ? 0 : 1, $result->getValue());
        $kept ? self::assertDirectoryExists($directory) : self::assertDirectoryDoesNotExist($directory);
    }

    /**
 * Both retired directories and both retired logs, counted together. The count is
 * what the task reports having done, and a loop that stopped after the first.
 * Or a counter that never advanced. Would report a clean-up that only half ran.
 */
    public function testEveryRetiredArtifactIsRemovedAndCountedOnce(): void
    {
        $old = SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS * 30;
        foreach (['scheduler', 'watcher'] as $name) {
            mkdir($this->root . '/runtime/' . $name, 0777, true);
            $this->writeAged($this->root . '/runtime/' . $name . '/out.log', $old);
            touch($this->root . '/runtime/' . $name, $this->now - $old);
        }
        $schedulerLog = $this->writeAged($this->logDir . '/scheduler.log', $old);
        $watcherLog = $this->writeAged($this->logDir . '/library-watcher.log', $old);

        $result = $this->remover()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(4, $result->getValue());
        self::assertSame('Removed 4 retired artifact(s).', $result->getMessage());
        self::assertDirectoryDoesNotExist($this->root . '/runtime/scheduler');
        self::assertDirectoryDoesNotExist($this->root . '/runtime/watcher');
        self::assertFileDoesNotExist($schedulerLog);
        self::assertFileDoesNotExist($watcherLog);
    }

    /**
 * An unconfigured log directory is not the current working directory. Without the
 * emptiness guard the sweeper would resolve `scheduler.log` relative to wherever the
 * worker happens to be running.
 */
    public function testAnUnconfiguredLogDirectoryIsNotSweptRelativeToTheWorkingDirectory(): void
    {
        $decoy = $this->writeAged($this->logDir . '/scheduler.log', SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS * 30);

        $result = $this->remover(logDir: '')->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertFileExists($decoy);
    }

    /** A configured log directory keeps working with a trailing separator on it. */
    public function testATrailingSeparatorOnTheLogDirectoryIsTolerated(): void
    {
        $log = $this->writeAged($this->logDir . '/scheduler.log', SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS * 30);

        $result = $this->remover(logDir: $this->logDir . '/')->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($log);
    }

    // Session files

    /**
 * The session TTL, one second either side. Exactly at the TTL the session is still
 * active: an active session's file is rewritten on every request that touches
 * `$_SESSION`, so the only thing on the wrong side of an off-by-one here is a user
 * being signed out mid-use.
 *
 * @return iterable<string, array{int, bool}>
 */
    public static function sessionAges(): iterable
    {
        $ttl = SettingsRegistry::SESSION_FILE_TTL_SECONDS;

        yield 'a second inside the TTL' => [$ttl - 1, true];
        yield 'exactly at the TTL' => [$ttl, true];
        yield 'a second outside the TTL' => [$ttl + 1, false];
        yield 'long outside the TTL' => [$ttl * 4, false];
    }

    #[DataProvider('sessionAges')]
    public function testASessionFileIsExpiredOnlyOnceItIsOlderThanTheTtl(int $ageSeconds, bool $kept): void
    {
        $session = $this->writeSession('sess_' . str_repeat('a', 32), $ageSeconds);

        $result = $this->sessionSweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame($kept ? 0 : 1, $result->getValue());
        self::assertSame(
            $kept
                ? 'Deleted 0 expired session file(s); 1 still active.'
                : 'Deleted 1 expired session file(s); 0 still active.',
            $result->getMessage(),
        );
        $kept ? self::assertFileExists($session) : self::assertFileDoesNotExist($session);
    }

    /**
 * The two counters are separate tallies of unlike things, and the report names both.
 * A sweep that expired three of five sessions must say so. "deleted 3" alone
 * cannot be told from "there were only three".
 */
    public function testTheReportCountsExpiredAndActiveSessionsSeparately(): void
    {
        $ttl = SettingsRegistry::SESSION_FILE_TTL_SECONDS;
        foreach (['a', 'b', 'c'] as $name) {
            $this->writeSession('sess_' . str_repeat($name, 32), $ttl + 60);
        }
        foreach (['d', 'e'] as $name) {
            $this->writeSession('sess_' . str_repeat($name, 32), 60);
        }

        $result = $this->sessionSweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(3, $result->getValue());
        self::assertSame('Deleted 3 expired session file(s); 2 still active.', $result->getMessage());
    }

    /**
 * A directory entry named `sess_*` is not a session file. `is_file()` is what keeps
 * the sweeper from trying to unlink one, and the entry counts as neither expired nor
 * active.
 */
    public function testADirectoryNamedLikeASessionIsIgnoredEntirely(): void
    {
        mkdir($this->root . '/runtime/sessions/sess_' . str_repeat('f', 32), 0777, true);

        $result = $this->sessionSweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame('Deleted 0 expired session file(s); 0 still active.', $result->getMessage());
    }

    /** No session directory at all is its own answer, not an empty sweep. */
    public function testAMissingSessionDirectoryReportsItself(): void
    {
        rmdir($this->root . '/runtime/sessions');

        $result = $this->sessionSweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertSame('No session directory to sweep.', $result->getMessage());
    }

    // Fixtures

    private function remover(?string $logDir = null): RetiredArtifactRemover
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn($logDir ?? $this->logDir);
        $logger = self::createStub(LoggerInterface::class);

        return new RetiredArtifactRemover($config, new DirectoryTools($logger), $logger, fn(): int => $this->now);
    }

    private function sessionSweeper(): SessionFileSweeper
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(SettingsRegistry::defaultInt(...));
        $logger = self::createStub(LoggerInterface::class);

        return new SessionFileSweeper($logger, $config, new ResultHandler($logger), new \App\Connections\Registry\SignIn\HeldSignIns(new \App\Connections\Registry\SignIn\ConnectionSignInRegistry([]), new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]), new ResultHandler($logger), $logger), fn(): int => $this->now);
    }

    /** A session that holds no sign-in, which the TTL alone decides. */
    private function writeSession(string $name, int $ageSeconds): string
    {
        $path = $this->root . '/runtime/sessions/' . $name;
        file_put_contents($path, '_csrf_token|s:64:"' . str_repeat('c', 64) . '";');
        touch($path, $this->now - $ageSeconds);

        return $path;
    }

    private function writeAged(string $path, int $ageSeconds): string
    {
        file_put_contents($path, 'x');
        touch($path, $this->now - $ageSeconds);

        return $path;
    }
}
