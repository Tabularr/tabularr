<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The names and effects of the two Safety choices, Library Access and Tasks Outside Libraries.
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
}
