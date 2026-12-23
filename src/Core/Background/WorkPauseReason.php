<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Core\Utils\NameMark;

/** Why Tabularr starts no work now, as {@see WorkPause} answers it. */
enum WorkPauseReason
{
    case ProgramReplacement;
    case DatabaseCompaction;

    /** The line of a queued run that waits for this reason. */
    public function queueLine(): string
    {
        return match ($this) {
            self::ProgramReplacement => 'Waiting for the update of Tabularr to finish.',
            self::DatabaseCompaction => NameMark::fromStars('Waiting for *Optimize Databases* to finish.'),
        };
    }

    /** What the background runner logs once while it waits. */
    public function runnerLine(): string
    {
        return match ($this) {
            self::ProgramReplacement => 'A package replaces the program now, so background work waits for the new version to start.',
            self::DatabaseCompaction => NameMark::fromStars('*Optimize Databases* compacts a database now, so background work waits until that has finished.'),
        };
    }
}
