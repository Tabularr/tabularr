<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Config\SettingsRegistry;

/** Declares the initial heuristic thresholds used by every issue evaluator. */
final class TrackIssuePolicy
{
    public const int MIN_REFERENCE_CUES = SettingsRegistry::TRACK_ISSUE_MIN_REFERENCE_CUES;
    public const int MIN_FORCED_CUES = SettingsRegistry::TRACK_ISSUE_MIN_FORCED_CUES;
    public const float FORCED_RATIO = SettingsRegistry::TRACK_ISSUE_FORCED_RATIO;
    public const float SPARSE_RATIO = SettingsRegistry::TRACK_ISSUE_SPARSE_RATIO;
    public const float FULL_DIALOGUE_COVERAGE = SettingsRegistry::TRACK_ISSUE_FULL_DIALOGUE_COVERAGE;
    public const int TIMING_TOLERANCE_MS = SettingsRegistry::TRACK_ISSUE_TIMING_TOLERANCE_MS;
    public const int VIDEO_TOLERANCE_MS = SettingsRegistry::TRACK_ISSUE_VIDEO_TOLERANCE_MS;
}
