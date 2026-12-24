<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Cli\FinishedOutput;
use App\Core\Utils\NameMark;

/**
 * The names and effects of the three Safety choices, Library Access, Tasks Outside Libraries, and
 * Finished Output.
 *
 * Settings → General and the setup's Safety step both draw them, so the two places say the
 * same words. Each value is the one its setting stores.
 */
final class SafetyChoices
{
    /** @return list<array{value: string, label: string, effect: string}> Library Access, `library_read_only`. */
    public static function libraryAccess(): array
    {
        return [
            ['value' => '1', 'label' => 'Read Only', 'effect' => 'Nothing can change files in your libraries.'],
            ['value' => '0', 'label' => 'Read and Write', 'effect' => 'Tasks and actions can create, change, move, and delete files in your libraries.'],
        ];
    }

    /** @return list<array{value: string, label: string, effect: string}> Tasks Outside Libraries, `tasks_outside_libraries`. */
    public static function tasksOutsideLibraries(): array
    {
        return [
            ['value' => '0', 'label' => 'Refused', 'effect' => 'Tasks run only in your libraries and in work folders you already have.'],
            ['value' => '1', 'label' => 'Allowed', 'effect' => 'A task can also run on a folder outside your libraries.'],
        ];
    }

    /**
     * Finished Output, `tasks.default_finished_output`. Its first choice stores `install`, which Run
     * Task, a preset, and a schedule call Install, because there it says that the files of that run
     * go in place, while here a few tasks make their files wait all the same.
     *
     * @return list<array{value: string, label: string, effect: string}>
     */
    public static function finishedOutput(): array
    {
        return [
            ['value' => FinishedOutput::Install->value, 'label' => 'Automatic', 'effect' => "A new version takes the original's place at once, except from the few tasks that make it wait."],
            ['value' => FinishedOutput::WaitWhenUnsure->value, 'label' => 'Wait When Unsure', 'effect' => NameMark::fromStars('A new version waits in *Staged Files* when the task is unsure of it.')],
            ['value' => FinishedOutput::AlwaysWait->value, 'label' => 'Always Wait', 'effect' => NameMark::fromStars('Every new version waits in *Staged Files* until you accept it. Until then, other tasks that change files skip the original.')],
        ];
    }
}
