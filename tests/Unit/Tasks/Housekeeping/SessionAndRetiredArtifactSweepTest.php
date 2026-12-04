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
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Two small sweepers that share one fixture: a data root with a runtime and a log
 * directory in it.
 *
 * Both exist because of the same blind spot. A file the app writes into a directory that
 * no existing housekeeping looks at. Sessions land outside the distro's session cleaner
 * because the app points `session.save_path` at its own runtime directory; the retired
 * logs sit in the log directory but carry live `.log` names, which
 * {@see \App\Tasks\Housekeeping\LogFilePruner} deliberately never touches.
 */
final class SessionAndRetiredArtifactSweepTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $logDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('sessionsweep') . '/sessionsweep';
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

    // Sessions

    public function testAnIdleSessionFileIsExpiredAndAnActiveOneIsKept(): void
    {
        $idle = $this->writeSession('sess_' . str_repeat('a', 32), SettingsRegistry::SESSION_FILE_TTL_SECONDS + 3600);
        $active = $this->writeSession('sess_' . str_repeat('b', 32), 60);

        $result = $this->sessionSweeper()->run();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($idle);
        self::assertFileExists($active, 'An active session must survive — its file is touched every request.');
    }

    /**
 * Scoped to PHP's own `sess_` naming. The runtime directory is the app's, but a
 * sweeper that deleted "old files" from it would eventually reach something else.
 */
    public function testAForeignFileInTheSessionDirectoryIsNeverDeleted(): void
    {
        $foreign = $this->root . '/runtime/sessions/notes.txt';
        file_put_contents($foreign, 'x');
        touch($foreign, time() - 400 * 86400);

        self::assertTrue($this->sessionSweeper()->run()->isSuccess());

        self::assertFileExists($foreign);
    }

    // Retired artifacts

    /**
 * `bin/scheduler.php` and `bin/library-watcher.php` were merged into
 * `bin/background-runner.php`. Their output survives every upgrade and nothing else
 * will ever look at it. 38 MB and 6.2 MB on the live server.
 */
    public function testRetiredSchedulerAndWatcherArtifactsAreRemoved(): void
    {
        $schedulerDir = $this->root . '/runtime/scheduler';
        $watcherDir = $this->root . '/runtime/watcher';
        mkdir($schedulerDir, 0777, true);
        mkdir($watcherDir, 0777, true);
        $this->writeAged($schedulerDir . '/scheduler.log', 30 * 86400);
        $this->writeAged($watcherDir . '/watcher.log', 30 * 86400);
        touch($schedulerDir, time() - 30 * 86400);
        touch($watcherDir, time() - 30 * 86400);

        $schedulerLog = $this->writeAged($this->logDir . '/scheduler.log', 30 * 86400);
        $watcherLog = $this->writeAged($this->logDir . '/library-watcher.log', 30 * 86400);

        $result = $this->remover()->run();

        self::assertTrue($result->isSuccess());
        self::assertDirectoryDoesNotExist($schedulerDir);
        self::assertDirectoryDoesNotExist($watcherDir);
        self::assertFileDoesNotExist($schedulerLog);
        self::assertFileDoesNotExist($watcherLog);
    }

    /**
 * The age gate. If an upgrade has not restarted the old process yet, it is still
 * writing. And deleting a log out from under a live writer is how you lose the
 * evidence of whatever it was about to report.
 */
    public function testAnArtifactSomethingIsStillWritingIsLeftAlone(): void
    {
        $log = $this->writeAged($this->logDir . '/scheduler.log', 60);

        self::assertTrue($this->remover()->run()->isSuccess());

        self::assertFileExists($log, 'Recently written means something may still own it.');
    }

    /**
 * Exact names only. A pattern for "logs nothing writes any more" cannot tell a
 * retired component's log from the log of a task that has not run this month.
 */
    public function testAnActiveTasksLogIsNeverMistakenForARetiredOne(): void
    {
        $active = $this->writeAged($this->logDir . '/system-library-scan.log', 400 * 86400);

        self::assertTrue($this->remover()->run()->isSuccess());

        self::assertFileExists($active);
    }

    private function remover(): RetiredArtifactRemover
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn($this->logDir);
        $logger = self::createStub(LoggerInterface::class);

        return new RetiredArtifactRemover($config, new DirectoryTools($logger), $logger);
    }

    private function writeSession(string $name, int $ageSeconds): string
    {
        $path = $this->root . '/runtime/sessions/' . $name;
        file_put_contents($path, '_csrf_token|s:64:"' . str_repeat('c', 64) . '";');
        touch($path, time() - $ageSeconds);

        return $path;
    }

    private function sessionSweeper(): SessionFileSweeper
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(SettingsRegistry::defaultInt(...));
        $logger = self::createStub(LoggerInterface::class);

        return new SessionFileSweeper($logger, $config, new ResultHandler($logger), new \App\Connections\Registry\SignIn\HeldSignIns(new \App\Connections\Registry\SignIn\ConnectionSignInRegistry([]), new \App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry([]), new ResultHandler($logger), $logger));
    }

    private function writeAged(string $path, int $ageSeconds): string
    {
        file_put_contents($path, 'x');
        touch($path, time() - $ageSeconds);

        return $path;
    }
}
