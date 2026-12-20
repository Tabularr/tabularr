<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;

/** Reads whether the process that wrote a row of an unfinished rename runs. */
final class StoppedWriters
{
    /**
     * The quick probe answers on Linux. Where it cannot tell a process from a later one with the same
     * number, as on a Mac, a program is started to read it, because a row nobody finishes keeps a file
     * under a hidden name.
     */
    public static function presenceOf(ProcessIdentity $writer): ProcessPresence
    {
        $presence = $writer->presence();

        return $presence === ProcessPresence::Unconfirmed ? $writer->presenceBySpawning() : $presence;
    }
}
