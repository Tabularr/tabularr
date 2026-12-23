<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Exclusions\FileFilter;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Puts a run's options where the run can read them. It is the one place that knows how.
 *
 * There are two channels and both are needed, which is the kind of detail that
 * rots when it is written twice.
 *
 * {@see RunOptions::setScriptDefaults()} applies only the keys
 * {@see \App\Config\Cli\OptionSpecRegistry} knows, which are the master options, and
 * ignores everything else. It also respects `cliOverrides`, so an explicit CLI
 * flag still beats a job option.
 *
 * {@see TaskRunOptions} carries the full merged map and is the only way a task-specific key
 * such as `languages` or `bitrate_threshold_kbps` reaches a task.
 *
 * The two executors, {@see \App\Tasks\Execution\BatchTaskAdapter} for the worker
 * and {@see \App\Tasks\Cli\BatchTaskCliExecutor} for the CLI, each hand-rolled this and had
 * already drifted. The CLI one seeded the task options nowhere at all, so no task-specific
 * option could be set from the command line. One applier serves both front doors.
 */
final class TaskOptionApplier
{
    public function __construct(
        private readonly RunOptions            $runOptions,
        private readonly TaskRunOptions        $taskRunOptions,
        private readonly ExtensionGroupService $extensionGroupService,
    ) {}

    /**
     * Apply a run's options in tier order.
     *
     * The task's attribute defaults are seeded into {@see TaskRunOptions} alongside the
     * per-run values, so `get('languages')` yields the task's declared default rather than
     * depending on each caller passing the same literal again. That is safe by the
     * convention this codebase already follows, where an attribute default is
     * single-sourced from the class constant the read falls back to, and it is what makes
     * tier 3 real rather than implied.
     *
     * @param array<string, mixed> $attributeDefaults The task's `#[Task(defaults: …)]` (tier 3).
     * @param array<string, mixed> $perRunOptions Preset + per-run options: the Run Task
     *                                                panel, a webhook, the API, or CLI
     *                                                `--option` (tiers 4-5).
     * @return Result<null>
     */
    public function apply(array $attributeDefaults, array $perRunOptions): Result
    {
        $attributeDefaults = FinishedOutput::underSetting($attributeDefaults, $this->runOptions->getFinishedOutputSettingValue());
        if ($attributeDefaults !== []) {
            $this->runOptions->setScriptDefaults($attributeDefaults);
        }

        // This runs after the attribute defaults and never before. setScriptDefaults()
        // applies whatever it is handed, so the later call is what makes the higher tier
        // win.
        if ($perRunOptions !== []) {
            $this->runOptions->setScriptDefaults($perRunOptions);
        }

        // This uses array_merge rather than the `+` operator. `+` keeps the left operand's
        // keys, which would let the task's defaults beat the user's explicit choice. initialize() replaces wholesale, so one job cannot leak into the next.
        // An include_extensions token such as `@video` stays unexpanded here. RunOptions gets the
        // expanded list below so FileFilter and the query SQL agree.
        $this->taskRunOptions->initialize(array_merge($attributeDefaults, $perRunOptions));

        $patternFailure = $this->refuseAnUnusableFilterPattern();
        if ($patternFailure !== null) {
            return $patternFailure;
        }

        return $this->expandExtensionListsOnRunOptions();
    }

    /**
     * The value each option of a run takes, as the Run Task panel resolves its fields and a
     * launch stores them. Call it before {@see apply()}, as {@see defaultsInEffect()}.
     *
     * Each master field the task takes reads Settings → Tasks, or the engine baseline, under
     * the task's `#[Task]` default, and the run's own options win over both. A key the
     * process's own command line set keeps that value, because it beats every tier.
     *
     * @param array<string, mixed> $perRunOptions The preset and per-run options (tiers 4-5).
     * @return array<string, mixed>
     */
    public function resolvedOptions(TaskDefinition $definition, array $perRunOptions): array
    {
        $attributeDefaults = [];
        foreach (FinishedOutput::underSetting($definition->getDefaultOptions(), $this->runOptions->getFinishedOutputSettingValue()) as $key => $value) {
            $attributeDefaults[(string) $key] = $value;
        }
        $baseline = MasterOptions::resolveDefaults([], $this->runOptions);

        $resolved = [];
        foreach ($definition->getMasterOptionsSchema() as $field) {
            $key = Cast::toString($field['key'] ?? '');
            if ($key === '' || !array_key_exists($key, $baseline)) {
                continue;
            }
            $resolved[$key] = array_key_exists($key, $attributeDefaults) && !$this->runOptions->hasCliOverride($key)
                ? $attributeDefaults[$key]
                : $baseline[$key];
        }
        foreach ($attributeDefaults as $key => $value) {
            if (!$this->runOptions->hasCliOverride($key)) {
                $resolved[$key] = $value;
            }
        }
        foreach ($perRunOptions as $key => $value) {
            if (!$this->runOptions->hasCliOverride($key)) {
                $resolved[$key] = $value;
            }
        }

        return $resolved;
    }

    /**
     * The default each option had before the run's own options, and which tier gave it.
     * Call it before {@see apply()}, while the run options still hold only the lower tiers.
     *
     * A task default is the task's `#[Task]` value, unless it is a Finished Output less strict
     * than the setting, which then gives the value. A Settings default is what
     * Settings → Tasks, or the engine baseline under it, gave the run. Both can change after
     * the run, so the task monitor keeps this record rather than reading them again later.
     * It covers the keys the run set too, because the Run Task panel sends every field and
     * the monitor tells a changed value from a default by comparing the two. A key the
     * process's own command line set is left out, because no default decided it.
     *
     * @param array<array-key, mixed> $attributeDefaults The task's `#[Task(defaults: …)]`.
     * @return array<string, array{value: mixed, source: RunSettingSource}>
     */
    public function defaultsInEffect(array $attributeDefaults): array
    {
        $record = [];
        foreach (FinishedOutput::underSetting($attributeDefaults, $this->runOptions->getFinishedOutputSettingValue()) as $key => $value) {
            if (!$this->runOptions->hasCliOverride((string) $key)) {
                // A stricter Finished Output setting took the place of the task's own value.
                $source = $value === $attributeDefaults[$key] ? RunSettingSource::Task : RunSettingSource::Settings;
                $record[(string) $key] = ['value' => $value, 'source' => $source];
            }
        }
        foreach (MasterOptions::resolveDefaults([], $this->runOptions) as $key => $value) {
            if (!array_key_exists($key, $attributeDefaults) && !$this->runOptions->hasCliOverride($key)) {
                $record[$key] = ['value' => $value, 'source' => RunSettingSource::Settings];
            }
        }
        return $record;
    }

    /**
     * Refuse a launch whose include or exclude pattern will not compile as the regex it is
     * written as. It returns `null` when all four lists are usable.
     *
     * This is a failure rather than a warning because {@see FileFilter} can only fall back
     * to matching the pattern literally, which is a different filter from the one the user
     * typed. `/media/tv/` read literally never matches a path stored as
     * `/media/tv/Show/ep.mkv` under any normalization the app performs. Running something
     * else without saying so is how the bug hides, as an exclude that excludes nothing and
     * an include that admits nothing, both reporting success. The same question
     * {@see FileFilter::regexError()} answers for the filter is asked here first, where a
     * task run, a preset-driven launch, an API call and a webhook all still have a caller
     * to tell.
     *
     * @return Result<null>|null
     */
    private function refuseAnUnusableFilterPattern(): ?Result
    {
        $lists = [
            FileFilter::OPTION_INCLUDE_PATH => $this->runOptions->getIncludePaths(),
            FileFilter::OPTION_EXCLUDE_PATH => $this->runOptions->getExcludePaths(),
            FileFilter::OPTION_INCLUDE_FILENAME => $this->runOptions->getIncludeFilenames(),
            FileFilter::OPTION_EXCLUDE_FILENAME => $this->runOptions->getExcludeFilenames(),
        ];

        foreach ($lists as $option => $patterns) {
            foreach ($patterns as $pattern) {
                $pattern = Cast::toString($pattern);
                $error = FileFilter::regexError($pattern);
                if ($error !== null) {
                    return Result::invalidArgumentFailure(
                        $option . " '" . $pattern . "' is not a valid regex (" . $error
                        . '); write ' . FileFilter::literalSpellingOf($pattern)
                        . ', or escape the slashes',
                        LogLevel::Warning,
                    );
                }
            }
        }

        return null;
    }

    /**
     * Expand `@group` tokens on the run's include/exclude extension lists.
     *
     * CLI `--include-extensions @video` lands on RunOptions as a cliOverride before this method
     * runs, so expansion must rewrite the run's own list in place rather than live only in
     * the options map. An unknown group fails the launch. A scan may never die on a
     * settings value, but a task the user just typed may.
     *
     * @return Result<null>
     */
    private function expandExtensionListsOnRunOptions(): Result
    {
        $includeResult = $this->expandExtensionList($this->runOptions->getIncludeExtensions(), 'include_extensions');
        if ($includeResult->isFailure()) {
            return $includeResult;
        }
        $this->runOptions->replaceIncludeExtensions($includeResult->getValue());

        $excludeResult = $this->expandExtensionList($this->runOptions->getExcludeExtensions(), 'exclude_extensions');
        if ($excludeResult->isFailure()) {
            return $excludeResult;
        }
        $this->runOptions->replaceExcludeExtensions($excludeResult->getValue());

        return Result::success('Extension lists expanded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string>|array<int|string, mixed> $raw
     * @return Result<list<string>>
     */
    private function expandExtensionList(array $raw, string $field): Result
    {
        $tokens = [];
        $hasGroup = false;
        foreach ($raw as $item) {
            // The dot comes off here, not only on the @group path. Everything downstream
            // works in bare lowercase extensions, including FileFilter, the discovery SQL
            // and ExtensionListParser, and this method used to hand the list straight back
            // untouched whenever it contained no `@group` to expand. So `.mkv` survived as
            // `.mkv`, matched nothing, and a task launched with a dotted include list
            // processed zero files while reporting success. The @group branch was
            // always fine, because ExtensionListParser strips dots itself.
            //
            // It happens server-side because this is the only place every caller passes
            // through: the Run Task panel, a preset, the API, a webhook and CLI
            // `--include-extensions`. The browser-side normalization in task-picker.js is a
            // courtesy on top, showing the user what the launch uses before they launch it.
            $token = ltrim(strtolower(trim(Cast::toString($item))), '.');
            if ($token === '') {
                continue;
            }
            $tokens[] = $token;
            if (str_starts_with($token, '@')) {
                $hasGroup = true;
            }
        }

        if (!$hasGroup) {
            return Result::successWithArray($tokens);
        }

        $unknown = [];
        $expanded = ExtensionListParser::parse(implode(',', $tokens), $this->extensionGroupService->getMergedGroups(), $unknown);
        if ($unknown !== []) {
            return Result::invalidArgumentFailure(
                'Unknown extension group "@' . $unknown[0] . '" in ' . $field
                . '. Check ' . SettingsPath::Scanning->then('Extension Groups') . '.',
                LogLevel::Error,
            );
        }

        return Result::successWithArray($expanded);
    }
}
