<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;

/**
 * Builds the complete output track order of a mux that adds subtitle tracks. A new track has no
 * source index or UID, because the muxer creates it, so its source is a placeholder at index -1.
 */
final class SubtitleInsertionPlanFactory
{
    /** A blank forced track before the existing subtitle tracks. */
    public function blankForced(ContainerLayout $layout, string $contentPath, string $title, string $language): SubtitleInsertionPlan
    {
        $properties = new TrackProperties($language, $title, false, true, true, false, false, false, false, false);
        $addition = new PlannedTrack(self::placeholder(), $contentPath, $properties);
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

        return new SubtitleInsertionPlan([$addition], $tracks);
    }

    /**
     * Each new track right after the subtitle track it was made from, with that track's language
     * and flags, Default off unless the addition takes it. A source track that gives its Default
     * flag to its new track loses it, and every other track is copied as it was.
     *
     * An addition that names no track, a track that is not a subtitle, or a track whose UID differs
     * from the one expected fails the whole plan, as a rewrite does.
     *
     * @param list<SubtitleTrackAddition> $additions
     * @return Result<SubtitleInsertionPlan>
     */
    public function besideSources(ContainerLayout $layout, array $additions): Result
    {
        /** @var array<int, list<PlannedTrack>> $after */
        $after = [];
        /** @var array<int, true> $givesDefault */
        $givesDefault = [];
        $planned = [];
        foreach ($additions as $addition) {
            $source = $addition->after->resolve($layout);
            $refusal = $source === null ? 'The video has no ' . $addition->after->describe() . '.' : self::refusal($source, $addition, $layout->readWithFfprobe);
            if ($refusal !== null || $source === null) {
                return Result::invalidArgumentFailure((string) $refusal, LogLevel::Error);
            }
            $takesDefault = $addition->takesDefault && ($source->properties->default ?? false);
            $properties = new TrackProperties(
                $source->properties->language,
                $addition->name,
                $takesDefault,
                true,
                $source->properties->forced,
                $source->properties->hearingImpaired,
                $source->properties->visualImpaired,
                $source->properties->textDescriptions,
                $source->properties->original,
                $source->properties->commentary,
            );
            $new = new PlannedTrack(self::placeholder(), $addition->contentPath, $properties);
            $after[$source->index][] = $new;
            $planned[] = $new;
            if ($takesDefault) {
                $givesDefault[$source->index] = true;
            }
        }

        $tracks = [];
        foreach ($layout->tracks as $track) {
            $tracks[] = isset($givesDefault[$track->index])
                ? new PlannedTrack($track, null, (new TrackProperties(default: false))->over($track->properties))
                : PlannedTrack::unchanged($track);
            foreach ($after[$track->index] ?? [] as $new) {
                $tracks[] = $new;
            }
        }

        return Result::successWithObject(new SubtitleInsertionPlan($planned, $tracks));
    }

    /**
     * Why a track cannot have a track added beside it, or null when it can. ffprobe reads no UID, so
     * a track of a layout it read is checked by its index and the file's fingerprint alone.
     */
    private static function refusal(ContainerTrack $source, SubtitleTrackAddition $addition, bool $readWithFfprobe): ?string
    {
        if (!$source->isSubtitle()) {
            return ucfirst($addition->after->describe()) . ' is not a subtitle track: ' . $source->describe() . '.';
        }
        if ($addition->after->expectedUid !== '' && !$readWithFfprobe && $addition->after->expectedUid !== $source->uid) {
            return ucfirst($addition->after->describe()) . ' has UID ' . $source->uid . ', and the new track was made for UID ' . $addition->after->expectedUid . '.';
        }

        return null;
    }

    /** The source of a new track, which the muxer creates. */
    private static function placeholder(): ContainerTrack
    {
        return new ContainerTrack(-1, TrackKind::Subtitles, '', '', '', new TrackProperties('', '', false, true, false, false, false, false, false, false));
    }
}
