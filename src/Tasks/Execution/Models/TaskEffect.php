<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\NameMark;

/**
 * What a task does to the files and apps it is given, as its label in Run Task names it.
 *
 * {@see TaskDefinition::effect()} works it out from the task's declarations, so no task names
 * its own. The cases run from the riskiest to the safest. See docs/TASK_ENGINE.md "Task labels".
 */
enum TaskEffect: string
{
    case Irreversible = 'irreversible';
    case Renames = 'renames';
    case Modifies = 'modifies';
    case RemovesFiles = 'removes-files';
    case AddsFiles = 'adds-files';
    case ConnectedApps = 'connected-apps';
    case LibraryData = 'library-data';
    case TabularrFiles = 'tabularr-files';
    case ReportOnly = 'report-only';

    /** The label's text, in sentence case. */
    public function label(): string
    {
        return match ($this) {
            self::Irreversible  => 'Irreversible',
            self::Renames       => 'Renames',
            self::Modifies      => 'Modifies',
            self::RemovesFiles  => 'Removes files',
            self::AddsFiles     => 'Adds files',
            self::ConnectedApps => 'Connected apps',
            self::LibraryData   => 'Library data',
            self::TabularrFiles => "Tabularr's files",
            self::ReportOnly    => 'Report only',
        };
    }

    /** The label's tooltip, which leads with what happens to the files. */
    public function description(): string
    {
        return match ($this) {
            self::Irreversible  => 'Changes each file where it stands, keeps no copy of the original, and has no undo.',
            self::Renames       => 'Changes file or folder names and leaves their contents as they are.',
            self::Modifies      => NameMark::fromStars('Changes the files it is given and keeps a way back, the original in the trash, an undo, or a restore in *File History*.'),
            self::RemovesFiles  => 'Deletes files that Tabularr wrote and leaves the videos as they are.',
            self::AddsFiles     => 'Writes new files and leaves the files it reads as they are.',
            self::ConnectedApps => 'Changes Sonarr, Radarr, Lidarr, or a media server, and no file.',
            self::LibraryData   => 'Updates what Tabularr knows of your library, from the files or the connected apps, and changes no file.',
            self::TabularrFiles => "Works on Tabularr's own files, such as its backups, and changes no media file.",
            self::ReportOnly    => 'Reads files and reports on them, and changes nothing.',
        };
    }

    /** Whether the label warns. Only the riskiest effect does. */
    public function warns(): bool
    {
        return $this === self::Irreversible;
    }
}
