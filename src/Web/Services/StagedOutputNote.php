<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\User\Convert\EditTracks;

/**
 * What the sentence beside Apply in Edit Subtitles and Edit Tracks says waits in Staged Files.
 * The sentence shows while the Finished Output setting is Always Wait.
 *
 * Neither dialog sends the option or offers a preset that holds it, so the setting decides the
 * run. Edit Tracks changes an MKV's languages, titles, and flags in place and stages nothing.
 */
final readonly class StagedOutputNote
{
    /** The one container whose labels are changed in place. Any other video gets a new file. */
    private const string EDITED_IN_PLACE = 'mkv';

    public function __construct(
        private Config       $config,
        private TaskRegistry $taskRegistry,
    ) {}

    /** Whether a task's new file waits in Staged Files. */
    public function isOn(): bool
    {
        return FinishedOutput::fromStored($this->config->settingString(FinishedOutput::SETTING)) === FinishedOutput::AlwaysWait;
    }

    /**
     * Whether a run of this task that a dialog launches with no preset and no option of its own
     * keeps its new file in Staged Files: the task stages its output, and its own default or,
     * where it declares none, the Finished Output setting is Always Wait, because a task's
     * declared default comes after the setting in the order run options resolve in. Wait When
     * Unsure holds only the output a task is unsure of, which no dialog knows before the run.
     */
    public function holdsOutputOf(string $taskKey): bool
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition?->stagesOutput() !== true) {
            return false;
        }
        $declared = $definition->getDefaultOptions()[FinishedOutput::OPTION] ?? null;
        $value = FinishedOutput::fromStored($declared ?? $this->config->settingString(FinishedOutput::SETTING));

        return $value === FinishedOutput::AlwaysWait;
    }

    /**
     * What an Apply of these routes stages: `file` or `video`, or an empty string when it stages
     * nothing. It is `video` when only videos wait. An Apply that replaces an output waiting in
     * Staged Files, `$replacesStaged`, stages whatever the setting, because its run is Always Wait.
     *
     * @param list<SubtitleApplyRoute> $routes
     */
    public function noun(SubtitleApplyAction $action, array $routes, bool $replacesStaged = false): string
    {
        $staged = $this->isOn() || $replacesStaged
            ? array_filter($routes, fn(SubtitleApplyRoute $route): bool => $this->stages($action, $route))
            : [];

        return match (true) {
            $staged === [] => '',
            array_all($staged, static fn(SubtitleApplyRoute $route): bool => $route->targetsVideos()) => 'video',
            default => 'file',
        };
    }

    private function stages(SubtitleApplyAction $action, SubtitleApplyRoute $route): bool
    {
        if ($this->taskRegistry->get($route->taskKey)?->stagesOutput() !== true) {
            return false;
        }
        // A label change keeps every track at its place, so an MKV takes it in place.
        if ($action !== SubtitleApplyAction::Name || $route->taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
            return true;
        }

        return array_any(
            Cast::toList($route->plan['entries'] ?? null),
            static fn(mixed $entry): bool => is_array($entry)
                && Cast::toString($entry['container'] ?? '') !== self::EDITED_IN_PLACE,
        );
    }
}
