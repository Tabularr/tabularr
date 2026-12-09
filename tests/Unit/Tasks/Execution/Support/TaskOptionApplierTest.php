<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskRunOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The single authority for getting a run's options where the run can read them, shared
 * by the worker (BatchTaskAdapter) and the CLI (BatchTaskCliExecutor).
 *
 * Both front doors share this so they cannot drift apart. The CLI path must call
 * setTaskOptions(), or `--option languages=en` cannot reach a task at all. These
 * tests pin that both channels are used, and that the per-run tier is applied last.
 */
final class TaskOptionApplierTest extends TestCase
{
    /** @var list<array<mixed>> */
    private array $scriptDefaultCalls = [];
    /** @var array<mixed>|null */
    private ?array $taskOptions = null;
    private ?TaskRunOptions $runOptions = null;

    /**
     * @param array<string, mixed> $attributeDefaults
     * @param array<string, mixed> $perRun
     */
    private function apply(array $attributeDefaults, array $perRun): void
    {
        $this->scriptDefaultCalls = [];
        $this->taskOptions = null;

        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('setScriptDefaults')->willReturnCallback(
            function (array $o): void {
                $this->scriptDefaultCalls[] = $o;
            },
        );
        $masterOptions->method('getIncludeExtensions')->willReturn([]);
        $masterOptions->method('getExcludeExtensions')->willReturn([]);
        $masterOptions->method('replaceIncludeExtensions');
        $masterOptions->method('replaceExcludeExtensions');

        // TaskRunOptions is final and dependency-free, so it is used for real. Which
        // also means these tests exercise its actual replace-wholesale semantics.
        $this->runOptions = new TaskRunOptions();
        $applied = (new TaskOptionApplier($masterOptions, $this->runOptions, $this->extensionGroups()))->apply($attributeDefaults, $perRun);
        self::assertTrue($applied->isSuccess());
        $this->taskOptions = $this->runOptions->all();
    }

    private function extensionGroups(): ExtensionGroupService
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::merge([]));

        return $groups;
    }

    /** The gap this closed: task-specific options travel to the task at all. */
    // the precedence chain, through a REAL RunOptions

    /**
     * Every test above hands the applier a STUBBED RunOptions and asserts the calls it
     * makes. That pins the applier's own half of the contract and nothing else: a stub
     * has no tiers, so it cannot answer the question AGENTS.md actually states. "a tier
     * may only override the tiers below it". These three run the applier against the real
     * object, with tier 2 (`tasks.default_*`) already applied, and read the answer off the
     * getters a task would read.
     *
     * The failure they exist to catch is the one that motivated the whole tier design:
     * `tasks.default_*` re-applied at *getter* time, so the user's /settings/tasks value
     * beat the option the user had just typed into the Run Task panel.
     *
     * @param array<string, mixed> $master tier 2. The app_settings rows
     * @param array<string, mixed> $defaults tier 3. The task's #[Task(defaults: …)]
     * @param array<string, mixed> $perRun tiers 4–5. Preset + per-run
     */
    private function applyForReal(array $master, array $defaults, array $perRun): RunOptions
    {
        $runOptions = new RunOptions([]);
        $runOptions->applyMasterDefaults($master);

        $taskRunOptions = new TaskRunOptions();
        $applied = (new TaskOptionApplier($runOptions, $taskRunOptions, $this->extensionGroups()))
            ->apply($defaults, $perRun);
        self::assertTrue($applied->isSuccess());

        return $runOptions;
    }

    /** A key only tier 2 set keeps the user's /settings/tasks value all the way through. */
    public function testAMasterDefaultSurvivesATaskThatSaysNothingAboutTheKey(): void
    {
        $runOptions = $this->applyForReal(
            ['tasks.default_delay_seconds' => 30, 'tasks.default_skip_processed' => false],
            ['keywords' => ['rsg']],
            [],
        );

        self::assertSame(30, $runOptions->getDelaySeconds(), 'the applier must not invent a delay');
        self::assertFalse($runOptions->isSkipProcessed());
    }

    /**
     * Tier 3 beats tier 2. And this is exactly why a task must never declare a default
     * for a master key it does not own: an invented `delay => 0` here would land at tier 3
     * and silently overrule the user's setting for every run of that task.
     */
    public function testATaskAttributeDefaultBeatsTheMasterDefaultForTheSameKey(): void
    {
        $runOptions = $this->applyForReal(
            ['tasks.default_delay_seconds' => 30],
            ['delay_seconds' => 10],
            [],
        );

        self::assertSame(10, $runOptions->getDelaySeconds());
    }

    /** Tier 5 beats both, and does so for a key tier 3 also set. */
    public function testAPerRunOptionBeatsBothTheAttributeDefaultAndTheMasterDefault(): void
    {
        $runOptions = $this->applyForReal(
            ['tasks.default_delay_seconds' => 30, 'tasks.default_skip_processed' => false],
            ['delay_seconds' => 10],
            ['delay_seconds' => 2, 'skip_processed' => true],
        );

        self::assertSame(2, $runOptions->getDelaySeconds());
        self::assertTrue($runOptions->isSkipProcessed(), 'tier 5 beats tier 2 for a key tier 3 never mentioned');
    }

    public function testTaskSpecificOptionsReachTaskOptions(): void
    {
        $this->apply(
            ['languages' => ['en']],
            ['languages' => ['en', 'eng'], 'subtitle_formats' => ['srt']],
        );

        self::assertSame(
            ['languages' => ['en', 'eng'], 'subtitle_formats' => ['srt']],
            $this->taskOptions,
        );
    }

    /** Tier 5 beats tier 3. Array_merge, not `+`, is what makes that true. */
    public function testAPerRunOptionBeatsTheAttributeDefaultForTheSameKey(): void
    {
        $this->apply(['bitrate_threshold_kbps' => 5000], ['bitrate_threshold_kbps' => 8000]);

        self::assertSame(['bitrate_threshold_kbps' => 8000], $this->taskOptions);
    }

    /** An attribute default the run does not mention still reaches the task. */
    public function testAttributeDefaultsSurviveWhenNotOverridden(): void
    {
        $this->apply(['languages' => ['en'], 'subtitle_formats' => ['srt']], ['languages' => ['de']]);

        self::assertSame(['languages' => ['de'], 'subtitle_formats' => ['srt']], $this->taskOptions);
    }

    /** Master keys ride the RunOptions channel too, so `--option dry_run=true` works. */
    public function testPerRunOptionsAreAppliedThroughScriptDefaultsAfterTheAttributeDefaults(): void
    {
        $this->apply(['skip_processed' => true], ['skip_processed' => false, 'languages' => ['en']]);

        self::assertSame(
            [
                ['skip_processed' => true],                          // tier 3
                ['skip_processed' => false, 'languages' => ['en']],  // tier 5, applied after
            ],
            $this->scriptDefaultCalls,
            'the per-run tier must be applied AFTER the attribute defaults or it cannot win',
        );
    }

    /** With nothing per-run, behavior is defaults-only. And still on both channels. */
    public function testDefaultsOnlyStillReachBothChannels(): void
    {
        $this->apply(['languages' => ['en']], []);

        self::assertSame([['languages' => ['en']]], $this->scriptDefaultCalls);
        self::assertSame(['languages' => ['en']], $this->taskOptions);
    }

    /**
     * A task with no defaults and no per-run options must still get an (empty)
     * taskOptions map: a task option would otherwise read whatever the
     * previous caller left behind.
     */
    public function testTaskOptionsAreAlwaysSetEvenWhenEmpty(): void
    {
        $this->apply([], []);

        self::assertSame([], $this->scriptDefaultCalls, 'nothing to apply -> no pointless calls');
        self::assertSame([], $this->taskOptions);
    }

    public function testAtGroupTokensExpandOntoConfigAndStayRawOnTaskRunOptions(): void
    {
        $includeExtensions = ['@video', 'nfo'];
        $replaced = null;
        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('setScriptDefaults')->willReturnCallback(
            static function (array $o) use (&$includeExtensions): void {
                if (isset($o['include_extensions']) && is_array($o['include_extensions'])) {
                    $includeExtensions = $o['include_extensions'];
                }
            },
        );
        $masterOptions->method('getIncludeExtensions')->willReturnCallback(static fn(): array => $includeExtensions);
        $masterOptions->method('getExcludeExtensions')->willReturn([]);
        $masterOptions->method('replaceIncludeExtensions')->willReturnCallback(
            static function (array $exts) use (&$replaced, &$includeExtensions): void {
                $replaced = $exts;
                $includeExtensions = $exts;
            },
        );
        $masterOptions->method('replaceExcludeExtensions');

        $runOptions = new TaskRunOptions();
        $applied = (new TaskOptionApplier($masterOptions, $runOptions, $this->extensionGroups()))->apply(
            [],
            ['include_extensions' => ['@video', 'nfo']],
        );

        self::assertTrue($applied->isSuccess());
        self::assertSame(['@video', 'nfo'], $runOptions->get('include_extensions'));
        self::assertIsArray($replaced);
        self::assertContains('mkv', $replaced);
        self::assertContains('vob', $replaced);
        self::assertContains('nfo', $replaced);
        self::assertNotContains('@video', $replaced);
    }

    /**
     * A leading dot is normalized away whether or not the list also names a group.
     *
     * The @group branch always stripped dots (ExtensionListParser does it), but a list
     * with no group at all was handed back untouched. So `.mkv` reached FileFilter and
     * the discovery SQL as `.mkv`, matched no file on earth, and the run reported a
     * clean success over zero files. Typing the dot is the obvious thing to do and every
     * other extension field in the app tolerates it.
     */
    public function testALeadingDotIsStrippedWithOrWithoutAGroupToExpand(): void
    {
        foreach ([['.mkv', 'MP4', ' .srt '], ['.mkv', '@video', '.nfo']] as $input) {
            $includeExtensions = $input;
            $replaced = null;
            $masterOptions = self::createStub(RunOptions::class);
            $masterOptions->method('setScriptDefaults')->willReturnCallback(
                static function (array $o) use (&$includeExtensions): void {
                    if (isset($o['include_extensions']) && is_array($o['include_extensions'])) {
                        $includeExtensions = $o['include_extensions'];
                    }
                },
            );
            $masterOptions->method('getIncludeExtensions')->willReturnCallback(static fn(): array => $includeExtensions);
            $masterOptions->method('getExcludeExtensions')->willReturn([]);
            $masterOptions->method('replaceIncludeExtensions')->willReturnCallback(
                static function (array $exts) use (&$replaced, &$includeExtensions): void {
                    $replaced = $exts;
                    $includeExtensions = $exts;
                },
            );
            $masterOptions->method('replaceExcludeExtensions');

            $applied = (new TaskOptionApplier($masterOptions, new TaskRunOptions(), $this->extensionGroups()))->apply(
                [],
                ['include_extensions' => $input],
            );

            self::assertTrue($applied->isSuccess());
            self::assertIsArray($replaced);
            self::assertContains('mkv', $replaced, 'dot stripped from ' . implode(',', $input));
            foreach ($replaced as $ext) {
                self::assertIsString($ext);
                self::assertStringStartsNotWith('.', $ext);
            }
        }
    }

    public function testAnUnknownGroupFailsTheLaunch(): void
    {
        $includeExtensions = ['@no-such-group'];
        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('setScriptDefaults')->willReturnCallback(
            static function (array $o) use (&$includeExtensions): void {
                if (isset($o['include_extensions']) && is_array($o['include_extensions'])) {
                    $includeExtensions = $o['include_extensions'];
                }
            },
        );
        $masterOptions->method('getIncludeExtensions')->willReturnCallback(static fn(): array => $includeExtensions);
        $masterOptions->method('getExcludeExtensions')->willReturn([]);
        $masterOptions->method('replaceIncludeExtensions');
        $masterOptions->method('replaceExcludeExtensions');

        $applied = (new TaskOptionApplier($masterOptions, new TaskRunOptions(), $this->extensionGroups()))->apply(
            [],
            ['include_extensions' => ['@no-such-group']],
        );

        self::assertTrue($applied->isFailure());
        self::assertStringContainsString('@no-such-group', $applied->getMessage());
    }

    // the four filter patterns, refused before the run rather than after

    /**
     * A filter pattern that will not compile fails the launch, with PCRE's reason.
     *
     * {@see \App\Library\Exclusions\FileFilter} can only fall back to matching such a pattern
     * literally, and that is a *different filter from the one the user typed*: read as
     * text, `/media/tv/` matches no stored path at all. Before this, the run started
     * anyway and reported success over an exclude that excluded nothing. Or, on the
     * include side, over a library it had filtered away entirely.
     *
     * All four options arrive through the same door, so all four are asserted: this is the
     * only place a task run, a preset-driven launch, an API call and a webhook share.
     *
     * @param 'include_paths'|'exclude_paths'|'include_filenames'|'exclude_filenames' $key
     */
    #[DataProvider('unusableFilterPatternProvider')]
    public function testAFilterPatternThatWillNotCompileFailsTheLaunch(
        string $key,
        string $option,
        string $pattern,
        string $reason,
        string $advice,
    ): void {
        $applied = $this->applyRaw([], [$key => [$pattern]]);

        self::assertTrue($applied->isFailure());
        self::assertSame(
            "$option '$pattern' is not a valid regex ($reason); write $advice, or escape the slashes",
            $applied->getMessage(),
        );
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function unusableFilterPatternProvider(): iterable
    {
        yield 'include-path' => ['include_paths', 'include-paths', '/media/tv/', "Unknown modifier 't'", '/media/tv'];
        yield 'exclude-path' => ['exclude_paths', 'exclude-paths', '/media/tv/', "Unknown modifier 't'", '/media/tv'];
        yield 'include-filename' => ['include_filenames', 'include-filenames', '.S01.E01.', "Unknown modifier 'E'", '.S01.E01'];
        yield 'exclude-filename' => ['exclude_filenames', 'exclude-filenames', '.S01.E01.', "Unknown modifier 'E'", '.S01.E01'];
    }

    /**
     * And the spellings that are fine stay fine. The refusal must not have become "any
     * pattern with a slash in it". The plain path is the spelling the failure message
     * above recommends, so a run using it has to launch; `/tv/i` is a real delimited regex
     * with a modifier, which is what these options are documented to accept.
     *
     * @param list<string> $patterns
     */
    #[DataProvider('usableFilterPatternProvider')]
    public function testAUsableFilterPatternLaunches(string $key, array $patterns): void
    {
        self::assertTrue($this->applyRaw([], [$key => $patterns])->isSuccess());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function usableFilterPatternProvider(): iterable
    {
        yield 'the plain path the error recommends' => ['include_paths', ['/media/tv']];
        yield 'a delimited regex with a modifier' => ['exclude_paths', ['/tv/i']];
        yield 'an ordinary literal' => ['exclude_filenames', ['sample.mkv']];
        yield 'a word bounded by the same letter' => ['exclude_filenames', ['sames']];
        yield 'nothing at all' => ['include_filenames', []];
        yield 'a blank line from a textarea' => ['exclude_paths', ['']];
    }

    /**
     * The bad pattern is refused even when a good one sits in front of it: the check has to
     * walk the list, not sample it.
     */
    public function testABadPatternIsFoundBehindAGoodOne(): void
    {
        $applied = $this->applyRaw([], ['exclude_paths' => ['/media/movies', '/media/tv/']]);

        self::assertTrue($applied->isFailure());
        self::assertStringContainsString('/media/tv/', $applied->getMessage());
    }

    /**
     * The refusal comes BEFORE the extension expansion. Both are launch-time refusals of
     * a value the user just typed, and whichever runs first is the one they are told about
     *. But the pattern check is read-only while the expansion rewrites the run's own
     * lists, so a failure raised after it would leave RunOptions half-rewritten for the
     * caller that logs the Result.
     */
    public function testTheFilterPatternIsCheckedBeforeTheExtensionGroupsAreExpanded(): void
    {
        $applied = $this->applyRaw([], [
            'exclude_paths' => ['/media/tv/'],
            'include_extensions' => ['@no-such-group'],
        ]);

        self::assertTrue($applied->isFailure());
        self::assertStringContainsString('/media/tv/', $applied->getMessage());
        self::assertStringNotContainsString('@no-such-group', $applied->getMessage());
    }

    /**
     * Runs the applier against a real {@see RunOptions}, and hands back the Result rather
     * than asserting it succeeded. Which is what {@see applyForReal()} does and what these
     * tests cannot use.
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $perRun
     * @return Result<null>
     */
    private function applyRaw(array $defaults, array $perRun): Result
    {
        return (new TaskOptionApplier(new RunOptions([]), new TaskRunOptions(), $this->extensionGroups()))
            ->apply($defaults, $perRun);
    }

    // -------------------------------------------------------------------------
    // The outbound-push master option

    // `ask_connections_to_rescan` decides whether a run asks the connections that cover what it
    // changed. It is a master option, so every batch task resolves it the same way, and this
    // applier is where its precedence and its coercion are pinned. See docs/CONNECTIONS.md
    // "Scan requests".
    // -------------------------------------------------------------------------

    /** Each connection's choice filters the request from its engine baseline, which is on. */
    public function testTheRequestStartsArmedForConnectionFiltering(): void
    {
        self::assertTrue($this->applyForReal([], [], [])->isAskConnectionsToRescan());
    }

    /** No Settings default feeds the option, so the connection's choice is the one filter. */
    public function testNoSettingDefaultFeedsTheRequest(): void
    {
        $options = $this->applyForReal(['tasks.default_ask_connections_to_rescan' => false], ['keywords' => ['rsg']], []);

        self::assertTrue($options->isAskConnectionsToRescan());
        $mapping = (new \ReflectionClass(RunOptions::class))->getConstant('MASTER_DEFAULT_SETTINGS');
        self::assertIsArray($mapping);
        self::assertNotContains('ask_connections_to_rescan', $mapping);
    }

    /**
     * An explicit per-run choice overrides the engine baseline.
     * @param array<string, mixed> $master
     * @param array<string, mixed> $perRun
     */
    #[DataProvider('perRunOverridesTierTwoCases')]
    public function testAPerRunChoiceOverridesTheSettingsTasksDefault(array $master, array $perRun, bool $expected): void
    {
        $runOptions = $this->applyForReal($master, [], $perRun);

        self::assertSame($expected, $runOptions->isAskConnectionsToRescan());
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function perRunOverridesTierTwoCases(): array
    {
        return [
            'explicit check enables requests' => [
                [],
                ['ask_connections_to_rescan' => true],
                true,
            ],
            'explicit uncheck beats the engine baseline' => [
                [],
                ['ask_connections_to_rescan' => false],
                false,
            ],
        ];
    }

    /**
     * The value arrives as `mixed`. A webhook, the API, a posted checkbox and a CLI
     * `--option` all carry it as a string. So the applier is where it becomes a bool.
     *
     * An unrecognizable value reads as OFF, not as "keep the default". That is the
     * opposite of what the old per-task read did, and deliberately so: for a switch that
     * pushes to somebody else's server, the safe reading of a value nobody can parse is
     * to send nothing.
     */
    #[DataProvider('outboundPushScalarCases')]
    public function testPostedScalarsCoerceToTheRightBoolean(mixed $raw, bool $expected): void
    {
        $runOptions = $this->applyForReal([], [], ['ask_connections_to_rescan' => $raw]);

        self::assertSame($expected, $runOptions->isAskConnectionsToRescan());
    }

    /** @return array<string, array{mixed, bool}> */
    public static function outboundPushScalarCases(): array
    {
        return [
            'string "1" is on' => ['1', true],
            'string "true" is on' => ['true', true],
            'string "on" is on' => ['on', true],
            'string "0" is off' => ['0', false],
            'string "false" is off' => ['false', false],
            'int 1 is on' => [1, true],
            'int 0 is off' => [0, false],
            'unparseable is off' => [['x'], false],
        ];
    }

    /**
     * The record the task monitor keeps names the default each option had before the run's
     * own options, and the tier that gave it: the task's own default, else Settings → Tasks.
     * A key the run set is recorded too, with the default it replaced.
     */
    public function testTheRecordNamesTheDefaultEachOptionHadBeforeTheRun(): void
    {
        $runOptions = new RunOptions([]);
        $runOptions->applyMasterDefaults(['tasks.default_delay_seconds' => 30, 'tasks.default_ask_connections_to_rescan' => '1']);
        $applier = new TaskOptionApplier($runOptions, new TaskRunOptions(), $this->extensionGroups());
        $defaults = ['languages' => ['en'], 'skip_processed' => false];

        $record = $applier->defaultsInEffect($defaults);
        self::assertTrue($applier->apply($defaults, ['delay_seconds' => 5, 'target_paths' => ['/movies']])->isSuccess());

        self::assertSame(['value' => ['en'], 'source' => RunSettingSource::Task], $record['languages']);
        self::assertSame(['value' => false, 'source' => RunSettingSource::Task], $record['skip_processed']);
        self::assertSame(['value' => true, 'source' => RunSettingSource::Settings], $record['ask_connections_to_rescan']);
        self::assertSame(['value' => 30, 'source' => RunSettingSource::Settings], $record['delay_seconds'], 'the default the run replaced');
        self::assertSame(['value' => false, 'source' => RunSettingSource::Settings], $record['dry_run'], 'an engine baseline counts as a default');
        self::assertSame([], $record['exclude_paths']['value']);
        self::assertArrayNotHasKey('target_paths', $record);
    }

    /**
     * A command-line run keeps what it resolved as a launch keeps the panel's fields: each
     * master field from Settings under the task's default, every task default, the run's own
     * options over both, and a command-line flag over everything.
     */
    public function testTheResolvedOptionsAreWhatThePanelWouldHaveSent(): void
    {
        $runOptions = new RunOptions(['log-reasoning' => true]);
        $runOptions->applyMasterDefaults(['tasks.default_delay_seconds' => 30, 'tasks.default_skip_processed' => '1']);
        $applier = new TaskOptionApplier($runOptions, new TaskRunOptions(), $this->extensionGroups());
        $definition = new TaskDefinition(
            'test-task',
            \stdClass::class,
            'Test task',
            '',
            true,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            [['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages']],
            ['languages' => ['en'], 'skip_processed' => false, 'log_reasoning' => false],
        );

        $resolved = $applier->resolvedOptions($definition, ['delay_seconds' => 5, 'languages' => ['de'], 'log_reasoning' => false]);

        self::assertSame(['de'], $resolved['languages']);
        self::assertSame(5, $resolved['delay_seconds'], 'the run beats Settings');
        self::assertFalse($resolved['skip_processed'], 'the task default beats Settings');
        self::assertTrue($resolved['log_reasoning'], 'the command-line flag beats the task and the run');
        self::assertFalse($resolved['dry_run'], 'an engine baseline is what the run uses');
    }

    /** A key the process's own command line set was decided by no default. */
    public function testTheRecordLeavesOutAKeyTheCommandLineSet(): void
    {
        $runOptions = new RunOptions(['delay-seconds' => 9]);
        $applier = new TaskOptionApplier($runOptions, new TaskRunOptions(), $this->extensionGroups());

        $record = $applier->defaultsInEffect([]);

        self::assertArrayNotHasKey('delay_seconds', $record);
        self::assertSame(RunSettingSource::Settings, $record['file_time_limit_seconds']['source']);
    }

    public function testPlainExtensionListsNormalizeBothChannels(): void
    {
        $master = $this->createMock(RunOptions::class);
        $master->method('getIncludeExtensions')->willReturn([' .MKV ', '', ' .SRT']);
        $master->method('getExcludeExtensions')->willReturn([' .ASS ', ' ']);
        $master->expects($this->once())->method('replaceIncludeExtensions')->with(['mkv', 'srt']);
        $master->expects($this->once())->method('replaceExcludeExtensions')->with(['ass']);
        $groups = $this->createMock(ExtensionGroupService::class);
        $groups->expects($this->never())->method('getMergedGroups');

        $result = new TaskOptionApplier($master, new TaskRunOptions(), $groups)->apply([], []);
        self::assertTrue($result->isSuccess());
    }

    public function testUnknownExcludeGroupRefusesLaunchWithoutReplacingExcludes(): void
    {
        $master = $this->createMock(RunOptions::class);
        $master->method('getIncludeExtensions')->willReturn(['mkv']);
        $master->method('getExcludeExtensions')->willReturn(['@missing']);
        $master->expects($this->never())->method('replaceExcludeExtensions');

        $result = new TaskOptionApplier($master, new TaskRunOptions(), $this->extensionGroups())->apply([], []);
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
    }

}
