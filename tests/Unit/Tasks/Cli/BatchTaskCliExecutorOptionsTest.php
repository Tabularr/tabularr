<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `--option key=value` must actually reach the run, from the CLI front door.
 *
 * The parser and the applier are each covered on their own ({@see \Tests\Unit\Config\Cli\TaskOptionArgParserTest},
 * {@see \Tests\Unit\Tasks\Execution\Support\TaskOptionApplierTest}). And both were green
 * while the seam between them was the entire bug. `BatchTaskCliExecutor` never called the
 * task-option channel at all, so no task-specific option could be set from the command
 * line, which is the reason a developer edited the option into the class before each run
 * (docs/TASK_ENGINE.md "Task options").
 *
 * Nothing else fails if `execute()` stops forwarding its overrides: the web front door has
 * its own test, and a task simply falls back to its declared default and looks fine. So
 * this pins the one line that carries them.
 *
 * The real `Config`, `TaskRunOptions` and `TaskOptionApplier` are used. The applier is
 * `final` and cannot be doubled, and asserting on a double would only prove the test's own
 * wiring. Execution stops at the `ProcessorInterface` check, which sits *after* the apply,
 * so no batch ever runs and the heavy collaborators are constructed but never called.
 */
final class BatchTaskCliExecutorOptionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $configPath;
    /** @var array<int, string> */
    private array $originalArgv = [];

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('cli-options');
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/db', 0777, true);

        $this->configPath = $this->tempRoot . '/config.json';
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'log_dir' => $this->tempRoot . '/logs',
                'db_dir'  => $this->tempRoot . '/db',
            ],
            'connections'    => [],
            'libraries'      => [],
        ], JSON_THROW_ON_ERROR));

        /** @var array<int, string> $argv */
        $argv = $GLOBALS['argv'] ?? [];
        $this->originalArgv = $argv;
        $GLOBALS['argv'] = ['bin/run.php'];
    }

    protected function tearDown(): void
    {
        $GLOBALS['argv'] = $this->originalArgv;
        @rmdir($this->tempRoot . '/logs');
        @rmdir($this->tempRoot . '/db');
    }

    /**
 * Run the CLI executor for a task whose attribute defaults are $defaults, with
 * $overrides standing in for parsed `--option` values, and hand back the options the
 * run would actually see.
 *
 * @param array<string, mixed> $defaults
 * @param array<string, mixed> $overrides
 */
    private function runWith(array $defaults, array $overrides, ?RunOptions $runOptions = null): TaskRunOptions
    {
        $runOptions ??= (new Config([], $this->configPath))->runOptions();
        $taskRunOptions = new TaskRunOptions();

        // stdClass is not a ProcessorInterface, so execute() returns a logicFailure at
        // that check. Which is deliberately *after* the options are applied.
        $instantiator = self::createStub(TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(new \stdClass());

        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(new TaskDefinition(
            'test-task',
            \stdClass::class,
            'Test task',
            '',
            true,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            [
                ['key' => 'purge_threshold', 'type' => 'number', 'label' => 'Purge threshold'],
                ['key' => 'opening_grace_seconds', 'type' => 'number', 'label' => 'Grace', 'step' => 0.5],
                ['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages'],
            ],
            $defaults,
            stagesOutput: isset($defaults['finished_output']),
        ));
        $catalog = new CliTaskCatalog($registry);

        $executor = new BatchTaskCliExecutor(
            $catalog,
            new \App\Tasks\Scripts\ScriptTaskLoader(new \App\Core\DataFolder\HandFilledFolder(sys_get_temp_dir() . '/no-script-tasks'), self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class), $instantiator, self::createStub(ResultHandler::class), self::createStub(\App\Tasks\Scripts\ScriptTaskSwitch::class), self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class)),
            self::createStub(BatchProcessorFactory::class),
            new TaskJobLifecycle(
                self::createStub(TaskJobLifecycleRepository::class),
                self::createStub(MercurePublisher::class),
                $resultHandler,
                $logger,
                $registry,
                new \App\Tasks\Execution\Support\TaskRunEventRecorder(self::createStub(\App\Core\Events\EventRecorder::class), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)),
                new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'),
                self::createStub(\App\Tasks\Execution\AwaitedOutages::class),
                self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
            ),
            $runOptions,
            $logger,
            $resultHandler,
            new BatchProgressBridge(
                new \App\Core\Utils\SystemMonotonicClock(),
                self::createStub(TaskJobLifecycleRepository::class),
                self::createStub(MercurePublisher::class),
                $logger,
                $resultHandler,
                self::createStub(DiscoveredFilesRecorder::class),
                new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
            ),
            self::createStub(BatchTaskFinalizer::class),
            new TaskOptionApplier($runOptions, $taskRunOptions, self::createStub(\App\Library\Extensions\ExtensionGroupService::class)),
            new LaunchOptionSanitizer($logger),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::jobSettings(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            self::createStub(\App\MediaServer\Notify\LibraryChangeBroadcaster::class),
        );

        // The logicFailure from the stdClass guard is expected and irrelevant here. It is
        // just how the run stops once the options have been applied.
        $executor->execute('test-task', $overrides)->log($resultHandler, __METHOD__);

        return $taskRunOptions;
    }

    /** A task-specific key given via `--option` reaches the task. */
    public function testAnOptionOverrideReachesTheRun(): void
    {
        $options = $this->runWith([], ['purge_threshold' => 7]);

        self::assertSame(7, $options->get('purge_threshold'));
    }

    /** `--option` is tier 5, so it beats the task's own declared default. */
    public function testAnOptionOverrideBeatsTheAttributeDefault(): void
    {
        $options = $this->runWith(['purge_threshold' => 3], ['purge_threshold' => 7]);

        self::assertSame(7, $options->get('purge_threshold'));
    }

    /** An override for one key must not wipe the defaults for the others. */
    public function testTheTasksOtherDefaultsSurviveAnOverride(): void
    {
        $options = $this->runWith(
            ['purge_threshold' => 3, 'opening_grace_seconds' => 2.0],
            ['purge_threshold' => 7],
        );

        self::assertSame(7, $options->get('purge_threshold'));
        self::assertSame(2.0, $options->get('opening_grace_seconds'));
    }

    /** A single `--option languages=en` parses to a string and reaches the task as a list. */
    public function testAScalarForAListOptionReachesTheRunAsAList(): void
    {
        $options = $this->runWith([], ['languages' => 'en']);

        self::assertSame(['en'], $options->get('languages'));
    }

    /** A key the task does not declare never reaches the run. */
    public function testAnUndeclaredOptionIsDropped(): void
    {
        $options = $this->runWith([], ['purge_threshold' => 7, 'not_an_option' => 'x']);

        self::assertSame(7, $options->get('purge_threshold'));
        self::assertNull($options->get('not_an_option'));
    }

    /** With no `--option` at all, the task still gets its declared defaults. */
    public function testDefaultsStillReachTheRunWithNoOverrides(): void
    {
        $options = $this->runWith(['purge_threshold' => 3], []);

        self::assertSame(3, $options->get('purge_threshold'));
    }

    /**
 * A master key given via `--option` travels the *other* channel. `setScriptDefaults()`
 * onto RunOptions. Because `TaskRunOptions` is not where a master option is read from.
 * Both channels or the flag half-works.
 */
    public function testAMasterKeyGivenAsAnOptionReachesTheRunOptionsToo(): void
    {
        $runOptions = (new Config([], $this->configPath))->runOptions();
        $taskRunOptions = new TaskRunOptions();
        self::assertTrue($runOptions->isSkipProcessed(), 'baseline');

        $applied = (new TaskOptionApplier($runOptions, $taskRunOptions, self::createStub(\App\Library\Extensions\ExtensionGroupService::class)))->apply([], ['skip_processed' => false]);
        self::assertTrue($applied->isSuccess());

        self::assertFalse($runOptions->isSkipProcessed());
    }

    /**
     * A run from the command line waits as strictly as the setting asks, also for a task that
     * declares less, and `--option finished_output=install` still wins, because a person typed it.
     *
     * @param array<string, mixed> $overrides
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['always-wait', [], 'always-wait'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['install', [], 'wait-when-unsure'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['always-wait', ['finished_output' => 'install'], 'install'])]
    public function testTheStricterFinishedOutputHoldsOnTheCommandLine(string $setting, array $overrides, string $expected): void
    {
        $runOptions = (new Config([], $this->configPath))->runOptions();
        $runOptions->applyMasterDefaults(['tasks.default_finished_output' => $setting]);

        $this->runWith(['finished_output' => 'wait-when-unsure'], $overrides, $runOptions);

        self::assertSame($expected, $runOptions->getFinishedOutputValue());
    }

    /** A job settings store whose every record succeeds. */
    private static function jobSettings(): \App\Tasks\Execution\History\JobSettingsRepository
    {
        $settings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $settings->method('record')->willReturn(\App\Core\Models\Result::success());

        return $settings;
    }
}
