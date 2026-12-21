<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\ValueCatalog;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskOptionReferences;
use App\Tasks\Execution\TaskOptionSchemaCheck;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tasks\System\MediaInfoSyncSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\RereadMediaInfoSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedStreamingPlatforms;
use App\Tasks\User\Find\FindMixedVideoQuality;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use App\Tasks\User\Fix\RepairDurationMismatch;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Tests\Support\Tasks\TaskKeys;

/**
 * Contract every task's `#[Task(optionsSchema: …)]` must satisfy, checked against the
 * real registry rather than a fixture. The point is to catch the task someone adds
 * next year without reading this file.
 *
 * The rule that matters is the first one, and it is here because it was violated 34
 * ways at once. When the shared master section was introduced, tasks that had been
 * hand-declaring `skip_processed` / `file_time_limit_seconds` / `include_extensions` for years kept
 * those rows, so the panel rendered each of them *twice*: once in the task's section,
 * once in the master section. The picker collects options by walking the inputs in
 * document order and assigning `options[key]`, so the master copy. Rendered last.
 * Won. Checking the "Skip processed" box the user could actually see changed nothing.
 */
final class TaskOptionSchemaContractTest extends TestCase
{
    private const string SETTINGS_PARTIALS = __DIR__ . '/../../../../src/Web/Views/partials/settings';

    /**
     * A settings file carries a row id as what it names, which only a declared kind says. An option
     * that holds one under another name, or says so in words, needs the declaration as well.
     */
    public function testEveryOptionThatHoldsRowIdsDeclaresTheirKind(): void
    {
        $covered = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach (LaunchOptionSanitizer::fieldsByKey($definition) as $key => $field) {
                $holds = TaskOptionReferences::namesRows($key)
                    || (in_array($field['type'] ?? '', ['number', 'tag-input'], true) && preg_match('/librar(?:y|ies)|connections?$/', $key) === 1)
                    || preg_match('/\b(?:by|with this) id\b/i', Cast::toString($field['description'] ?? '')) === 1;
                if (!$holds) {
                    continue;
                }
                self::assertNotNull(RowReference::ofField($field), $definition->getLabel() . ' does not declare what ' . $key . ' holds ids of.');
                $covered[$key] = RowReference::ofField($field)->value;
            }
        }

        self::assertSame('library', $covered['library_ids'] ?? null);
        self::assertSame('library', $covered['library_id'] ?? null);
        self::assertSame('connection', $covered['connection_ids'] ?? null);
        self::assertSame('rename_preset', $covered['preset_id'] ?? null);
        self::assertSame('record', $covered['restore_copy_id'] ?? null);
    }

    /**
     * An option's description names a tool as Settings → Tools does, so FFmpeg reads with its
     * capitals and never as the command `ffmpeg`, which a person types nowhere in the panel. A
     * description that names the packages a system installs, such as ffmpeg and mediainfo, writes
     * the package names as the package manager spells them.
     */
    public function testEveryOptionDescriptionSpellsFfmpegAsSettingsToolsDoes(): void
    {
        foreach ($this->everyField() as $at => $field) {
            $description = Cast::toString($field['description'] ?? '');
            if (str_contains($description, 'package')) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/(?<![`\/.\w-])ffmpeg(?![`\/.\w-])/', $description, $at . ' writes ffmpeg where Settings writes FFmpeg.');
        }
    }

    /**
     * Mixed finders compare episodes within a season. Only Find Mixed Streaming Platforms asks which
     * platforms to read, and the others read every platform Tabularr knows for their Platform column.
     */
    public function testMixedFinderCopyNamesTheSeasonAndOnlyThePlatformFinderAsksForPlatforms(): void
    {
        $registry = new TaskRegistry();
        $platforms = [];
        foreach ([FindMixedAudioLanguage::class, FindMixedReleaseGroups::class, FindMixedResolution::class, FindMixedVideoQuality::class, FindMixedStreamingPlatforms::class] as $class) {
            $definition = $registry->get(TaskKeys::of($class));
            self::assertNotNull($definition);
            self::assertStringStartsWith('Lists seasons whose episode', $definition->getDescription());
            foreach ($definition->getOptionsSchema() as $field) {
                if (is_array($field) && ($field['key'] ?? null) === 'streaming_platforms') {
                    $platforms[] = $class;
                    self::assertSame(
                        'Only these platforms are read from the file names, and a file from another platform counts as Unknown. Leave blank to read every platform Tabularr knows.',
                        $field['description'],
                    );
                }
            }
        }
        self::assertSame([FindMixedStreamingPlatforms::class], $platforms);
    }

    public function testEmbedSubtitlesShowsSupportedVideoExtensionsAndConversionChoice(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(EmbedSubtitles::class));
        self::assertNotNull($definition);
        self::assertSame(['mkv', 'mp4', 'm4v'], $definition->getDefaultOptions()['include_extensions']);
        self::assertFalse($definition->getDefaultOptions()['convert_to_mkv']);
        self::assertContains('convert_to_mkv', array_column($definition->getOptionsSchema(), 'key'));
        self::assertNotContains('include_extensions', $definition->getHiddenMasterOptions());
    }

    public function testEmbedSubtitlesDeclaresUnnamedLanguageOptionsUnderTracks(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(EmbedSubtitles::class));
        self::assertNotNull($definition);
        self::assertSame(EmbedSubtitles::DEFAULT_UNNAMED_SUBTITLES, $definition->getDefaultOptions()['unnamed_subtitles']);
        self::assertSame('undetermined', EmbedSubtitles::DEFAULT_UNNAMED_SUBTITLES);
        self::assertSame(EmbedSubtitles::DEFAULT_UNNAMED_SUBTITLE_LANGUAGE, $definition->getDefaultOptions()['unnamed_subtitle_language']);
        self::assertSame([], EmbedSubtitles::DEFAULT_UNNAMED_SUBTITLE_LANGUAGE);
        $fields = array_column($definition->getOptionsSchema(), null, 'key');
        $mode = $fields['unnamed_subtitles'];
        $language = $fields['unnamed_subtitle_language'];
        self::assertIsArray($mode);
        self::assertIsArray($language);
        self::assertSame('select', $mode['type']);
        self::assertIsArray($mode['options']);
        self::assertSame(['undetermined', 'detect', 'set'], array_column($mode['options'], 'value'));
        self::assertSame('tag-input', $language['type']);
        self::assertSame(ValueCatalog::SubtitleLanguage, $language['suggest']);
        self::assertSame('Tracks', $mode['heading']);
        self::assertSame('Tracks', $language['heading']);
    }

    /**
     * A task whose output is Matroska selects MKV in the visible extension filter, so a run
     * with the defaults never reaches another container. The task also skips one at run
     * time, which the task tests pin.
     *
     * @return iterable<string, array{string}>
     */
    public static function mkvOutputTasks(): iterable
    {
        yield 'Rebuild Frame Count Metadata' => [TaskKeys::of(RebuildFrameCountMetadata::class)];
        yield 'Trim Embedded Subtitles to Video Duration' => [TaskKeys::of(TrimSubtitlesToVideoDuration::class)];
        yield 'Fix Audio Sync Delay' => [TaskKeys::of(FixAudioDelay::class)];
    }

    #[DataProvider('mkvOutputTasks')]
    public function testATaskThatWritesMatroskaShowsAnMkvExtensionFilter(string $taskKey): void
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition);
        self::assertSame(['mkv'], $definition->getDefaultOptions()['include_extensions']);
        self::assertNotContains('include_extensions', $definition->getHiddenMasterOptions());
    }

    /** Converting a file is a choice the run makes, so the option exists and starts off. */
    public function testFixAudioDelayOffersConversionToMkvOffByDefault(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(FixAudioDelay::class));
        self::assertNotNull($definition);
        self::assertFalse($definition->getDefaultOptions()['convert_to_mkv']);
        $types = [];
        foreach ($definition->getOptionsSchema() as $field) {
            if (is_array($field) && ($field['key'] ?? null) === 'convert_to_mkv') {
                $types[] = $field['type'] ?? null;
            }
        }
        self::assertSame(['checkbox'], $types);
    }

    /**
     * A task that keeps each file's container says so, and exposes no conversion choice.
     *
     * @return iterable<string, array{string}>
     */
    public static function containerKeepingTasks(): iterable
    {
        yield 'Remux' => [TaskKeys::of(Remux::class)];
        yield 'Repair Files Missing Audio or Video' => [TaskKeys::of(RepairUnreadableContainers::class)];
        yield 'Rebuild Track Size Metadata' => [TaskKeys::of(RebuildTrackSizeMetadata::class)];
        yield 'Repair Duration Mismatch' => [TaskKeys::of(RepairDurationMismatch::class)];
        yield 'Fix AAC 5.1 Channel Layout' => [TaskKeys::of(FixIncompatibleAac::class)];
        yield 'Remove Subtitles in Other Languages' => [TaskKeys::of(RemoveNonEnglishSubtitles::class)];
        yield 'Remove Audio in Other Languages' => [TaskKeys::of(RemoveNonEnglishAudio::class)];
    }

    #[DataProvider('containerKeepingTasks')]
    public function testATaskThatKeepsTheContainerOffersNoConversion(string $taskKey): void
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition);
        self::assertArrayNotHasKey('convert_to_mkv', $definition->getDefaultOptions());
        self::assertNotContains('convert_to_mkv', array_column($definition->getOptionsSchema(), 'key'));
    }

    /**
     * The registry must pass a task's `#[Task(defaults: …)]` through untouched.
     *
     * A definition's defaults are tier 3 of the precedence chain, applied via
     * `setScriptDefaults()` *after* hydration has applied the `tasks.default_*` settings
     * (tier 2). So a default the registry *invents* for a task that never declared one
     * is not a harmless fallback. It is a tier-2 override that no task asked for, and
     * the lower tier it silently outranks is the user's own /settings/tasks value.
     *
     * `buildDefinitions()` must not copy `file_time_limit_seconds =>
     * 7200` into every task that did not declare a timeout, which was all 59 of them.
     * `tasks.default_file_time_limit_seconds` was therefore dead on arrival. The run and the
     * Run Task panel both showed 7200 no matter what the user saved. The engine
     * baseline in {@see \App\Config\CliOptions} is where a "what if the task says
     * nothing" answer belongs, because tier 1 is the tier the settings are meant to beat.
     *
     * {@see \App\Web\Presenters\TaskDefinitionPresenter} documents the same hazard and
     * avoids it deliberately; this pins the registry to the same rule.
     */
    public function testTheRegistryDoesNotInventDefaultsATaskNeverDeclared(): void
    {
        $scanner = new TaskClassScanner();
        $offenders = [];

        foreach ((new TaskRegistry())->all() as $id => $definition) {
            if ($definition->getScope() !== TaskDefinition::SCOPE_USER) {
                continue; // system tasks are hand-built, not attribute-driven
            }
            $attribute = $scanner->getAttribute($definition->getClassName());
            if ($attribute === null) {
                continue;
            }

            $invented = array_diff_key($definition->getDefaultOptions(), $attribute->defaults);
            foreach (array_keys($invented) as $key) {
                $offenders[] = $id . ' -> ' . Cast::toString($key);
            }
        }

        self::assertSame(
            [],
            $offenders,
            "The registry added these defaults to tasks that never declared them. A "
            . "definition's defaults are tier 3, so each of these silently overrides the "
            . "matching `tasks.default_*` setting (tier 2). Put the fallback in CliOptions' "
            . "property initializer (tier 1) instead:\n  "
            . implode("\n  ", $offenders),
        );
    }

    /**
     * The hardcoded system tasks' numeric option defaults must come from the named
     * `SettingsRegistry` consts, not from literals typed into the registration body.
     *
     * `memory_limit_mb => 1024` was such a literal, and it was the ceiling a library scan
     * actually died at. While the floor the same option is clamped against
     * (`TASK_WORKER_MEMORY_LIMIT_MIN_MB`) was already a named const in the registry. One
     * option, two bounds, two files, one of them magic. This pins the link rather than the
     * value: retuning a const is free and stays in one place, but re-inlining a literal that
     * disagrees with it fails here.
     */
    public function testSystemTaskNumericDefaultsComeFromTheSettingsRegistry(): void
    {
        $scanFamily = [
            'memory_limit_mb' => SettingsRegistry::SYSTEM_SCAN_MEMORY_LIMIT_MB,
            'run_time_limit_seconds' => SettingsRegistry::SYSTEM_SCAN_RUN_TIME_LIMIT_SECONDS,
        ];
        $expected = [
            TaskKeys::of(MediaInfoSyncSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIAINFO_SYNC_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::scan('scan') => $scanFamily,
            TaskKeys::scan('scan-and-update') => $scanFamily,
            TaskKeys::scan('deep-scan-and-update') => $scanFamily,
            TaskKeys::scan('force-populate-servarr') => $scanFamily,
            TaskKeys::scan('force-absolute-numbers') => $scanFamily,
            TaskKeys::scan('force-populate-plex') => $scanFamily,
            TaskKeys::scan('force-populate-jellyfin') => $scanFamily,
            TaskKeys::scan('force-populate-emby') => $scanFamily,
            TaskKeys::of(UpdateLibraryStatisticsSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_UPDATE_LIBRARY_STATISTICS_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::of(RereadMediaInfoSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_REREAD_MEDIAINFO_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::of(DatabaseOptimizeSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_DATABASE_OPTIMIZE_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::of(PruneHistoryAndLogsSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_PRUNE_HISTORY_AND_LOGS_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::sync('plex') => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS],
            // Jellyfin and Emby declare no sync options in their descriptors, so their Sync
            // tasks declare run_time_limit_seconds and nothing else. Neither `check_files` nor
            // `enrich_leaves` has an equivalent there, and a task never declares a knob it
            // cannot honor.
            TaskKeys::sync('jellyfin') => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::sync('emby') => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::of(BackUpDatabaseSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_BACK_UP_DATABASE_RUN_TIME_LIMIT_SECONDS],
            TaskKeys::of(InstallExternalToolsSystemTask::class) => ['run_time_limit_seconds' => SettingsRegistry::SYSTEM_INSTALL_EXTERNAL_TOOLS_RUN_TIME_LIMIT_SECONDS],
        ];

        $registry = (new TaskRegistry())->all();
        $mismatches = [];

        foreach ($expected as $id => $keys) {
            $definition = $registry[$id] ?? null;
            if (!$definition instanceof TaskDefinition) {
                $mismatches[] = $id . ' -> not registered';
                continue;
            }
            $defaults = $definition->getDefaultOptions();
            foreach ($keys as $key => $value) {
                $actual = $defaults[$key] ?? null;
                if ($actual !== $value) {
                    $mismatches[] = sprintf('%s -> %s: expected %s, got %s', $id, $key, var_export($value, true), var_export($actual, true));
                }
            }
        }

        self::assertSame(
            [],
            $mismatches,
            "These system task defaults no longer match their SettingsRegistry const. Tune the "
            . "const (one place, named, documented) instead of re-typing a number here:\n  "
            . implode("\n  ", $mismatches),
        );
    }

    /**
     * Every task's schema passes {@see TaskOptionSchemaCheck}, the rules the Run Task panel and
     * the script task probe share. A label is held against every task's keys, not only its own.
     */
    public function testEveryTaskPassesTheSchemaCheck(): void
    {
        $check = new TaskOptionSchemaCheck();
        $keys = $this->everyOptionKey();
        $offenders = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            foreach ($check->problems($definition, $keys) as $problem) {
                $offenders[] = $id . ' -> ' . $problem;
            }
        }

        self::assertSame([], $offenders, "These task options break the option rules:\n  " . implode("\n  ", $offenders));
    }

    /** The master section's own fields follow the same field rules. */
    public function testEveryMasterFieldPassesTheFieldCheck(): void
    {
        $check = new TaskOptionSchemaCheck();
        $keys = $this->everyOptionKey();
        $offenders = [];
        foreach (MasterOptions::SCHEMA as $index => $field) {
            foreach ($check->fieldProblems($field, $keys) as $problem) {
                $offenders[] = 'master#' . $index . ' -> ' . $problem;
            }
        }

        self::assertSame([], $offenders, "These master options break the option rules:\n  " . implode("\n  ", $offenders));
    }

    /**
     * The check reads the real schema, which holds the catalog fields, selects, language and
     * extension lists, skipped fields, option keys and checkboxes its rules are about.
     */
    public function testTheSchemaCheckReadsTheRealSchema(): void
    {
        $counts = ['suggest' => 0, 'select' => 0, 'language' => 0, 'extension' => 0, 'skipped' => 0, 'checkbox' => 0];
        foreach ($this->everyField() as $field) {
            $key = Cast::toString($field['key'] ?? '');
            $type = $field['type'] ?? null;
            $counts['suggest'] += array_key_exists('suggest', $field) ? 1 : 0;
            $counts['select'] += $type === 'select' ? 1 : 0;
            $counts['language'] += $type === 'tag-input' && str_contains($key, 'language') ? 1 : 0;
            $counts['extension'] += $type === 'tag-input' && (str_ends_with($key, '_exts') || str_contains($key, 'extensions')) ? 1 : 0;
            $counts['skipped'] += ($field['showInTaskPicker'] ?? true) === false ? 1 : 0;
            $counts['checkbox'] += $type === 'checkbox' ? 1 : 0;
        }

        self::assertGreaterThan(20, $counts['suggest']);
        self::assertGreaterThan(5, $counts['select']);
        self::assertGreaterThan(10, $counts['language']);
        self::assertGreaterThanOrEqual(3, $counts['extension']);
        self::assertGreaterThanOrEqual(2, $counts['skipped']);
        self::assertGreaterThan(50, $counts['checkbox']);
        self::assertGreaterThan(50, count($this->everyOptionKey()));
    }

    /**
     * A Settings toggle that seeds a master checkbox default carries that checkbox's label,
     * so the option has one name on Settings and in the Run Task panel.
     */
    public function testASettingsToggleForAMasterDefaultCarriesTheMasterLabel(): void
    {
        $settingsToMaster = (new ReflectionClassConstant(RunOptions::class, 'MASTER_DEFAULT_SETTINGS'))->getValue();
        self::assertIsArray($settingsToMaster);
        $labels = array_column(MasterOptions::SCHEMA, 'label', 'key');
        $types = array_column(MasterOptions::SCHEMA, 'type', 'key');
        $toggleLabels = [];
        foreach (glob(self::SETTINGS_PARTIALS . '/*/*.php') ?: [] as $view) {
            $toggleLabels = array_replace($toggleLabels, $this->settingsToggleLabels((string) file_get_contents($view)));
        }

        $checked = 0;
        $offenders = [];
        foreach ($settingsToMaster as $settingKey => $masterKey) {
            if (!is_string($masterKey) || ($types[$masterKey] ?? null) !== 'checkbox') {
                continue;
            }
            $checked++;
            $toggleLabel = $toggleLabels[$settingKey] ?? null;
            if ($toggleLabel === null) {
                $offenders[] = $settingKey . ' has no labeled toggle';
            } elseif ($toggleLabel !== $labels[$masterKey]) {
                $offenders[] = $settingKey . ' reads "' . $toggleLabel . '" where the master option reads "' . $labels[$masterKey] . '"';
            }
        }

        self::assertGreaterThanOrEqual(4, $checked, 'The guard found almost no master checkbox settings, so it reads the wrong map.');
        self::assertSame([], $offenders, "These settings name a master option differently:\n  " . implode("\n  ", $offenders));
    }

    /** Keeps modified row classes within the label guard's input. */
    public function testSettingsToggleLabelScannerIncludesRowsWithAdditionalClasses(): void
    {
        foreach (['settings-row', 'settings-row settings-row--align-start', 'extra settings-row'] as $classes) {
            $source = '<div class="' . $classes . '"><strong>Wrong label</strong>'
                . '<?php $toggle(\'tasks.default_skip_processed\', true); ?></div>';

            self::assertSame(['tasks.default_skip_processed' => 'Wrong label'], $this->settingsToggleLabels($source));
        }
        self::assertSame([], $this->settingsToggleLabels('<div class="settings-row-key"><strong>Wrong label</strong>'
            . '<?php $toggle(\'tasks.default_skip_processed\', true); ?></div>'));
    }

    /** @return array<string, string> */
    private function settingsToggleLabels(string $source): array
    {
        $labels = [];
        $rows = preg_split('~class="(?:[^"\s]+\s+)*settings-row(?:\s+[^\"]*)?"~', $source) ?: [];
        foreach (array_slice($rows, 1) as $row) {
            if (preg_match('~<strong(?: id="[^"]*")?>([^<]+)</strong>~', $row, $label) === 1
                && preg_match('~\$toggle\(\'([^\']+)\'~', $row, $key) === 1) {
                $labels[$key[1]] = $label[1];
            }
        }

        return $labels;
    }

    /**
     * Every field of every registered task, then the master fields, keyed by where each sits.
     *
     * @return iterable<string, array<mixed>>
     */
    private function everyField(): iterable
    {
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            foreach ($definition->getOptionsSchema() as $index => $field) {
                if (is_array($field)) {
                    yield $id . '#' . $index => $field;
                }
            }
        }
        foreach (MasterOptions::SCHEMA as $index => $field) {
            yield 'master#' . $index => $field;
        }
    }

    /**
     * Every snake-case option key of every task and of the master section.
     *
     * @return list<string>
     */
    private function everyOptionKey(): array
    {
        $keys = [];
        foreach ($this->everyField() as $field) {
            $key = Cast::toString($field['key'] ?? '');
            if (str_contains($key, '_')) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }
}
