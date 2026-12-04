<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;

/** Constructs the per-file {@see TrackCompileContext} a version 2 compile reads. */
final class TrackCompileContextFactory
{
    public static function create(
        TrackLanguageNormalizer $normalizer,
        TrackRoleDetector $detector,
        ?string $originalLanguage,
        string $container,
    ): TrackCompileContext {
        return new TrackCompileContext($normalizer, $detector, $originalLanguage, $container);
    }
}
