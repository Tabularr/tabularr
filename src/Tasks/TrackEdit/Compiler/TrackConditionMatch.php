<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

/**
 * Tri-state condition evaluation result.
 */
enum TrackConditionMatch: string
{
    case Match = 'match';
    case NoMatch = 'no_match';
    case Unknown = 'unknown';
}
