<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCollection;
use App\Tasks\TrackEdit\Issues\TrackIssueRef;
use App\Tasks\TrackEdit\Issues\TrackIssueSource;

/** Exposes the issue contract to shared views and browser reconciliation. */
final class TrackIssuePresenter
{
    /**
     * @param list<TrackIssue> $issues
     * @return list<array<string,mixed>>
     */
    public static function payload(array $issues): array
    {
        return array_map(static fn(TrackIssue $issue): array => [
            'code' => $issue->code->value,
            'identity' => $issue->identity,
            'severity' => $issue->code->severity()->value,
            'blocking' => $issue->code->blocking()->value,
            'scope' => $issue->scope()->value,
            'media_file_id' => $issue->mediaFileId,
            'track_refs' => array_map(static fn(TrackIssueRef $ref): array => $ref->toArray(), $issue->tracks),
            'track_labels' => $issue->labels,
            'title' => $issue->code->title(),
            'message' => $issue->message,
            'evidence' => $issue->evidence->toArray(),
            'sources' => array_map(static fn(TrackIssueSource $source): array => $source->toArray(), $issue->sources),
            'confidence' => $issue->confidence->value,
            'actions' => $issue->actions,
            'evidence_fingerprint' => $issue->evidenceFingerprint,
            'priority' => $issue->code->priority(),
        ], TrackIssueCollection::normalize($issues));
    }
}
