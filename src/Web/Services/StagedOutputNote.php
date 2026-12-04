<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\User\Convert\EditTracks;

/**
 * What the sentence beside Apply in Edit Subtitles and Edit Tracks says waits in Staged Files.
 * The sentence shows while the Auto-accept Output setting is off.
 *
 * Neither dialog sends the option or offers a preset that holds it, so the setting decides the
 * run. Edit Tracks changes an MKV's languages, titles, and flags in place and stages nothing.
 */
final readonly class StagedOutputNote
{
    private const string SETTING = 'tasks.default_auto_accept';

    /** The containers whose track edits always write a new video. */
    private const array REWRITTEN_CONTAINERS = ['mp4', 'm4v'];

    public function __construct(
        private Config       $config,
        private TaskRegistry $taskRegistry,
    ) {}

    /** Whether a task's new file waits in Staged Files. */
    public function isOn(): bool
    {
        return !$this->config->settingBool(self::SETTING);
    }

    /**
     * What an Apply of these routes stages: `file` or `video`, or an empty string when it stages
     * nothing. It is `video` when only videos wait.
     *
     * @param list<SubtitleApplyRoute> $routes
     */
    public function noun(SubtitleApplyAction $action, array $routes): string
    {
        $staged = $this->isOn()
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
                && in_array(Cast::toString($entry['container'] ?? ''), self::REWRITTEN_CONTAINERS, true),
        );
    }
}
