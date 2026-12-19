<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Scripts\ScriptTaskChangeNotifier;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskProbe;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskProbeRun;
use App\Tasks\Scripts\ScriptTaskState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\DeniesReads;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The probe run over a real folder and database, with a probe that answers without a child: every
 * move out of On fails the script's queued jobs, a file that returns takes back its state, and a
 * run that meets the lock held leaves a request the holder answers before it lets go.
 */
final class ScriptTaskProbeRunTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use DeniesReads;
    use UsesScriptTaskDatabase;

    private const string FILE = 'FindSampleFiles.php';
    private const string REFUSAL = 'Find Sample Files is a script task that is switched off. Switch it on in ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . '.';

    private string $folder;
    private string $runtimeDir;
    /** @var list<string> Each file the probe was asked about, in order. */
    private array $probed = [];
    /** @var (\Closure(string): ?string)|null What the probe answers as the file's error, null to accept it. */
    private ?\Closure $refuse = null;
    /** @var list<string> The files the probe cannot check. */
    private array $unchecked = [];
    /** @var (\Closure(): void)|null Runs inside the first probe, while the run holds the lock. */
    private ?\Closure $duringFirstProbe = null;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
        $this->folder = $this->createTemporaryDirectory('script-probe-run');
        $this->runtimeDir = $this->createTemporaryDirectory('script-probe-runtime');
        $this->write('one');
    }

    protected function tearDown(): void
    {
        $this->liftReadDenials();
        $this->closeScriptTaskDatabase();
    }

    /**
     * A file the app cannot read is recorded as Failed with the read failure and the next step,
     * is not checked again while it stays unreadable, and is checked once it can be read.
     */
    public function testAFileTheAppCannotReadIsFailedWithWhy(): void
    {
        $this->denyRead($this->folder . '/' . self::FILE);
        $run = $this->probeRun(probe: new ScriptTaskProbe(self::createStub(CommandRunner::class), $this->scriptLogger, new SystemMonotonicClock()));

        self::assertSame(1, $run->run()->getValue());

        $row = $this->scripts->find(self::FILE)->getValue();
        self::assertNotNull($row);
        self::assertSame(ScriptTaskState::Failed, $row->state);
        self::assertNull($row->probeSha256);
        self::assertStringStartsWith('Could not read ' . self::FILE, (string) $row->probeError);
        self::assertStringEndsWith(ScriptTaskProbe::UNREADABLE, (string) $row->probeError);
        self::assertSame(0, $run->run()->getValue(), 'An unreadable file already answered is not checked again.');

        $this->liftReadDenials();
        $this->refuse = null;

        self::assertSame(1, $this->probeRun()->run()->getValue());
        self::assertSame(ScriptTaskState::New, $this->state());
    }

    /** An On file the app may no longer read becomes Failed with why, so its queued jobs fail. */
    public function testAnOnFileTheAppCanNoLongerReadIsFailedWithWhy(): void
    {
        $this->switchedOnRun();
        $this->denyRead($this->folder . '/' . self::FILE);
        $run = $this->probeRun(['5d117bce' => [7]], new ScriptTaskProbe(self::createStub(CommandRunner::class), $this->scriptLogger, new SystemMonotonicClock()));

        self::assertSame(1, $run->run()->getValue());

        self::assertSame(ScriptTaskState::Failed, $this->state());
        self::assertStringEndsWith(ScriptTaskProbe::UNREADABLE, (string) $this->scripts->find(self::FILE)->getValue()?->probeError);
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** An On file edited on disk becomes Changed through the switch, so its queued jobs fail. */
    public function testAnEditFailsTheQueuedJobs(): void
    {
        $run = $this->switchedOnRun(['5d117bce' => [7]]);
        $this->write('two');

        self::assertSame(1, $run->run()->getValue());

        self::assertSame(ScriptTaskState::Changed, $this->state());
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** An On file that left the folder becomes Missing through the switch, so its queued jobs fail. */
    public function testARemovalFailsTheQueuedJobs(): void
    {
        $run = $this->switchedOnRun(['5d117bce' => [7]]);
        unlink($this->folder . '/' . self::FILE);

        self::assertTrue($run->run()->isSuccess());

        self::assertSame(ScriptTaskState::Missing, $this->state());
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** An unchanged On file that a check now refuses becomes Failed through the switch, so its queued jobs fail. */
    public function testAFailedCheckFailsTheQueuedJobs(): void
    {
        $run = $this->switchedOnRun(['5d117bce' => [7]]);
        $this->refuse = static fn(): string => 'Refused.';

        self::assertSame(1, $run->run(again: true)->getValue());

        self::assertSame(ScriptTaskState::Failed, $this->state());
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /**
     * A file the probe could not check keeps On and its queued jobs, the other files are still
     * checked, and the run says why it failed. The next run asks about the file again.
     */
    public function testAFileThatCouldNotBeCheckedKeepsItsStateAndTheOthersAreChecked(): void
    {
        $run = $this->switchedOnRun(['5d117bce' => [7]]);
        file_put_contents($this->folder . '/Another.php', 'another');
        $this->refuse = static fn(string $name): ?string => $name === 'Another.php' ? 'Refused.' : null;
        $this->unchecked = [self::FILE];

        $result = $run->run(again: true);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not check ' . self::FILE . ': the app did not start.', $result->getMessage());
        self::assertSame(ScriptTaskState::On, $this->state());
        self::assertSame([], $this->failedScriptJobs);
        self::assertSame(ScriptTaskState::Failed, $this->scripts->find('Another.php')->getValue()?->state);
        self::assertFalse(ScriptTaskProbeRun::isRunning($this->runtimeDir));

        $this->unchecked = [];
        self::assertSame(2, $run->run(again: true)->getValue());
        self::assertSame(ScriptTaskState::On, $this->state());
    }

    /** A new file that could not be checked has no row, so the next plain run checks it. */
    public function testANewFileThatCouldNotBeCheckedIsCheckedByTheNextRun(): void
    {
        $this->unchecked = [self::FILE];
        $run = $this->probeRun();

        $result = $run->run();
        self::assertTrue($result->isFailure());
        self::assertSame([], $this->scripts->all()->getValue());

        $this->unchecked = [];
        self::assertSame(1, $run->run()->getValue());
        self::assertSame(ScriptTaskState::New, $this->state());
    }

    /** A file that returns with the fingerprint it had takes back On without a check. */
    public function testAFileThatReturnsUnchangedStaysOn(): void
    {
        $run = $this->switchedOnRun();
        unlink($this->folder . '/' . self::FILE);
        self::assertTrue($run->run()->isSuccess());
        self::assertSame(ScriptTaskState::Missing, $this->state());
        $this->probed = [];

        $this->write('one');
        self::assertSame(0, $run->run()->getValue());

        self::assertSame(ScriptTaskState::On, $this->state());
        self::assertSame([], $this->probed);
    }

    /** A file that returns with another fingerprint is checked from On, so it becomes Changed. */
    public function testAFileThatReturnsChangedBecomesChanged(): void
    {
        $run = $this->switchedOnRun();
        unlink($this->folder . '/' . self::FILE);
        self::assertTrue($run->run()->isSuccess());

        $this->write('two');
        self::assertSame(1, $run->run()->getValue());

        self::assertSame(ScriptTaskState::Changed, $this->state());
    }

    /**
     * A run that meets the lock held leaves its request and exits, and the run holding the lock
     * checks again before it lets go, so a file edited during the first check is answered.
     */
    public function testARequestThatMeetsTheLockIsAnsweredByTheHolder(): void
    {
        $run = $this->probeRun();
        $this->duringFirstProbe = function () use ($run): void {
            $this->write('two');
            $met = $run->run();
            self::assertTrue($met->isNoOp());
            self::assertSame('Another check of the script tasks is running, and it checks again before it ends.', $met->getMessage());
        };

        self::assertSame(2, $run->run()->getValue());

        self::assertSame([self::FILE, self::FILE], $this->probed);
        self::assertSame(hash_file('sha256', $this->folder . '/' . self::FILE), $this->scripts->find(self::FILE)->getValue()?->probeSha256);
        self::assertSame(0, (int) @filesize($this->runtimeDir . '/' . ScriptTaskProbeRun::REQUEST_FILE));
        self::assertFalse(ScriptTaskProbeRun::isRunning($this->runtimeDir));
    }

    /** A request to check every file asks the holder to check even an answered one again. */
    public function testARequestToCheckEveryFileReachesTheHolder(): void
    {
        $run = $this->probeRun();
        self::assertSame(1, $run->run()->getValue());
        $this->probed = [];
        $this->duringFirstProbe = static function () use ($run): void {
            self::assertTrue($run->run(again: true)->isNoOp());
        };
        $this->write('two');

        self::assertSame(2, $run->run()->getValue());

        self::assertSame([self::FILE, self::FILE], $this->probed);
    }

    public function testIsRunningReadsTheLock(): void
    {
        self::assertFalse(ScriptTaskProbeRun::isRunning($this->runtimeDir));
        $lock = fopen($this->runtimeDir . '/' . ScriptTaskProbeRun::LOCK_FILE, 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        self::assertTrue(ScriptTaskProbeRun::isRunning($this->runtimeDir));

        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /**
     * A run whose file was checked and switched on, with $queued under each task key.
     *
     * @param array<string, list<int>> $queued
     */
    private function switchedOnRun(array $queued = []): ScriptTaskProbeRun
    {
        $run = $this->probeRun($queued);
        self::assertSame(1, $run->run()->getValue());
        $this->switchOnScript(self::FILE);

        return $run;
    }

    /**
     * @param array<string, list<int>> $queued
     * @param ScriptTaskProbe|null $probe Null for a probe that answers without a child.
     */
    private function probeRun(array $queued = [], ?ScriptTaskProbe $probe = null): ScriptTaskProbeRun
    {
        $probe ??= $this->answeringProbe();
        $catalogTable = self::createStub(TaskCatalogTable::class);
        $catalogTable->method('sync')->willReturn(Result::success());

        return new ScriptTaskProbeRun(
            new HandFilledFolder($this->folder),
            $this->runtimeDir,
            $probe,
            $this->scripts,
            $this->scriptSwitch($queued),
            $this->scriptLogger,
            $catalogTable,
            new ResultHandler($this->scriptLogger),
            self::createStub(ScriptTaskChangeNotifier::class),
            $this->scriptMasterSwitch(),
        );
    }

    /** Off, a run reads nothing: no file is probed, no row appears and no lock is taken. */
    public function testOffChecksNothing(): void
    {
        file_put_contents($this->folder . '/FindSampleFiles.php', 'one');
        $this->scriptTasksOn = false;

        $result = $this->probeRun()->run(true);

        self::assertFalse($result->isSuccess());
        self::assertFalse($result->isFailure());
        self::assertSame([], $this->probed);
        self::assertSame([], $this->scripts->all()->getValue());
        self::assertFileDoesNotExist($this->runtimeDir . '/' . ScriptTaskProbeRun::LOCK_FILE);
    }

    /** A probe that records each file it is asked about and answers from {@see $refuse}. */
    private function answeringProbe(): ScriptTaskProbe
    {
        $probe = self::createStub(ScriptTaskProbe::class);
        $probe->method('probe')->willReturnCallback(function (HandFilledFolder $folder, string $fileName): Result {
            $this->probed[] = $fileName;
            if (in_array($fileName, $this->unchecked, true)) {
                return Result::commandFailure('Could not check ' . $fileName . ': the app did not start.');
            }
            $sha256 = $folder->fingerprint($fileName)->getValue();
            $during = $this->duringFirstProbe;
            $this->duringFirstProbe = null;
            if ($during !== null) {
                $during();
            }
            $error = $this->refuse === null ? null : ($this->refuse)($fileName);
            if ($error !== null) {
                return Result::successWithObject(ScriptTaskProbeAnswer::refused($fileName, $sha256, $error));
            }
            $task = new Task(key: '5d117bce', label: 'Find Sample Files', writesFiles: false, category: 'find', mutatesFiles: false);

            return Result::successWithObject(new ScriptTaskProbeAnswer($fileName, $sha256, new ScriptTaskDeclaration('Tabularr\\ScriptTasks\\FindSampleFiles', $task), null));
        });

        return $probe;
    }

    private function write(string $contents): void
    {
        file_put_contents($this->folder . '/' . self::FILE, $contents);
    }

    private function state(): ?ScriptTaskState
    {
        return $this->scripts->find(self::FILE)->getValue()?->state;
    }
}
