<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskChangeNotifier;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskState;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/**
 * A script that stops being On fails its queued jobs with the launch refusal, because no worker
 * would claim them, whichever write stopped it: the switch, an edit, a failed check, a file that
 * left the folder or a built-in task that took its name.
 */
final class ScriptTaskSwitchTest extends TestCase
{
    use UsesScriptTaskDatabase;

    private const string REFUSAL = 'Find Sample Files is a script task that is switched off. Switch it on in ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . '.';

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    public function testSwitchingOffFailsTheScriptsQueuedJobs(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [41, 42], '02abd637' => [43]]);
        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        self::assertTrue($switch->switchOff('FindSampleFiles.php')->isSuccess());

        self::assertSame([[41, 'failed', self::REFUSAL], [42, 'failed', self::REFUSAL]], $this->failedScriptJobs);
        self::assertSame(ScriptTaskState::Off, $this->scripts->find('FindSampleFiles.php')->getValue()?->state);
    }

    /** The watch duty and the loader switch a changed file off through here, so its queue fails the same way. */
    public function testAChangedFileFailsTheScriptsQueuedJobs(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [7]]);
        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        self::assertTrue($switch->markChanged('FindSampleFiles.php')->isSuccess());

        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** A check that finds an On file edited moves it to Changed through here, so its queue fails. */
    public function testACheckThatFindsTheFileEditedFailsTheQueuedJobs(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [7]]);
        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        $recorded = $switch->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'bb', 'Line 3 holds an eval.'));

        self::assertSame(ScriptTaskState::Changed, $recorded->getValue()->after);
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** A check of an unchanged On file that now refuses it moves it to Failed through here. */
    public function testACheckThatFailsTheFileFailsTheQueuedJobs(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [7]]);
        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        $recorded = $switch->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'aa', 'Refused.'));

        self::assertSame(ScriptTaskState::Failed, $recorded->getValue()->after);
        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** An On file that left the folder becomes Missing through here, so its queue fails. */
    public function testAFileThatLeftTheFolderFailsTheQueuedJobs(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [7]]);
        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        self::assertSame(1, $switch->markMissing([])->getValue());

        self::assertSame([[7, 'failed', self::REFUSAL]], $this->failedScriptJobs);
    }

    /** A check that leaves a script On, or a file that was not On, fails nothing. */
    public function testACheckThatLeavesTheScriptAsItWasFailsNothing(): void
    {
        $switch = $this->scriptSwitch(['5d117bce' => [7]]);
        self::assertTrue($switch->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'bb', 'Refused.'))->isSuccess());
        self::assertSame(1, $switch->markMissing([])->getValue());

        self::assertSame([], $this->failedScriptJobs);
    }

    /**
     * An On script whose name a built-in task took fails with that clash, Status hears of it
     * through the Failed state, and its launch is refused with the clash.
     */
    public function testAScriptABuiltInTaskNameKeepsOutFailsWithTheClash(): void
    {
        $this->recordScript('HighBitrate.php', 'c0ffee01', 'Find Tracks Longer Than Video');
        $switch = $this->scriptSwitch(['c0ffee01' => [9]]);
        self::assertTrue($switch->switchOn('HighBitrate.php', 'aa')->isSuccess());
        $clash = 'Find Tracks Longer Than Video does not run, because the built-in task Find Tracks Longer Than Video already has its name.';

        self::assertSame(1, $switch->failClashes()->getValue());

        $row = $this->scripts->find('HighBitrate.php')->getValue();
        self::assertSame(ScriptTaskState::Failed, $row?->state);
        self::assertSame($clash, $row->probeError);
        self::assertSame([[9, 'failed', $clash]], $this->failedScriptJobs);
        self::assertSame($clash, (new TaskRegistry($this->scriptCatalog()))->scriptLaunchRefusal('c0ffee01'));
        self::assertSame(0, $switch->failClashes()->getValue());
    }

    /** A key a built-in task holds launches that task, so its queued jobs are left to run it. */
    public function testAScriptABuiltInTaskKeyKeepsOutLeavesTheQueue(): void
    {
        $key = TaskKeys::of(FindTracksLongerThanVideo::class);
        $this->recordScript('Taken.php', $key, 'Find Taken Things');
        $switch = $this->scriptSwitch([$key => [9]]);
        self::assertTrue($switch->switchOn('Taken.php', 'aa')->isSuccess());

        self::assertSame(1, $switch->failClashes()->getValue());

        self::assertSame('Find Taken Things does not run, because the built-in task Find Tracks Longer Than Video already has its key.', $this->scripts->find('Taken.php')->getValue()?->probeError);
        self::assertSame([], $this->failedScriptJobs);
    }

    public function testASwitchThatMovesNothingFailsNothing(): void
    {
        $switched = $this->scriptSwitch(['5d117bce' => [7]])->switchOff('FindSampleFiles.php');

        self::assertTrue($switched->isNoOp());
        self::assertSame([], $this->failedScriptJobs);
    }

    /** The open page hears of every switch that moved a row, and of no switch that did not. */
    public function testEveryMoveTellsTheOpenPage(): void
    {
        $notifier = $this->createMock(ScriptTaskChangeNotifier::class);
        $notifier->expects(self::exactly(3))->method('changed');
        $switch = $this->scriptSwitch(notifier: $notifier);

        self::assertTrue($switch->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        self::assertTrue($switch->switchOn('Unknown.php', 'aa')->isNoOp());
        self::assertTrue($switch->markChanged('FindSampleFiles.php')->isSuccess());
        self::assertTrue($switch->remove('FindSampleFiles.php')->isNoOp());
        self::assertTrue($this->scripts->markMissing([])->isSuccess());
        self::assertTrue($switch->remove('FindSampleFiles.php')->isSuccess());
    }
}
