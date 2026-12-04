<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Config\SettingsRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskSwitch;
use App\Tasks\Scripts\ScriptTaskWatchDuty;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\DeniesReads;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The runner's watch over the tasks folder: a file with no answer for its fingerprint starts
 * the check, a changed On file is switched off at once, and an unchanged folder costs a stat.
 */
final class ScriptTaskWatchDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use DeniesReads;
    use UsesScriptTaskDatabase;

    private string $directory;
    private SettableMonotonicClock $clock;
    private int $starts = 0;
    private int $clashSweeps = 0;
    private int $queuedFails = 0;
    /** @var list<string> */
    private array $changed = [];

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
        $this->directory = $this->createTemporaryDirectory('script-watch');
        $this->clock = new SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        $this->liftReadDenials();
        $this->closeScriptTaskDatabase();
    }

    /** A file the app cannot read starts the check, which records why, rather than being skipped. */
    public function testAFileTheAppCannotReadStartsTheCheck(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->denyRead($this->directory . '/FindSampleFiles.php');

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(1, $this->starts);
    }

    public function testAFileAnsweredAsUnreadableStartsNothing(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->denyRead($this->directory . '/FindSampleFiles.php');
        $this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', null, 'Could not read FindSampleFiles.php.'))->getValue();

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(0, $this->starts);
    }

    /**
     * An On file the app may no longer read starts the check and is not called changed, and so
     * does one it may read again. Neither move touches the file's size or modified time.
     */
    public function testAFileWhoseReadIsDeniedAndGivenBackIsCheckedEachTime(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        foreach (['R', 'RD'] as $windowsRights) {
            $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
            $this->switchOnScript('FindSampleFiles.php');
            $this->starts = 0;
            $cache = $this->workerCache();
            $duty = $this->duty($cache);
            self::assertFalse($duty->tick()->isFailure());
            self::assertSame(0, $this->starts);

            $this->denyRead($this->directory . '/FindSampleFiles.php', $windowsRights);
            $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
            self::assertFalse($duty->tick()->isFailure());
            self::assertSame(1, $this->starts, 'Denied ' . $windowsRights . '.');

            $this->liftReadDenials();
            $this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', null, 'Could not read FindSampleFiles.php.'))->getValue();
            $cache->beginRequest();
            $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
            self::assertFalse($duty->tick()->isFailure());
            self::assertSame(2, $this->starts, 'Given back after ' . $windowsRights . '.');
        }

        self::assertSame([], $this->changed);
    }

    public function testTheFirstPassChecksAFileWithNoAnswer(): void
    {
        $this->write('FindSampleFiles.php', 'one');

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(1, $this->starts);
    }

    public function testAnAnsweredUnchangedFolderStartsNothing(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        $duty = $this->duty();

        self::assertFalse($duty->tick()->isFailure());
        $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
        self::assertFalse($duty->tick()->isFailure());

        self::assertSame(0, $this->starts);
        self::assertSame([], $this->changed);
    }

    public function testAnOnFileThatChangesIsSwitchedOffAndChecked(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        $this->switchOnScript('FindSampleFiles.php');
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());

        $this->write('FindSampleFiles.php', 'two, which is longer');
        $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
        self::assertFalse($duty->tick()->isFailure());

        self::assertSame(['FindSampleFiles.php'], $this->changed);
        self::assertSame(1, $this->starts);
    }

    public function testAFileThatLeavesTheFolderIsChecked(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());

        unlink($this->directory . '/FindSampleFiles.php');
        $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
        self::assertFalse($duty->tick()->isFailure());

        self::assertSame(1, $this->starts);
    }

    /** A file that returns to the folder is checked, so its row leaves Missing. */
    public function testAFileThatReturnsIsChecked(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        self::assertTrue($this->scripts->markMissing([])->isSuccess());

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(1, $this->starts);
    }

    /** Every pass looks for a script a built-in task's key or name keeps out, which an upgrade can bring. */
    public function testEveryPassFailsTheScriptsABuiltInTaskTakes(): void
    {
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS);
        self::assertFalse($duty->tick()->isFailure());

        self::assertSame(2, $this->clashSweeps);
    }

    public function testAPassWaitsForItsInterval(): void
    {
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        $this->write('FindSampleFiles.php', 'one');

        $this->clock->advance(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS - 1);

        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(1, $duty->secondsUntilNextTick());
        self::assertSame(0, $this->starts);
    }

    public function testOnlyAPhpFileIsWatched(): void
    {
        $this->write('notes.txt', 'one');

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(0, $this->starts);
    }

    private function duty(?VersionedCache $cache = null): ScriptTaskWatchDuty
    {
        $launcher = self::createStub(ScriptTaskProbeLauncher::class);
        $launcher->method('start')->willReturnCallback(function (): Result {
            $this->starts++;
            return Result::success();
        });
        $switch = self::createStub(ScriptTaskSwitch::class);
        $switch->method('markChanged')->willReturnCallback(function (string $fileName): Result {
            $this->changed[] = $fileName;
            return Result::success();
        });
        $switch->method('failEveryQueuedJob')->willReturnCallback(function (): void {
            $this->queuedFails++;
        });
        $switch->method('failClashes')->willReturnCallback(function (): Result {
            $this->clashSweeps++;
            return Result::successWithInt(0);
        });

        return new ScriptTaskWatchDuty(
            new HandFilledFolder($this->directory),
            $this->scriptCatalog($cache),
            $switch,
            $launcher,
            $this->clock,
            new ResultHandler($this->scriptLogger),
            $this->scriptMasterSwitch(),
        );
    }

    /** Off, a pass reads no file and fails the queued runs. A missing folder would not be noticed. */
    public function testOffReadsNoFileAndFailsTheQueuedRuns(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->scriptTasksOn = false;

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(0, $this->starts);
        self::assertSame(0, $this->clashSweeps);
        self::assertSame(1, $this->queuedFails);
    }

    /** A file that changed while off is caught by the first pass after it comes back on. */
    public function testTheFirstPassAfterOnHashesEveryFile(): void
    {
        $this->write('FindSampleFiles.php', 'one');
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', $this->sha('FindSampleFiles.php'));
        self::assertTrue($this->scripts->switchOn('FindSampleFiles.php', $this->sha('FindSampleFiles.php'))->isSuccess());
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());
        $this->scriptTasksOn = false;
        $this->clock->advance(61);
        self::assertTrue($duty->tick()->isSuccess());
        $this->write('FindSampleFiles.php', 'two');
        $this->scriptTasksOn = true;
        $this->clock->advance(61);
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame(['FindSampleFiles.php'], $this->changed);
    }

    private function write(string $fileName, string $contents): void
    {
        file_put_contents($this->directory . '/' . $fileName, $contents);
    }

    private function sha(string $fileName): string
    {
        return (string) hash_file('sha256', $this->directory . '/' . $fileName);
    }
}
