<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Deduplicates findings and applies catalog supersession before counting. */
final class TrackIssueCollection
{
    /**
     * @param list<TrackIssue> $issues
     * @return list<TrackIssue>
     */
    public static function normalize(array $issues): array
    {
        $byIdentity = [];
        foreach ($issues as $issue) {
            $previous = $byIdentity[$issue->identity] ?? null;
            if ($previous === null) {
                $byIdentity[$issue->identity] = $issue;
                continue;
            }
            $sources = [];
            foreach ([...$previous->sources, ...$issue->sources] as $source) {
                $sources[$source->producer . ':' . $source->context] = $source;
            }
            $byIdentity[$issue->identity] = new TrackIssue(
                $issue->code,
                $issue->mediaFileId,
                $issue->tracks,
                $issue->message,
                $issue->evidence,
                array_values($sources),
                $issue->confidence,
                array_values(array_unique([...$previous->actions, ...$issue->actions])),
                $issue->discriminator,
                $previous->labels + $issue->labels,
            );
        }
        $strong = [];
        foreach ($byIdentity as $issue) {
            if ($issue->code === TrackIssueCode::ForcedFullDialogue && isset($issue->tracks[0])) {
                $strong[$issue->mediaFileId . ':' . $issue->tracks[0]->identity()] = $issue->identity;
            }
        }
        foreach ($byIdentity as $issue) {
            if ($issue->code !== TrackIssueCode::ForcedCueRatio || !isset($issue->tracks[0])) {
                continue;
            }
            $key = $issue->mediaFileId . ':' . $issue->tracks[0]->identity();
            if (!isset($strong[$key])) {
                continue;
            }
            $replacement = $byIdentity[$strong[$key]];
            $byIdentity[$replacement->identity] = new TrackIssue(
                $replacement->code,
                $replacement->mediaFileId,
                $replacement->tracks,
                $replacement->message,
                new TrackIssueEvidence($replacement->evidence->facts + $issue->evidence->facts, [...$replacement->evidence->references, ...$issue->evidence->references]),
                [...$replacement->sources, ...$issue->sources],
                $replacement->confidence,
                $replacement->actions,
                $replacement->discriminator,
                $replacement->labels + $issue->labels,
            );
        }
        $active = array_values(array_filter($byIdentity, static fn(TrackIssue $issue): bool
            => $issue->code !== TrackIssueCode::ForcedCueRatio || !isset($strong[$issue->mediaFileId . ':' . ($issue->tracks[0]->identity() ?? '')])));
        usort($active, static fn(TrackIssue $a, TrackIssue $b): int
            => [$a->code->severity() === TrackIssueSeverity::Error ? 0 : 1, $a->code->priority(), $a->tracks[0]->order ?? -1, $a->identity]
            <=> [$b->code->severity() === TrackIssueSeverity::Error ? 0 : 1, $b->code->priority(), $b->tracks[0]->order ?? -1, $b->identity]);
        return $active;
    }
}
