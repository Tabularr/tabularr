<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;

/** Constructs the canonical selection detector from the compiler's collaborators. */
final class TrackSelectionGroupsFactory
{
    public static function create(TrackLanguageNormalizer $languages, TrackRoleDetector $roles): TrackSelectionGroups
    {
        return new TrackSelectionGroups($languages, $roles);
    }
}
