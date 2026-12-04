<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

/**
 * Compiler output for one or more files, including explainability metadata.
 *
 * A skipped preview stands for a file the launch leaves out of the plan. Its tracks are the
 * source tracks unchanged, and `skipReason` says why.
 */
final readonly class TrackCompilationPreview
{
    /**
     * @param list<TrackCompiledStream> $tracks
     * @param list<TrackCompilationWarning> $warnings
     * @param array<string, string> $provenance
     * @param array<string, int> $matchCounts
     * @param list<TrackCompilationNote> $notes
     * @param list<string> $presetLabels
     */
    public function __construct(
        public int $mediaFileId,
        public string $path,
        public string $container,
        public array $tracks,
        public array $warnings = [],
        public array $provenance = [],
        public array $matchCounts = [],
        public array $notes = [],
        public bool $skipped = false,
        public string $skipReason = '',
        public array $presetLabels = [],
    ) {}

    /** @return list<TrackCompiledStream> */
    public function keptTracks(): array
    {
        return array_values(array_filter($this->tracks, static fn(TrackCompiledStream $track): bool => !$track->removed));
    }

    public function toEntry(): \App\Tasks\Plans\TrackEditEntry
    {
        return TrackCompiledPlanFactory::entry($this);
    }
}
