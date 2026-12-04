<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Why a start stopped before opening a database, from {@see DatabaseStartupCheck}.
 *
 * `offersChoices` is true when moving the file aside loses nothing readable, so the recovery
 * page may offer a restore and a new database. A file that exists but cannot be opened offers
 * neither, because the cause is usually a permission or a mount and the file may be fine. Nor
 * does a new one that could not be built, because there is nothing to move aside.
 */
final readonly class DatabaseUnavailable
{
    public function __construct(
        public DatabaseFileInspection $inspection,
        public bool                   $offersChoices,
    ) {}

    /**
     * One paragraph for the log and a CLI refusal: what was found and what to do.
     *
     * With `$namesFiles` false it leaves out the database's path and SQLite's own words, which
     * name folders on the computer Tabularr runs on, for a reader who may not see them.
     */
    public function message(bool $namesFiles = true): string
    {
        $found = $namesFiles ? $this->inspection->summary() : $this->inspection->state->describe() . '.';
        if ($this->inspection->state === DatabaseFileState::DiskFull || $this->inspection->state === DatabaseFileState::NotBuilt) {
            return 'Tabularr could not start. ' . $found . ' '
                . ($this->inspection->state === DatabaseFileState::DiskFull ? 'Free some space there' : 'Fix the cause')
                . ', and Tabularr tries again at its next start or page load.';
        }
        $advice = $this->offersChoices
            ? 'Open Tabularr in a browser to restore a backup or start a new database, or run bin/restore-backup.php.'
            : 'Check that the file and its folder exist and that the account running Tabularr can read and write them, then start Tabularr again.';

        return 'Tabularr stopped before opening its database. ' . $found . ' ' . $advice;
    }
}
