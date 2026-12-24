<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Config;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The normative precedence chain for task-run options, pinned end to end.
 *
 * Lowest to highest:
 * 1. Engine baseline. CliOptions property initializers.
 * 2. Master defaults. App_settings `tasks.default_*`, applied at hydration.
 * 3. Task attribute. `#[Task(defaults: …)]` via setScriptDefaults().
 * 4. Preset options. Merged by TaskHandler at launch.
 * 5. Per-run options. Run Task UI / API / webhook / CLI.
 *
 * A tier only ever overrides the tiers below it. This file is the regression net for
 * the precedence of docs/TASK_ENGINE.md "Task options". `tasks.default_*` must not
 * be applied at getter time, or a /settings/tasks value beats the option the
 * user had just set in the Run Task panel. Any reintroduction of a getter-time
 * overlay fails {@see testSettingsDefaultDoesNotOverrideAnExplicitJobOption()}.
 */
final class TaskOptionPrecedenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $configPath;
    /** @var array<int, string> */
    private array $originalArgv = [];

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('precedence');
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/db', 0777, true);

        $this->configPath = $this->tempRoot . '/config.json';
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config' => [
                'log_dir' => $this->tempRoot . '/logs',
                'db_dir' => $this->tempRoot . '/db',
            ],
            'connections' => [],
            'libraries' => [],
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
     * Exactly what {@see \App\Config\Loading\ConfigSettingsHydrator::hydrate()} does with
     * the app_settings rows, in the same order.
     *
     * Both calls matter, and the second one is why: `setDatabaseSettings()` leaves the
     * rows readable through `getBoolSetting()` etc. If someone "helpfully" reintroduces
     * a getter-time overlay, the rows are sitting right there for it to read. So this
     * test only catches that regression because it populates the overlay store too.
     * Calling `applyMasterDefaults()` alone would pass against the very bug this file
     * exists to prevent.
     *
     * @param array<string, mixed> $settings
     */
    private function hydrate(Config $config, array $settings): void
    {
        $config->setDatabaseSettings($settings);
        $config->runOptions()->applyMasterDefaults($settings);
    }

    /**
     * Tier 2 beats tier 1: with no job option in play, the settings default is what a
     * run sees. That is what /settings/tasks is for.
     */
    public function testSettingsDefaultOverridesTheEngineBaseline(): void
    {
        $config = new Config([], $this->configPath);
        // Baseline is true; the user set "skip processed = off" on /settings/tasks.
        $this->hydrate($config, ['tasks.default_skip_processed' => false]);

        $this->assertFalse($config->runOptions()->isSkipProcessed());
    }

    /**
     * app_settings stores everything as a string; the overlay must coerce, not compare
     * truthily. `'0'` is a genuine false, and a naive `(bool)'0'`-free path that used
     * `!empty()` would silently keep the baseline.
     */
    public function testSettingsOverlayCoercesTheStringValuesAppSettingsActuallyStores(): void
    {
        $config = new Config([], $this->configPath);

        $this->hydrate($config, [
            'tasks.default_skip_processed' => '0',
            'tasks.default_delay_seconds' => '15',
            'tasks.version_tag.enabled' => '1',
        ]);

        $this->assertFalse($config->runOptions()->isSkipProcessed());
        $this->assertSame(15, $config->runOptions()->getDelaySeconds());
        $this->assertTrue($config->runOptions()->isUpdateVersionTag());
    }

    /**
     * Tier 5 beats tier 2, which was once a bug.
     *
     * The user set "skip processed = on" in the Run Task panel while
     * /settings/tasks says off. The per-run choice must win. Before the fix, the
     * getter re-applied the settings value on every read and returned false.
     */
    public function testSettingsDefaultDoesNotOverrideAnExplicitJobOption(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => false]);

        // What BatchTaskAdapter does with the merged job config.
        $config->runOptions()->setScriptDefaults(['skip_processed' => true]);

        $this->assertTrue($config->runOptions()->isSkipProcessed());
    }

    /** The integer analog: a per-run delay beats the settings default. */
    public function testSettingsDelayDefaultDoesNotOverrideAnExplicitJobOption(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_delay_seconds' => 30]);
        $this->assertSame(30, $config->runOptions()->getDelaySeconds());

        $config->runOptions()->setScriptDefaults(['delay_seconds' => 5]);

        $this->assertSame(5, $config->runOptions()->getDelaySeconds());
    }

    /** check_file_use rides the same path. */
    public function testSettingsCheckFileUseDefaultDoesNotOverrideAnExplicitJobOption(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_check_file_use' => false]);
        $this->assertFalse($config->runOptions()->isCheckFileUse());

        $config->runOptions()->setScriptDefaults(['check_file_use' => true]);

        $this->assertTrue($config->runOptions()->isCheckFileUse());
    }

    /**
     * Tier 5 (CLI) still beats tier 2, via the cliOverrides path. An explicit
     * `--skip false` must not be undone by the settings overlay that hydration
     * applies afterwards.
     */
    public function testExplicitCliFlagBeatsTheSettingsDefaultAppliedLater(): void
    {
        $config = new Config(['skip-processed' => false], $this->configPath);

        $this->hydrate($config, ['tasks.default_skip_processed' => true]);

        $this->assertFalse($config->runOptions()->isSkipProcessed());
    }

    /** An absent settings row leaves the engine baseline untouched. */
    public function testAbsentSettingsRowLeavesTheBaselineIntact(): void
    {
        $config = new Config([], $this->configPath);

        $this->hydrate($config, []);

        $this->assertTrue($config->runOptions()->isSkipProcessed(), 'Baseline skip_processed is true.');
        $this->assertTrue($config->runOptions()->isCheckFileUse(), 'Baseline check_file_use is true.');
        $this->assertSame(0, $config->runOptions()->getDelaySeconds(), 'Baseline delay is 0.');
    }

    /**
     * The timeout setting reaches a real task, through the real registry.
     *
     * Every other test here hands `setScriptDefaults()` a hand-written array, which is
     * why they all passed while `tasks.default_file_time_limit_seconds` was completely inert:
     * the tier machinery was never the problem. `TaskRegistry` copied
     * `file_time_limit_seconds => 7200` into the defaults of every task that did not declare a
     * timeout. All 59 of them. And those defaults are tier 3, so the fabricated value
     * overwrote the user's setting on every single run. A fixture cannot see that; only
     * the registry's own output can.
     *
     * {@see \Tests\Unit\Tasks\Execution\TaskOptionSchemaContractTest::testTheRegistryDoesNotInventDefaultsATaskNeverDeclared()}
     * guards the general rule; this pins the consequence that made it matter.
     */
    public function testTheSettingsTimeoutSurvivesARealTasksAttributeDefaults(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_file_time_limit_seconds' => '1800']);

        // Tier 3, exactly as BatchTaskAdapter sources it.
        /** @var array<string, mixed> $defaults */
        $defaults = (new TaskRegistry())->all()[TaskKeys::of(CleanSubtitleFiles::class)]->getDefaultOptions();
        $config->runOptions()->setScriptDefaults($defaults);

        $this->assertSame(1800, $config->runOptions()->getFileTimeLimitSeconds());
    }

    /** With no setting stored, a task that declares no timeout still runs with the baseline. */
    public function testATaskWithNoDeclaredTimeoutFallsBackToTheBaseline(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, []);

        /** @var array<string, mixed> $defaults */
        $defaults = (new TaskRegistry())->all()[TaskKeys::of(CleanSubtitleFiles::class)]->getDefaultOptions();
        $config->runOptions()->setScriptDefaults($defaults);

        $this->assertSame(3600, $config->runOptions()->getFileTimeLimitSeconds());
    }

    /**
     * The full chain in one run, in the order a real web job assembles it:
     * baseline to settings to attribute defaults to preset to job option.
     */
    public function testFullTierChainResolvesToTheHighestTierThatSetTheKey(): void
    {
        $config = new Config([], $this->configPath);

        // 2. hydration applies the user's /settings/tasks defaults
        $this->hydrate($config, [
            'tasks.default_skip_processed' => false,
            'tasks.default_delay_seconds' => 30,
            'tasks.default_check_file_use' => false,
        ]);

        // 3. the task's #[Task(defaults: …)]
        $config->runOptions()->setScriptDefaults(['delay_seconds' => 10, 'check_file_use' => true]);
        // 4. + 5. preset then job options, already merged by TaskHandler
        $config->runOptions()->setScriptDefaults(['delay_seconds' => 2]);

        $this->assertFalse($config->runOptions()->isSkipProcessed(), 'Only tier 2 set it → settings win.');
        $this->assertTrue($config->runOptions()->isCheckFileUse(), 'Tier 3 set it → attribute beats settings.');
        $this->assertSame(2, $config->runOptions()->getDelaySeconds(), 'Tier 5 set it → job option beats all.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function tasksFollowingTheFileUseSetting(): iterable
    {
        foreach ([TaskKeys::of(FixIncompatibleAac::class), TaskKeys::of(ExtractSubtitles::class)] as $id) {
            foreach ([true, false] as $setting) {
                yield $id . ($setting ? ' on' : ' off') => [$id, $setting];
            }
        }
    }

    /** Applies the file-use setting through each task's real attribute defaults. */
    #[DataProvider('tasksFollowingTheFileUseSetting')]
    public function testFileWritingTasksWithoutARecordedOverrideFollowTheFileUseSetting(string $id, bool $setting): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_check_file_use' => $setting ? '1' : '0']);
        $definition = (new TaskRegistry())->get($id);
        self::assertNotNull($definition);
        /** @var array<string, mixed> $defaults */
        $defaults = $definition->getDefaultOptions();
        $config->runOptions()->setScriptDefaults($defaults);

        self::assertSame($setting, $config->runOptions()->isCheckFileUse());
    }

    public function testBothTimeLimitsFollowEveryTierAndCliWins(): void
    {
        $config = new Config([], $this->configPath);
        $options = $config->runOptions();
        self::assertSame(3600, $options->getFileTimeLimitSeconds());
        self::assertSame(0, $options->getRunTimeLimitSeconds());
        $this->hydrate($config, ['tasks.default_file_time_limit_seconds' => 10, 'tasks.default_run_time_limit_seconds' => 20]);
        self::assertSame(10, $options->getFileTimeLimitSeconds());
        self::assertSame(20, $options->getRunTimeLimitSeconds());
        foreach ([[30, 40], [50, 60], [70, 80]] as [$file, $run]) {
            $options->setScriptDefaults(['file_time_limit_seconds' => $file, 'run_time_limit_seconds' => $run]);
            self::assertSame($file, $options->getFileTimeLimitSeconds());
            self::assertSame($run, $options->getRunTimeLimitSeconds());
        }
        $cli = new Config(['file-time-limit-seconds' => 90, 'run-time-limit-seconds' => 100], $this->configPath);
        $this->hydrate($cli, ['tasks.default_file_time_limit_seconds' => 10, 'tasks.default_run_time_limit_seconds' => 20]);
        $cli->runOptions()->setScriptDefaults(['file_time_limit_seconds' => 70, 'run_time_limit_seconds' => 80]);
        self::assertSame(90, $cli->runOptions()->getFileTimeLimitSeconds());
        self::assertSame(100, $cli->runOptions()->getRunTimeLimitSeconds());
    }

    /** @return iterable<string, array{class-string, string, string}> */
    public static function finishedOutputs(): iterable
    {
        yield 'Always Wait holds for a task that waits when unsure' => [FixAudioDelay::class, 'always-wait', 'always-wait'];
        yield 'a task that waits when unsure keeps that under Automatic' => [FixAudioDelay::class, 'install', 'wait-when-unsure'];
        yield 'a task that always waits keeps that under Wait When Unsure' => [SplitMultiEpisodeFile::class, 'wait-when-unsure', 'always-wait'];
        yield 'a task with no value of its own follows the setting' => [Remux::class, 'always-wait', 'always-wait'];
    }

    /**
     * Finished Output is the one option whose setting can beat a task's own value: the stricter of
     * the two holds, while a value of the run's own, which a preset gives too, still wins over both.
     *
     * @param class-string $task
     */
    #[DataProvider('finishedOutputs')]
    public function testTheStricterFinishedOutputOfTheTaskAndTheSettingHolds(string $task, string $setting, string $expected): void
    {
        $definition = (new TaskRegistry())->forClass($task);
        self::assertNotNull($definition);
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_finished_output' => $setting]);
        $applier = new TaskOptionApplier($config->runOptions(), new TaskRunOptions(), self::createStub(ExtensionGroupService::class));
        $defaults = array_intersect_key($definition->getDefaultOptions(), ['finished_output' => true]);

        self::assertSame($expected, $applier->resolvedOptions($definition, [])['finished_output'] ?? null, 'What a command line run stores.');
        self::assertSame($expected, $applier->defaultsInEffect($defaults)['finished_output']['value'] ?? null, 'What the task monitor compares with.');
        self::assertTrue($applier->apply($defaults, [])->isSuccess());
        self::assertSame($expected, $config->runOptions()->getFinishedOutputValue(), 'What the run does.');

        $config->runOptions()->beginRun();
        self::assertTrue($applier->apply($defaults, ['finished_output' => 'install'])->isSuccess());
        self::assertSame('install', $config->runOptions()->getFinishedOutputValue(), 'A value chosen for the run wins.');
    }
}
