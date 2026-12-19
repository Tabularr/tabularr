<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

/**
 * The video {@see EmbeddedTrackRewriter::addBeside()} wrote and where each new subtitle track
 * stands in it, in the order the tracks were asked for, which
 * {@see SubtitleInsertionPlan::placements()} reads.
 */
final readonly class AddedSubtitleTracks
{
    /** @param list<array{ordinal: int, sourceOrdinal: int}> $placements */
    public function __construct(public string $path, public array $placements) {}
}
