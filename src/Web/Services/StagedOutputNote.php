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

/**
 * The note beside Apply in Edit Subtitles and Edit Tracks: what waits in Staged Files, and what is
 * written at once all the same. It shows while the Finished Output setting is Always Wait.
 *
 * Neither dialog sends the option or offers a preset that holds it, so the setting decides the
 * run. Edit Tracks changes an MKV's languages, titles, and flags in place and stages nothing, which
 * a person who chose Always Wait has to know before the edit is written. {@see html()} writes the
 * sentences of both dialogs, and Edit Tracks draws every form of them, of which
 * `app/track-editor-modified` shows the ones that fit the edits as they change.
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
     * The note's sentences, whose names carry their marks. One kind of file alone needs no count, so
     * `$waits` and `$atOnce` show only when both are given.
     *
     * @param string $noun What waits, `file` or `video`, or an empty string when nothing does.
     * @param int $waits How many of them wait.
     * @param int $atOnce How many MKVs are edited where they stand.
     * @param bool $replaces Whether the run replaces an output waiting in Staged Files.
     */
    public static function text(string $noun, int $waits = 0, int $atOnce = 0, bool $replaces = false): string
    {
        return implode('', array_map(
            static fn(array $part): string => match ($part['count']) {
                'waits'   => CountFormatter::format($waits),
                'at-once' => CountFormatter::format($atOnce),
                default   => '',
            } . $part['text'],
            self::parts($noun, $waits, $atOnce, $replaces),
        ));
    }

    /**
     * The sentences of {@see text()} with each number apart from the words after it.
     *
     * @return list<array{count: 'waits'|'at-once'|'', text: string}>
     */
    private static function parts(string $noun, int $waits, int $atOnce, bool $replaces): array
    {
        if ($replaces) {
            return [['count' => '', 'text' => sprintf('The new %s takes the place of the output waiting in %s.', $noun, NameMark::fromStars('*Staged Files*'))]];
        }
        $because = NameMark::fromStars(' in *Staged Files*, because *Finished Output* is *Always Wait*.');
        if ($noun !== '' && $waits > 0 && $atOnce > 0) {
            return [
                ['count' => 'waits', 'text' => ' new ' . ($waits === 1 ? $noun . ' waits' : $noun . 's wait') . $because . ' '],
                ['count' => 'at-once', 'text' => ($atOnce === 1 ? ' MKV gets' : ' MKV files get') . ' only new titles, languages, or flags, which are written into the '
                    . CountFormatter::noun($atOnce, 'file', 'files') . ' right away. ' . FinishedOutput::UNDO_AT_ONCE],
            ];
        }
        $sentences = $noun === '' ? [] : ['Each new ' . $noun . ' waits' . $because];
        if ($atOnce > 0) {
            array_push($sentences, FinishedOutput::WRITTEN_AT_ONCE, FinishedOutput::UNDO_AT_ONCE);
        }

        return [['count' => '', 'text' => implode(' ', $sentences)]];
    }

    /**
     * Every form the note of Edit Tracks can take, by the name `app/track-editor-modified` picks it
     * by. The page draws each `count` as an element of its own, whose number the script writes, with
     * a form for one file and for several.
     *
     * @return array<string, list<array{count: 'waits'|'at-once'|'', text: string}>>
     */
    public static function forms(bool $replaces): array
    {
        if ($replaces) {
            return ['waits' => self::parts('video', 0, 0, true)];
        }
        $forms = ['waits' => self::parts('video', 0, 0, false), 'at-once' => self::parts('', 0, 1, false)];
        foreach (['one' => 1, 'many' => 2] as $waitsForm => $waits) {
            foreach (['one' => 1, 'many' => 2] as $atOnceForm => $atOnce) {
                $forms['waits-' . $waitsForm . '-at-once-' . $atOnceForm] = self::parts('video', $waits, $atOnce, false);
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
