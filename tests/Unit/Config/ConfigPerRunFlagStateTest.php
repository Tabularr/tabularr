<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Tasks\Execution\Models\MasterOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Characterization of the per-run master options: the precedence rules that decide a
 * flag's value, and what survives across two runs on one long-lived process.
 *
 * The options themselves live on {@see RunOptions}. But they are still built from a real
 * {@see Config} over a real config.json here, because that is the wiring these rules
 * depend on: `global_config.skip_hidden` reaches the run by being pushed in from Config,
 * and a test that skipped Config would not notice if that seam were cut.
 *
 * Why this file exists: before this test, {@see \Tests\Unit\Config\ConfigTest} touched
 * exactly four flag getters, and the precedence helpers had no direct coverage at all.
 * While 59 production files read these flags. The rules encoded here are the contract
 * any refactor of the flag surface must preserve.
 *
 * Two of those rules changed when task options got a single owner
 * (docs/TASK_ENGINE.md "Task options"), and the tests moved with them:
 *
 * - config.json's `defaults` section is gone. The engine baseline is now CliOptions'
 * own property initializers, and a legacy document's leftover section is ignored
 * (pinned below).
 * - the `tasks.default_*` overlay is applied *into* CliOptions by
 * {@see RunOptions::applyMasterDefaults()}. Once at hydration, and again at every run
 * boundary. Instead of being consulted inside each getter. The old getter-time
 * overlay only yielded to a real CLI flag, so on a web-launched job the
 * /settings/tasks value silently beat the option the user chose in the Run Task
 * panel. `setDatabaseSettings()` alone therefore no longer moves a getter; the
 * tests below call both, exactly as ConfigSettingsHydrator does.
 *
 * @see \Tests\Unit\Config\TaskOptionPrecedenceTest for the full tier chain.
 */
final class ConfigPerRunFlagStateTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string $tempRoot;
    private string $configPath;
    /** @var array<int, string> */
    private array $originalArgv = [];

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->tempRoot = $this->createTemporaryDirectory('config-perrun');
        mkdir($this->tempRoot . '/logs', 0777, true);

        $this->configPath = $this->tempRoot . '/config.json';
        $this->writeConfig();

        /** @var array<int, string> $argv */
        $argv = $GLOBALS['argv'] ?? [];
        $this->originalArgv = $argv;
        $GLOBALS['argv'] = ['bin/task-worker'];
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        $GLOBALS['argv'] = $this->originalArgv;
        if (is_dir($this->tempRoot . '/logs')) {
            rmdir($this->tempRoot . '/logs');
        }
    }

    /**
     * @param array<string, mixed> $globalConfigExtra Values merged into `global_config`.
     * @param array<string, mixed>|null $legacyDefaults A retired `defaults` section, for the
     * test that pins it as ignored.
     */
    private function writeConfig(array $globalConfigExtra = [], ?array $legacyDefaults = null): void
    {
        $document = [
            'schema_version' => 2,
            'global_config' => array_merge([
                'log_dir' => $this->tempRoot . '/logs',
            ], $globalConfigExtra),
        ];
        if ($legacyDefaults !== null) {
            $document['defaults'] = $legacyDefaults;
        }

        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** What ConfigSettingsHydrator does with the app_settings rows, in the same order. */
    /** @param array<string, mixed> $settings */
    private function hydrate(Config $config, array $settings): void
    {
        $config->setDatabaseSettings($settings);
        $config->runOptions()->applyMasterDefaults($settings);
    }

    // Precedence: the rules 59 production files depend on

    public function testAFlagWithNoCliFlagAndNoOverlayComesFromTheEngineBaseline(): void
    {
        $config = new Config([], $this->configPath);

        self::assertFalse($config->runOptions()->isUpdateVersionTag(), 'rename baseline is off');
        self::assertSame(0, $config->runOptions()->getDelaySeconds(), 'delay baseline is 0 — pace is opt-in');
    }

    /** A retired `defaults` section cannot override the engine's run options. */
    public function testALegacyDefaultsSectionInTheDocumentIsIgnored(): void
    {
        $this->writeConfig([], ['update_version_tag' => false, 'delay_seconds' => 7, 'skip_processed' => false]);

        $config = new Config([], $this->configPath);

        self::assertFalse($config->runOptions()->isUpdateVersionTag(), 'the retired section must not decide a flag');
        self::assertSame(0, $config->runOptions()->getDelaySeconds());
        self::assertTrue($config->runOptions()->isSkipProcessed());
    }

    /**
     * The constructor's CLI arguments are keyed by the spec's *cliKey* ('dry-run'),
     * while {@see RunOptions::setScriptDefaults()} is keyed by its *overrideKey*
     * ('dry_run'). Pinned because the two names differ for several flags, and mixing
     * them up is silent: an unknown key is ignored rather than rejected.
     */
    public function testCliArgumentsAreKeyedByCliKeyNotOverrideKey(): void
    {
        self::assertTrue((new Config(['dry-run' => true], $this->configPath))->runOptions()->isDryRun());
        self::assertFalse((new Config(['dry_run' => true], $this->configPath))->runOptions()->isDryRun());
    }

    public function testAnExplicitCliFlagBeatsAScriptDefault(): void
    {
        $config = new Config(['update-version-tag' => false], $this->configPath);
        $config->runOptions()->setScriptDefaults(['update_version_tag' => true]);

        self::assertFalse($config->runOptions()->isUpdateVersionTag(), 'An explicit CLI flag must win over a script default.');
    }

    public function testAnExplicitCliFlagBeatsADatabaseSettingOverlay(): void
    {
        $config = new Config(['skip-processed' => false], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => true]);

        self::assertFalse($config->runOptions()->isSkipProcessed(), 'An explicit CLI flag must win over the app_settings overlay.');
    }

    public function testADatabaseSettingOverlayBeatsTheEngineBaselineWhenNoCliFlagWasGiven(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => false]);

        self::assertFalse($config->runOptions()->isSkipProcessed());
    }

    /**
     * "Absent" and "false" are different: an overlay key that is not present must fall
     * through to the baseline rather than being read as false.
     */
    public function testAnAbsentOverlayKeyFallsThroughRatherThanReadingAsFalse(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['some.unrelated.key' => true]);

        self::assertTrue($config->runOptions()->isSkipProcessed());
        self::assertTrue($config->runOptions()->isCheckFileUse());
        self::assertSame(0, $config->runOptions()->getDelaySeconds());
    }

    public function testTheDelayOverlayIsReadAsAnIntegerFromTheDatabaseSetting(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_delay_seconds' => 42]);

        self::assertSame(42, $config->runOptions()->getDelaySeconds());
    }

    /**
     * The overlay is a *default*, not an override: it must lose to the option the run
     * actually set. This is the regression the getter-time overlay caused. A web job
     * never sets `cliOverrides`, so /settings/tasks beat the Run Task panel.
     */
    public function testTheOverlayLosesToAnOptionTheRunExplicitlySet(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => false]);

        $config->runOptions()->setScriptDefaults(['skip_processed' => true]);

        self::assertTrue($config->runOptions()->isSkipProcessed());
    }

    /**
     * isSkipHidden has its own three-way precedence and deliberately no app_settings
     * overlay: CLI flag, then `global_config.skip_hidden`, then the engine baseline.
     */
    public function testSkipHiddenPrefersGlobalConfigOverTheBaseline(): void
    {
        $this->writeConfig(['skip_hidden' => false]);
        $config = new Config([], $this->configPath);

        self::assertFalse($config->runOptions()->isSkipHidden());
    }

    public function testSkipHiddenFallsBackToTheBaselineWhenGlobalConfigOmitsIt(): void
    {
        $config = new Config([], $this->configPath);

        self::assertTrue($config->runOptions()->isSkipHidden());
    }

    public function testSkipHiddenPrefersAnExplicitCliFlagOverGlobalConfig(): void
    {
        $this->writeConfig(['skip_hidden' => false]);
        $config = new Config(['skip-hidden' => true], $this->configPath);

        self::assertTrue($config->runOptions()->isSkipHidden());
    }

    /** isSkipHidden has no app_settings overlay by design. Config.json is the sole store. */
    public function testSkipHiddenIgnoresTheDatabaseSettingsOverlayEntirely(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings(['tasks.default_skip_hidden' => false]);

        self::assertTrue($config->runOptions()->isSkipHidden());
    }

    // Per-run isolation: what leaks from one job into the next

    /**
     * A task-worker process chains many jobs (TaskWorkerService::runJob loops on
     * claimNextEligible), and Config is a container singleton. So whatever job 1
     * writes is still there when job 2 starts.
     *
     * setScriptDefaults() only applies the keys present in the array it is handed, so
     * a flag job 2 says nothing about keeps job 1's value instead of falling back to
     * the configured default.
     */
    public function testAFlagSetByOneRunDoesNotSurviveIntoTheNextRunThatOmitsIt(): void
    {
        $config = new Config([], $this->configPath);

        // Job 1: a task whose merged options turn the version-tag stamp on.
        $config->runOptions()->setScriptDefaults(['update_version_tag' => true]);
        self::assertTrue($config->runOptions()->isUpdateVersionTag(), 'Precondition: job 1 turned rename on.');

        // Job 2: a different task that says nothing about rename at all.
        $config->runOptions()->beginRun([]);

        self::assertFalse(
            $config->runOptions()->isUpdateVersionTag(),
            'Job 2 never mentioned rename, so it must see the engine baseline — not job 1\'s value.',
        );
    }

    /**
     * The same leak, on the flags that decide *which files get processed*.
     *
     * BatchTaskAdapter only calls setScriptDefaults(['files' => …, 'directories' => …])
     * when the job resolved some target paths, and then aborts the run if both are
     * empty. With state carried over, job 2's empty targets are masked by job 1's. So
     * the guard passes and job 2 processes job 1's files.
     */
    public function testTargetFilesFromOneRunDoNotSurviveIntoTheNextRun(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['files' => ['/media/job1.mkv'], 'directories' => ['/media/job1']]);
        self::assertSame(['/media/job1.mkv'], $config->runOptions()->getFiles(), 'Precondition: job 1 set its targets.');

        $config->runOptions()->beginRun([]);

        self::assertSame([], $config->runOptions()->getFiles(), 'Job 2 must not inherit job 1\'s target files.');
        self::assertSame([], $config->runOptions()->getDirectories(), 'Job 2 must not inherit job 1\'s target directories.');
    }

    /**
     * A Bazarr run lists the subtitle files it registers as Bazarr's, so its trigger source must
     * end with it, or the next run on the same worker would list its files as Bazarr's too.
     */
    public function testTheTriggerSourceOfOneRunDoesNotSurviveIntoTheNextRun(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setTriggerSource('bazarr');
        self::assertSame('bazarr', $config->runOptions()->getTriggerSource(), 'Precondition: job 1 came from Bazarr.');

        $config->runOptions()->beginRun([]);

        self::assertSame('manual', $config->runOptions()->getTriggerSource(), 'Job 2 must not inherit job 1\'s trigger source.');
    }

    /**
     * Task options are per-run state and no longer live on Config at all: they ride on
     * TaskRunOptions, which BatchTaskAdapter re-seeds wholesale at the start of every
     * run, so one job's options cannot reach the next. Pinned here so a future change
     * cannot quietly park them back on the singleton. The shape that made the
     * cross-job leak possible.
     *
     * @see \Tests\Unit\Tasks\Execution\BatchTaskAdapterTest for the seeding.
     */
    public function testConfigDoesNotCarryTaskOptions(): void
    {
        foreach (['setTaskOptions', 'getTaskOptions', 'getTaskOption'] as $method) {
            self::assertFalse(
                method_exists(Config::class, $method),
                "Config::{$method}() is back: per-run task options must live on TaskRunOptions, not on a process-wide singleton.",
            );
        }
    }

    /**
     * Neither does Config carry the master run options. They and their mutators live in
     * {@see RunOptions}.
     *
     * Pinned as a list rather than a comment because the failure mode is silent: a getter
     * quietly re-added to Config would work, and would put per-run state back on a
     * container singleton that also answers questions about the installation. The exact
     * shape that leaked one job's flags into the next. `runOptions()` is the one door;
     * `getMediaInfoWorkers()` is the one deliberate exception (it resolves across
     * config.json, the Automatic resolver AND the run tiers, and its docblock says so).
     */
    public function testConfigDoesNotCarryTheMasterRunOptions(): void
    {
        $moved = [
            'isLogReasoning', 'isDryRun', 'isIgnoreErrors', 'isSilent', 'isDebug',
            'isErrorsOnly', 'isSkipHidden', 'isSkipProcessed', 'isRemoveTempTracks', 'isShowProgress',
            'isPerfTrace', 'isCheckFileUse', 'isUpdateVersionTag', 'isWriteLogFile', 'isFormatting', 'isRunAll',
            'getFileSource', 'isStartedByPersonOrSchedule', 'getTriggerSource', 'getDelaySeconds', 'getFileTimeLimitSeconds', 'getBatchMode', 'getDefines',
            'getFilters', 'getDirectories', 'getFiles', 'getIncludePaths', 'getExcludePaths',
            'getIncludeFilenames', 'getExcludeFilenames', 'getIncludeExtensions', 'getExcludeExtensions',
            'getRequiredTitleTags', 'getExcludedTitleTags', 'getRequiredTitleTagMode',
            'replaceIncludeExtensions', 'replaceExcludeExtensions',
            'setScriptDefaults', 'applyMasterDefaults', 'beginRun',
        ];

        foreach ($moved as $method) {
            self::assertFalse(
                method_exists(Config::class, $method),
                "Config::{$method}() is back: the master run options belong to RunOptions, not to the installation's config object.",
            );
            self::assertTrue(
                method_exists(RunOptions::class, $method),
                "RunOptions::{$method}() is missing: it is the single owner of the per-run options.",
            );
        }
    }

    /**
     * Config keeps exactly one door to the run options, and it is the same object every
     * time. The container binds `RunOptions::class` to it, so a second instance would
     * mean the run boundary reset something nobody reads.
     */
    public function testConfigExposesOneStableRunOptionsInstance(): void
    {
        $config = new Config([], $this->configPath);

        self::assertSame($config->runOptions(), $config->runOptions());
    }

    /** The run a command line started obeys it over every other tier, whatever the run itself says. */
    public function testTheRunTheCommandLineStartedObeysIt(): void
    {
        $config = new Config(['dry-run' => true, 'dir' => ['/media/a']], $this->configPath);

        $config->runOptions()->beginRun(['dry_run' => false, 'directories' => ['/media/b']], ofCommandLine: true);

        self::assertTrue($config->runOptions()->isDryRun());
        self::assertSame(['/media/a'], $config->runOptions()->getDirectories());
        self::assertTrue($config->runOptions()->hasCliOverride('dry_run'));
    }

    /**
     * A process takes the runs that wait in the queue after the run it was started for. What the
     * person wrote is no part of those, so a task that deletes files reaches only its own.
     */
    public function testAQueuedRunTakesNothingFromTheCommandLineOfTheProcess(): void
    {
        $config = new Config(['dry-run' => true, 'dir' => ['/media/a'], 'file' => ['/media/a/1.mkv'], 'mediainfo-workers' => 9], $this->configPath);
        $config->runOptions()->beginRun([], ofCommandLine: true);

        $config->runOptions()->beginRun();
        $config->runOptions()->setScriptDefaults(['files' => ['/media/b/2.mkv'], 'directories' => []]);

        self::assertSame(['/media/b/2.mkv'], $config->runOptions()->getFiles());
        self::assertSame([], $config->runOptions()->getDirectories());
        self::assertFalse($config->runOptions()->isDryRun());
        self::assertFalse($config->runOptions()->hasCliOverride('mediainfo_workers'));
    }

    /** `--dry-run=false` on the started run must not make a queued dry run change files. */
    public function testAQueuedDryRunStaysDryAfterARunStartedWithTheFlagOff(): void
    {
        $config = new Config(['dry-run' => false], $this->configPath);
        $config->runOptions()->beginRun([], ofCommandLine: true);

        $config->runOptions()->beginRun(['dry_run' => true]);

        self::assertTrue($config->runOptions()->isDryRun());
    }

    /** Every option of the registry that is the run's own is gone for the next run, and every other one stays. */
    public function testOnlyTheOptionsOfTheProcessReachAQueuedRun(): void
    {
        $stay = [];
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->overrideKey === null) {
                continue;
            }
            $value = match ($spec->type) {
                OptionSpec::TYPE_BOOL => true,
                OptionSpec::TYPE_INT => 7,
                OptionSpec::TYPE_STRING => 'all',
                default => ['x'],
            };
            $run = new RunOptions([$spec->cliKey => $value], []);
            $run->beginRun([], ofCommandLine: true);
            self::assertTrue($run->hasCliOverride($spec->overrideKey), $spec->cliKey . ' holds for the run it started.');
            $run->beginRun();
            if ($run->hasCliOverride($spec->overrideKey)) {
                $stay[] = $spec->cliKey;
            }
        }

        self::assertSame(['defines', 'silent', 'debug', 'errors-only', 'show-progress', 'formatting'], $stay);
    }

    /** An option a person sets for one run in Run Task can never belong to the process. */
    public function testNoOptionOfARunTaskPanelBelongsToTheProcess(): void
    {
        foreach ((new OptionSpecRegistry())->all() as $spec) {
            if ($spec->ofProcess) {
                self::assertNotContains($spec->overrideKey, MasterOptions::keys());
            }
        }
    }

    /** What a program gives its own start, as the task worker does, holds for every run it takes. */
    public function testWhatTheProgramSetItselfHoldsForEveryRun(): void
    {
        $run = new RunOptions(['write-log-file' => false], ['write-log-file' => true]);
        $run->beginRun(['write_log_file' => false], ofCommandLine: true);
        self::assertTrue($run->isWriteLogFile());

        $run->beginRun(['write_log_file' => false]);

        self::assertTrue($run->isWriteLogFile());
    }

    /**
     * The overlay is process-scoped, not per-run: a run boundary must not drop it.
     *
     * This is sharper than it looks now that the overlay is applied *into* CliOptions
     * rather than read inside the getters: beginRun() throws CliOptions away and
     * rebuilds it, so it has to re-apply the master defaults itself. Without that,
     * job 1 would honor /settings/tasks and every job after it would silently fall
     * back to the bare baseline. A leak that only shows up on the second job of a
     * chained worker.
     */
    public function testARunBoundaryKeepsTheDatabaseSettingsOverlay(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => false, 'tasks.default_delay_seconds' => 9]);

        $config->runOptions()->beginRun([]);

        self::assertFalse($config->runOptions()->isSkipProcessed(), 'The app_settings overlay is process-scoped and must survive a run boundary.');
        self::assertSame(9, $config->runOptions()->getDelaySeconds(), '…including the integer ones.');
    }

    /** …and the run's own options still outrank the overlay after the boundary. */
    public function testARunBoundaryStillLetsTheNewRunsOptionsBeatTheOverlay(): void
    {
        $config = new Config([], $this->configPath);
        $this->hydrate($config, ['tasks.default_skip_processed' => false]);

        $config->runOptions()->beginRun(['skip_processed' => true]);

        self::assertTrue($config->runOptions()->isSkipProcessed());
    }

    public function testBeginRunAppliesTheNewRunsOwnOptions(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->beginRun(['update_version_tag' => false, 'files' => ['/media/job2.mkv']]);

        self::assertFalse($config->runOptions()->isUpdateVersionTag());
        self::assertSame(['/media/job2.mkv'], $config->runOptions()->getFiles());
    }
}
