<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskState;
use App\Web\Config\SettingsPage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedDirectoriesConfig;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/**
 * The master switch: off by default, read from config.json alone, out of every route a web login
 * has, and over the per-file switch, which keeps its state underneath.
 */
final class ScriptTaskMasterSwitchTest extends TestCase
{
    use UsesScriptTaskDatabase;

    private const string REPOSITORY = __DIR__ . '/../../../..';
    private const string KEY = '5d117bce';
    private const string FILE = 'FindSampleFiles.php';
    private const string LABEL = 'Find Sample Files';

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    public function testItAnswersWhatConfigJsonSays(): void
    {
        self::assertTrue((new ScriptTaskMasterSwitch(new FixedDirectoriesConfig('/data', fileBooleans: ['script_tasks_enabled' => true])))->isOn());
        self::assertFalse((new ScriptTaskMasterSwitch(new FixedDirectoriesConfig('/data', fileBooleans: ['script_tasks_enabled' => false])))->isOn());
    }

    public function testANewInstallStartsWithItOff(): void
    {
        self::assertFalse(SettingsRegistry::defaultBool('script_tasks_enabled'));

        $template = json_decode((string) file_get_contents(self::REPOSITORY . '/src/Config/.config.json.template'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        self::assertIsArray($template['global_config']);
        self::assertFalse($template['global_config']['script_tasks_enabled']);
    }

    /** A settings page, a bundle, a restore and the single-key route each stay away from a hand-edited key. */
    public function testEveryHandEditedKeyStaysOutOfEveryWebWriter(): void
    {
        self::assertContains('script_tasks_enabled', SettingsRegistry::HAND_EDITED_KEYS);
        foreach (SettingsRegistry::HAND_EDITED_KEYS as $key) {
            self::assertSame(SettingsRegistry::STORE_FILE, SettingsRegistry::storeFor($key), $key);
            self::assertNotContains($key, ConfigBundleSection::PORTABLE_GLOBAL_KEYS, $key);
            foreach (SettingsPage::cases() as $page) {
                self::assertNotContains($key, $page->keys(), $key . ' on ' . $page->value);
            }
        }
    }

    public function testOffTakesAnOnScriptOutOfTheRegistryAndOnBringsItBack(): void
    {
        $this->recordScript(self::FILE, self::KEY, self::LABEL);
        $this->switchOnScript(self::FILE);
        $registry = new TaskRegistry($this->scriptCatalog());
        self::assertTrue($registry->get(self::KEY)?->isScript());

        $this->scriptTasksOn = false;

        self::assertNull($registry->get(self::KEY));
        self::assertArrayNotHasKey(self::KEY, $registry->all());
        self::assertSame(sprintf(ScriptTaskMasterSwitch::OFF, self::LABEL), $registry->scriptLaunchRefusal(self::KEY));
        self::assertSame(ScriptTaskState::On, $this->scripts->find(self::FILE)->getValue()?->state);

        $this->scriptTasksOn = true;

        self::assertTrue($registry->get(self::KEY)?->isScript());
        self::assertNull($registry->scriptLaunchRefusal(self::KEY));
    }

    /** A label stays readable while off, because the task history names a script by it. */
    public function testOffKeepsTheLabelThatNamesAScriptInTheHistory(): void
    {
        $this->recordScript(self::FILE, self::KEY, self::LABEL);
        $this->switchOnScript(self::FILE);
        $this->scriptTasksOn = false;

        self::assertSame(self::LABEL, $this->scriptCatalog()->labelOf(self::KEY));
        self::assertTrue((new TaskRegistry($this->scriptCatalog()))->isScript(self::KEY));
    }

    public function testOffFailsEveryQueuedRunWithTheSentenceThatSaysWhy(): void
    {
        $this->recordScript(self::FILE, self::KEY, self::LABEL);
        $this->switchOnScript(self::FILE);
        $this->scriptTasksOn = false;

        $this->scriptSwitch([self::KEY => [7, 8]])->failEveryQueuedJob();

        $refusal = sprintf(ScriptTaskMasterSwitch::OFF, self::LABEL);
        self::assertSame([[7, 'failed', $refusal], [8, 'failed', $refusal]], $this->failedScriptJobs);
    }

    public function testOffMovesNoRowForAClash(): void
    {
        $this->recordScript(self::FILE, self::KEY, self::LABEL);
        $this->switchOnScript(self::FILE);
        $this->scriptTasksOn = false;

        self::assertSame([], $this->scriptCatalog()->clashes([]));
    }

    public function testTheLauncherStartsNothingWhileOff(): void
    {
        $this->scriptTasksOn = false;
        $launcher = new ScriptTaskProbeLauncher(self::createStub(LoggerInterface::class), $this->scriptMasterSwitch());

        $started = $launcher->start(again: true);

        self::assertFalse($started->isSuccess());
        self::assertFalse($started->isFailure());
        self::assertSame(ScriptTaskMasterSwitch::OFF_REQUEST, $started->getMessage());
    }

    /** Opening the Script Tasks page starts a check, which runs the user's scripts. */
    public function testTheLauncherRefusesOnAServerThatRunsNoJobs(): void
    {
        $this->scriptTasksOn = true;
        $launcher = new ScriptTaskProbeLauncher(self::createStub(LoggerInterface::class), $this->scriptMasterSwitch());

        putenv('APP_DISABLE_JOBS=1');
        try {
            $started = $launcher->start(again: true);
        } finally {
            putenv('APP_DISABLE_JOBS');
        }

        self::assertTrue($started->isFailure());
        self::assertSame('This server runs no jobs, because APP_DISABLE_JOBS is set.', $started->getMessage());
    }

    /**
     * Each file that names the tasks folder, with why. A new reader of the folder lands here,
     * so whoever adds one also answers whether it asks the master switch.
     */
    public function testOnlyTheReadersThatAskTheSwitchNameTheTasksFolder(): void
    {
        $readers = [];
        foreach (['src', 'bin'] as $tree) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::REPOSITORY . '/' . $tree, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'tasksDir()')) {
                    $readers[] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::REPOSITORY) + 1));
                }
            }
        }
        sort($readers);

        self::assertSame([
            'bin/script-task-probe.php',
            'src/Config/AppDataRoot.php',
            'src/Kernel/Definitions/TasksDefinitions.php',
            'src/Kernel/Definitions/WebDefinitions.php',
        ], $readers);

        $bindings = (string) file_get_contents(self::REPOSITORY . '/src/Kernel/Definitions/TasksDefinitions.php')
            . (string) file_get_contents(self::REPOSITORY . '/src/Kernel/Definitions/WebDefinitions.php');
        preg_match_all('/([A-Za-z]+)::class => autowire\(\)\s*->constructorParameter\(\'folder\'[^\n]*tasksDir\(\)/', $bindings, $bound);
        sort($bound[1]);
        self::assertSame(['ScriptTaskController', 'ScriptTaskLoader', 'ScriptTaskProbeRun', 'ScriptTaskWatchDuty'], $bound[1]);
        foreach (['Tasks/Scripts/ScriptTaskLoader', 'Tasks/Scripts/ScriptTaskProbeRun', 'Tasks/Scripts/ScriptTaskWatchDuty', 'Web/Controllers/ScriptTaskController'] as $class) {
            self::assertStringContainsString('$this->masterSwitch->isOn()', (string) file_get_contents(self::REPOSITORY . '/src/' . $class . '.php'), $class);
        }
    }
}
