<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * Constructs compiler projections from immutable snapshots.
 */
final class TrackCompiledStreamFactory
{
    public static function fromSnapshot(TrackSnapshot $source): TrackCompiledStream
    {
        return new TrackCompiledStream($source);
    }
}
