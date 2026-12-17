<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A plan-driven processor that writes a planned file only while its size and modified time are
 * what Edit Subtitles read, both before it reads the file and once it holds it, and leaves a file
 * that changed since then as it is.
 *
 * That comparison fails for any write since the person looked at the file, so the run names the
 * plan's files to the file use checks, which leave the two-minute wait for a recently written
 * file to it. A person who saves twice within a minute has the second edit written.
 */
interface ComparesPlannedFilesInterface {}
