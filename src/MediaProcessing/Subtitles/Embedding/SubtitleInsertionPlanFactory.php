<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;

/** Builds the complete output track order for a forced subtitle insertion. */
final class SubtitleInsertionPlanFactory
{
    /** The added track has no source index or UID because the muxer creates it. */
    public function blankForced(ContainerLayout $layout, string $contentPath, string $title, string $language): SubtitleInsertionPlan
    {
        $properties = new TrackProperties($language, $title, false, true, true, false, false, false, false, false);
        $addition = new PlannedTrack(
            new ContainerTrack(-1, TrackKind::Subtitles, '', '', '', new TrackProperties('', '', false, true, false, false, false, false, false, false)),
            $contentPath,
            $properties,
        );
        $tracks = [];
        $inserted = false;
        foreach ($layout->tracks as $track) {
            if (!$inserted && $track->isSubtitle()) {
                $tracks[] = $addition;
                $inserted = true;
            }
            $tracks[] = PlannedTrack::unchanged($track);
        }
        if (!$inserted) {
            $tracks[] = $addition;
        }

        return new SubtitleInsertionPlan($addition, $tracks);
    }
}
