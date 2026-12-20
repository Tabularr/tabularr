<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskLoader;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskState;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The loader requires a script only when its row is On and the file matches the approved
 * fingerprint. Each test writes a class of its own name, because a class required once stays
 * declared for the rest of the process.
 */
final class ScriptTaskLoaderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use UsesScriptTaskDatabase;

    private const string FIXTURE = __DIR__ . '/../../../Fixtures/script-tasks/GoodTask.php';

    private string $directory;
    private string $className;
    private string $fileName;
    /** @var list<string> */
    private array $built = [];

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
        $this->directory = $this->createTemporaryDirectory('script-loader');
        $short = 'LoaderTask' . bin2hex(random_bytes(6));
        $this->className = 'Tabularr\\ScriptTasks\\' . $short;
        $this->fileName = $short . '.php';
        file_put_contents($this->directory . '/' . $this->fileName, str_replace('class GoodTask ', 'class ' . $short . ' ', (string) file_get_contents(self::FIXTURE)));
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    /** Off, the loader refuses before it reads the row or the file, so the file loads nothing. */
    public function testOffRefusesBeforeItReadsTheFile(): void
    {
        $definition = $this->approve();
        $this->scriptTasksOn = false;
        unlink($this->directory . '/' . $this->fileName);

        $result = $this->loader()->instantiate($definition);

        self::assertTrue($result->isFailure());
        self::assertSame(sprintf(ScriptTaskMasterSwitch::OFF, 'Fixture Task'), $result->getMessage());
        self::assertFalse(class_exists($this->className, false));
        self::assertSame(ScriptTaskState::On, $this->state());
        self::assertSame([], $this->built);
    }

    private function loader(): ScriptTaskLoader
    {
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturnCallback(function (string $class): object {
            $this->built[] = $class;
            return new \stdClass();
        });

        return new ScriptTaskLoader(new HandFilledFolder($this->directory), $this->scripts, $instantiator, new ResultHandler($this->scriptLogger), $this->scriptSwitch(), $this->scriptMasterSwitch());
    }

    /** Records the file as checked, with its current fingerprint, and optionally switches it on. */
    private function approve(bool $switchOn = true): TaskDefinition
    {
        $declaration = new ScriptTaskDeclaration($this->className, new Task(key: '9e0c41aa', label: 'Fixture Task', writesFiles: false, category: 'find', mutatesFiles: false));
        $sha256 = (string) hash_file('sha256', $this->directory . '/' . $this->fileName);
        self::assertTrue($this->scripts->recordProbe(new ScriptTaskProbeAnswer($this->fileName, $sha256, $declaration, null))->isSuccess());
        if ($switchOn) {
            self::assertTrue($this->scripts->switchOn($this->fileName, $sha256)->isSuccess());
        }

        return $declaration->definition($this->fileName);
    }

    private function state(): ?ScriptTaskState
    {
        $row = $this->scripts->find($this->fileName);

        return $row->isSuccess() ? $row->getValue()?->state : null;
    }

    public function testAnOnScriptThatMatchesItsFingerprintLoadsAndBuilds(): void
    {
        $definition = $this->approve();

        $built = $this->loader()->instantiate($definition);

        self::assertTrue($built->isSuccess(), $built->getMessage());
        self::assertTrue(class_exists($this->className, false));
        self::assertSame([$this->className], $this->built);
        self::assertSame(ScriptTaskState::On, $this->state());
    }

    public function testAFileChangedSinceTheSwitchIsSwitchedOffAndNeverLoaded(): void
    {
        $definition = $this->approve();
        file_put_contents($this->directory . '/' . $this->fileName, "\n// edited\n", FILE_APPEND);

        $built = $this->loader()->instantiate($definition);

        self::assertTrue($built->isFailure());
        self::assertSame(ScriptTaskLoader::CHANGED_ON_DISK, $built->getMessage());
        self::assertSame('The script changed on disk, so it was switched off.', ScriptTaskLoader::CHANGED_ON_DISK);
        self::assertFalse(class_exists($this->className, false));
        self::assertSame([], $this->built);
        self::assertSame(ScriptTaskState::Changed, $this->state());
    }

    public function testAScriptThatIsNotOnIsRefusedByName(): void
    {
        $definition = $this->approve(switchOn: false);

        $built = $this->loader()->instantiate($definition);

        self::assertTrue($built->isFailure());
        self::assertSame('Fixture Task is a script task that is switched off. Switch it on in ' . NameMark::of(SettingsPath::ScriptTasks->value) . '.', $built->getMessage());
        self::assertFalse(class_exists($this->className, false));
        self::assertSame(ScriptTaskState::New, $this->state());
    }

    public function testAMissingFileFailsTheRunWithoutLoading(): void
    {
        $definition = $this->approve();
        unlink($this->directory . '/' . $this->fileName);

        $built = $this->loader()->instantiate($definition);

        self::assertTrue($built->isFailure());
        self::assertStringContainsString('No file named ' . $this->fileName, $built->getMessage());
        self::assertSame([], $this->built);
    }

    public function testABuiltInTaskResolvesThroughTheContainerAlone(): void
    {
        $definition = new TaskDefinition(TaskKeys::of(FindTracksLongerThanVideo::class), FindTracksLongerThanVideo::class, 'Find Tracks Longer Than Video', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []);

        $built = $this->loader()->instantiate($definition);

        self::assertTrue($built->isSuccess(), $built->getMessage());
        self::assertSame([FindTracksLongerThanVideo::class], $this->built);
    }
}
