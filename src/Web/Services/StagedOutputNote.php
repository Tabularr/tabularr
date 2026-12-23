<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Presenters\OptionName;

/**
 * The note beside Apply in Edit Subtitles and Edit Tracks: what waits in Staged Files, and what is
 * written at once all the same. It shows while the Finished Output setting is Always Wait.
 *
 * Neither dialog sends the option or offers a preset that holds it, so the setting decides the
 * run. Edit Tracks changes an MKV's languages, titles, and flags in place and stages nothing, which
 * a person who chose Always Wait has to know before the edit is written. {@see html()} writes the
 * sentences of both dialogs, and Edit Tracks draws every form of them, of which
 * `app/track-editor-staged-note` shows the ones that fit the edits as they change.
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
     * keeps its new file in Staged Files: the task stages its output, and the stricter of its own
     * default and the Finished Output setting is Always Wait. Wait When Unsure holds only the output
     * a task is unsure of, which no dialog knows before the run.
     */
    public function holdsOutputOf(string $taskKey): bool
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition?->stagesOutput() !== true) {
            return false;
        }

        return FinishedOutput::defaultOf($definition->getDefaultOptions(), $this->config->settingString(FinishedOutput::SETTING)) === FinishedOutput::AlwaysWait;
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

    /**
     * How many videos of a Label change wait in Staged Files, and how many are MKVs whose labels are
     * written into the file at once. Both are 0 while the setting is not Always Wait, for any other
     * action, and for an Apply that replaces a waiting output, whose run is Always Wait for that file.
     *
     * @param list<SubtitleApplyRoute> $routes
     * @return array{waits: int, atOnce: int}
     */
    public function labelCounts(SubtitleApplyAction $action, array $routes, bool $replacesStaged = false): array
    {
        $counts = ['waits' => 0, 'atOnce' => 0];
        if ($action !== SubtitleApplyAction::Name || $replacesStaged || !$this->isOn()) {
            return $counts;
        }
        foreach ($routes as $route) {
            if ($route->taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
                continue;
            }
            foreach (Cast::toList($route->plan['entries'] ?? null) as $entry) {
                $inPlace = is_array($entry) && Cast::toString($entry['container'] ?? '') === self::EDITED_IN_PLACE;
                $counts[$inPlace ? 'atOnce' : 'waits']++;
            }
        }

        return $counts;
    }

    /**
     * The note's sentences as HTML. One kind of file alone needs no count, so `$waits` and `$atOnce`
     * show only when both are given.
     *
     * @param string $noun What waits, `file` or `video`, or an empty string when nothing does.
     * @param int $waits How many of them wait.
     * @param int $atOnce How many MKVs are edited where they stand.
     * @param bool $replaces Whether the run replaces an output waiting in Staged Files.
     */
    public static function html(string $noun, int $waits = 0, int $atOnce = 0, bool $replaces = false): string
    {
        if ($replaces) {
            return OptionName::marked(sprintf('The new %s takes the place of the output waiting in %s.', $noun, NameMark::fromStars('*Staged Files*')));
        }
        $counted = $noun !== '' && $waits > 0 && $atOnce > 0;
        $because = NameMark::fromStars(' in *Staged Files*, because *Finished Output* is *Always Wait*.');
        $sentences = match (true) {
            $noun === '' => [],
            $counted => [CountFormatter::withNoun($waits, 'new ' . $noun . ' waits', 'new ' . $noun . 's wait') . $because],
            default => ['Each new ' . $noun . ' waits' . $because],
        };
        if ($atOnce > 0) {
            $sentences[] = $counted
                ? CountFormatter::withNoun($atOnce, 'MKV gets', 'MKV files get') . ' only new titles, languages, or flags, which are written into the ' . CountFormatter::noun($atOnce, 'file', 'files') . ' right away.'
                : FinishedOutput::WRITTEN_AT_ONCE;
            $sentences[] = FinishedOutput::UNDO_AT_ONCE;
        }

        return OptionName::marked(implode(' ', $sentences));
    }

    /**
     * Every form the note of Edit Tracks can take, by the name `app/track-editor-staged-note` picks
     * it by. The forms with counts hold each number in a `data-staged-waits` or
     * `data-staged-at-once` element, which the script writes, with a form for one and for several.
     *
     * @return array<string, string>
     */
    public static function forms(bool $replaces): array
    {
        if ($replaces) {
            return ['waits' => self::html('video', replaces: true)];
        }
        $forms = ['waits' => self::html('video'), 'at-once' => self::html('', atOnce: 1)];
        foreach (['one' => 1, 'many' => 2] as $waitsForm => $waits) {
            foreach (['one' => 1, 'many' => 2] as $atOnceForm => $atOnce) {
                $forms['waits-' . $waitsForm . '-at-once-' . $atOnceForm] = strtr(self::html('video', $waits, $atOnce), [
                    $waits . ' new video' => '<span data-staged-waits>' . $waits . '</span> new video',
                    $atOnce . ' MKV'      => '<span data-staged-at-once>' . $atOnce . '</span> MKV',
                ]);
            }
        }

        return $forms;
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
