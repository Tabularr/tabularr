<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Defines an issue classification independently of presentation. */
enum TrackIssueConfidence: string
{
    case Factual = 'factual';
    case Heuristic = 'heuristic';
}
