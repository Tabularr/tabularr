<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/** Why {@see FaintCutDetector} could not search a window, where the file's row says more than that it failed. */
enum FaintSearchFailure
{
    /** The FFmpeg that Tabularr runs has no `scdet` filter, which FFmpeg has from version 4.3 on. */
    case NoSceneFilter;
}
