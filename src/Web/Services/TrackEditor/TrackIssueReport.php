<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Tasks\TrackEdit\Issues\TrackIssue;

/** Findings and neutral per-track analysis availability for one validated projection. */
final readonly class TrackIssueReport
{
    /**
     * @param list<TrackIssue> $issues
     * @param array<int,list<array{track_key:string,track_order:int,state:string,detail:string,cache_key:string,mercure_url:string}>> $analysis
     */
    public function __construct(public array $issues, public array $analysis = []) {}
}
