<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;

/** Constructs immutable file snapshots after adapter normalization. */
final class TrackFileSnapshotFactory
{
    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<TrackCompilationWarning> $warnings
     */
    public static function create(
        int $mediaFileId,
        string $path,
        string $container,
        string $originalLanguage,
        array $tracks,
        array $warnings,
    ): TrackFileSnapshot {
        return new TrackFileSnapshot(
            mediaFileId: $mediaFileId,
            path: $path,
            container: $container,
            originalLanguage: $originalLanguage,
            tracks: $tracks,
            warnings: $warnings,
        );
    }
}
