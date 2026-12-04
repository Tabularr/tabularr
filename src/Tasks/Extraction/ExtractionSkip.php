<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

/**
 * Why {@see TrackExtractionProcessor} leaves a file without extracting from it.
 *
 * The processor answers with a case, and {@see AbstractTrackExtractionTask} words it as a
 * reason both extraction tasks declare, so their manual pages list it.
 */
enum ExtractionSkip
{
    case NoMediaInfo;
    case NoStreams;
    case TracksDiffer;
    case AlreadyExtracted;
    case TakenInRun;
}
