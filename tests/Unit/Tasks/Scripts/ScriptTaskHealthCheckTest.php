<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Scripts\ScriptTaskHealthCheck;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/** One warning names every Changed file, one every Failed file, and each clears with its state. */
final class ScriptTaskHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    use UsesScriptTaskDatabase;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    public function testNoScriptInTroubleRaisesNothing(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->switchOnScript('FindSampleFiles.php');

        self::assertSame([], $this->check()->issues());
    }

    public function testAChangedFileRaisesAWarningThatLinksToThePage(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->switchOnScript('FindSampleFiles.php');
        self::assertTrue($this->scripts->markChanged('FindSampleFiles.php')->isSuccess());

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame(ScriptTaskHealthCheck::KEY_CHANGED, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A script task changed on disk', $issues[0]->title);
        self::assertSame('FindSampleFiles.php changed after it was switched on, so it is switched off. Switch it on again to run the new version.', $issues[0]->message);
        self::assertSame('/settings/script-tasks', $issues[0]->actionUrl);
        self::assertFalse($issues[0]->dismissable);
    }

    public function testFailedFilesAreNamedInOneWarning(): void
    {
        foreach (['Broken.php', 'Fatal.php', 'Slow.php'] as $fileName) {
            self::assertTrue($this->scripts->recordProbe(ScriptTaskProbeAnswer::refused($fileName, 'aa', 'Refused.'))->isSuccess());
        }

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame(ScriptTaskHealthCheck::KEY_FAILED, $issues[0]->key);
        self::assertSame('3 script tasks failed', $issues[0]->title);
        self::assertSame('Broken.php, Fatal.php, and Slow.php cannot run. ' . NameMark::of(SettingsPath::ScriptTasks->value) . ' shows why.', $issues[0]->message);
    }

    public function testAFailedFileThatPassesClearsItsWarning(): void
    {
        self::assertTrue($this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'aa', 'Refused.'))->isSuccess());
        self::assertCount(1, $this->check()->issues());

        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', 'bb');

        self::assertSame([], $this->check()->issues());
    }

    public function testOffRaisesNoWarningAboutAnyScript(): void
    {
        self::assertTrue($this->scripts->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'aa', 'Refused.'))->isSuccess());
        self::assertCount(1, $this->check()->issues());

        $this->scriptTasksOn = false;

        self::assertSame([], $this->check()->issues());
    }

    /** A list of script tasks that did not read keeps Settings, Status from saying that no problem was detected. */
    public function testAListThatDidNotReadIsNotChecked(): void
    {
        self::assertNotFalse($this->scriptMain->getDb()->exec('DROP TABLE script_tasks'));

        self::assertNotChecked($this->check()->issues(), ScriptTaskHealthCheck::KEY_FAILED);
    }

    private function check(): ScriptTaskHealthCheck
    {
        return new ScriptTaskHealthCheck($this->scriptCatalog(), $this->scriptMasterSwitch());
    }
}
