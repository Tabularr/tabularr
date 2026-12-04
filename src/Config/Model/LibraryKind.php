<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * What a config.json `libraries` entry is for.
 *
 * A work folder is an entry the app creates for a task run on a folder outside every library.
 * Its files are tracked so the task monitor, reports and restore work, and everything that
 * treats a library as part of the collection leaves it out. The value is stored in config.json
 * as `kind` and projected into `libraries.kind`. See docs/LIBRARY_ACCESS.md "Tasks outside
 * libraries".
 */
enum LibraryKind: string
{
    case Library = 'library';
    case WorkFolder = 'work_folder';

    /** The word a person reads for this kind in an event or a refusal. */
    public function label(): string
    {
        return match ($this) {
            self::Library    => 'library',
            self::WorkFolder => 'work folder',
        };
    }
}
