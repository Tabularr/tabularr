<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;

/**
 * The labels beside a task's name in Run Task, as text, a badge tone and a tooltip.
 *
 * The effect comes first, then Removes Tracks or Replaces Tracks, Removes Files, Lossy, Experimental, Deprecated, Script, and
 * Detailed MediaInfo where they apply, then the name of each connected service the task works through, with a dot in that service's
 * color. The browser draws the list as it comes and words none of it. See docs/TASK_ENGINE.md "Task labels".
 */
final class TaskLabels
{
    public const string LOSSY = 'Lossy';

    public const string LOSSY_TITLE = 'Re-encodes audio or video, which can lower its quality.';

    /** The label of a task whose run can leave a video without some of the tracks it had. */
    public const string REMOVES_TRACKS = 'Removes Tracks';

    public const string REMOVES_TRACKS_TITLE = 'Removes tracks from the video and keeps the original video in the trash.';

    /** The label of a task whose run puts new tracks or files in the place of the tracks it takes out. */
    public const string REPLACES_TRACKS = 'Replaces Tracks';

    /** The label of a task whose run can take files out of the library with nothing in their place under their names. */
    public const string REMOVES_FILES = 'Removes Files';

    /** The tooltip of a script task that says nothing more about the files it takes out. A built-in task declares its own. */
    public const string REMOVES_FILES_TITLE = 'Can remove files or folders from the library.';

    public const string EXPERIMENTAL = 'Experimental';

    /** The label of a task that still runs but that a person should not start using. */
    public const string DEPRECATED = 'Deprecated';

    /**
     * The label of a task that waits for a file's Detailed MediaInfo before it acts on the file. Its
     * tooltip comes from the task's own class, through the interface the class implements.
     */
    public const string DETAILED_MEDIAINFO = 'Detailed MediaInfo';

    /**
     * @param list<array{type: string, label: string}> $connections The connected services the task works through.
     * @return list<array{text: string, tone: string, title: string, color?: string}>
     */
    public static function of(TaskDefinition $definition, array $connections = []): array
    {
        $labels = [];
        $effect = $definition->effect();
        if ($effect !== null) {
            $labels[] = self::label($effect->label(), self::toneOf($effect), $effect->description());
        }
        // Each sits beside the effect in the danger tone, because what it names cannot be read
        // from the effect alone and is the riskiest thing a run does.
        $replacement = $definition->tracksReplacedWith();
        if ($replacement !== null) {
            $labels[] = self::label(self::REPLACES_TRACKS, BadgeTone::Danger, $replacement->description());
        } elseif ($definition->removesTracks()) {
            $labels[] = self::label(self::REMOVES_TRACKS, BadgeTone::Danger, self::REMOVES_TRACKS_TITLE);
        }
        if ($definition->takesFilesOut()) {
            $title = $definition->removesFilesTitle();
            $labels[] = self::label(self::REMOVES_FILES, BadgeTone::Danger, $title !== '' ? $title : self::REMOVES_FILES_TITLE);
        }
        if ($definition->isLossy()) {
            $labels[] = self::label(self::LOSSY, BadgeTone::Warning, self::LOSSY_TITLE);
        }
        if ($definition->experimentalReason() !== '') {
            $labels[] = self::label(self::EXPERIMENTAL, BadgeTone::Warning, $definition->experimentalReason());
        }
        if ($definition->deprecatedReason() !== '') {
            $labels[] = self::label(self::DEPRECATED, BadgeTone::Warning, $definition->deprecatedReason());
        }
        if ($definition->isScript()) {
            $labels[] = self::label(ScriptTaskBadge::TEXT, BadgeTone::Muted, ScriptTaskBadge::TITLE);
        }
        $className = $definition->getClassName();
        if (is_subclass_of($className, UsesDetailedMediaInfoInterface::class)) {
            // It informs and warns of nothing, so it recedes as the Script label does.
            $labels[] = self::label(self::DETAILED_MEDIAINFO, BadgeTone::Muted, $className::detailedMediaInfoLabelTitle());
        }
        foreach ($connections as $connection) {
            $labels[] = self::label($connection['label'], BadgeTone::Neutral, 'Works through your ' . $connection['label'] . ' connection.')
                + ['color' => $connection['type']];
        }

        return $labels;
    }

    /**
     * A warning stands out in the danger tone, as Removes Tracks and Removes Files do, so no label
     * looks riskier than it. Report only recedes, and every other effect reads plainly.
     */
    private static function toneOf(TaskEffect $effect): BadgeTone
    {
        return match (true) {
            $effect->warns()                      => BadgeTone::Danger,
            $effect === TaskEffect::ReportOnly    => BadgeTone::Muted,
            default                               => BadgeTone::Neutral,
        };
    }

    /** @return array{text: string, tone: string, title: string} */
    private static function label(string $text, BadgeTone $tone, string $title): array
    {
        return ['text' => $text, 'tone' => $tone->value, 'title' => $title];
    }
}
