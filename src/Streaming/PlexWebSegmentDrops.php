<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Predicts which segments of an HEVC Plex stream a Chromium browser drops.
 *
 * Plex Web direct streams the video as fragmented MP4 segments, one per keyframe, and
 * Chromium parses each appended segment in 128 KiB pieces. When a piece ends inside the
 * frame after an open GOP keyframe, and the keyframe has the same time as the first frame
 * shown, Chromium keeps none of the segment and raises no error. The byte layout and the
 * times below are the ones Plex Media Server wrote on 2026-11-04.
 */
final class PlexWebSegmentDrops
{
    /** The size of the pieces Chromium parses an appended segment in. */
    public const int CHROMIUM_PARSE_CHUNK_BYTES = 131072;

    /** Plex cuts its k-th segment at the first keyframe at or after k times this many seconds. */
    public const float SEGMENT_SECONDS = 5.0;

    /** The ftyp, styp and sidx boxes of every segment. */
    private const int FIXED_BOX_BYTES = 28 + 24 + 52;

    /** The moov box without its hvcC payload and its colr box. */
    private const int MOOV_BYTES_WITHOUT_CODEC_PRIVATE = 741;

    /** The colr box Plex writes when the track names its primaries, transfer and matrix. */
    private const int COLR_BYTES = 19;

    /** The moof box before its per-sample entries, with the first sample's flags. */
    private const int MOOF_FIXED_BYTES = 104;

    /** The first sample's flags, which a segment holding a second keyframe gives every entry instead. */
    private const int FIRST_SAMPLE_FLAGS_BYTES = 4;

    private const int MDAT_HEADER_BYTES = 8;

    /** The size and composition offset each sample's trun entry carries. */
    private const int SAMPLE_ENTRY_BYTES = 8;

    /** The duration a sample's trun entry adds when frame durations differ. */
    private const int SAMPLE_DURATION_BYTES = 4;

    /** The flags a sample's trun entry adds when the segment holds a second keyframe. */
    private const int SAMPLE_FLAGS_BYTES = 4;

    /** Plex states every time in whole milliseconds. */
    private const int PLEX_TIME_UNIT_NS = 1000000;

    /** The spans frame rates count frames in: one second, and 1.001 seconds for NTSC rates. */
    private const array FRAME_RATE_SPANS_NS = [1000000000, 1001000000];

    /**
     * Returns the stretches a Chromium browser drops, ascending, or an empty list.
     *
     * The frames list every keyframe of the video track in decode order. A frame rate the
     * index does not state gives an empty list.
     *
     * @return list<PlexWebSkip>
     */
    public function skips(MatroskaVideoIndex $index, MatroskaKeyframeList $frames): array
    {
        $frameNs = $index->defaultDurationNs;
        if ($frameNs === null || $frameNs <= 0) {
            return [];
        }
        $frameSeconds = $frameNs / 1e9;
        // Matroska timestamps are whole ticks, so a frame that is not a whole number of
        // ticks long gives frames of uneven length, and each trun entry then names its own.
        $entryBytes = self::SAMPLE_ENTRY_BYTES + ($frameNs % $index->timestampScale === 0 ? 0 : self::SAMPLE_DURATION_BYTES);
        $headerBytes = self::FIXED_BOX_BYTES + self::MOOV_BYTES_WITHOUT_CODEC_PRIVATE + $index->codecPrivateBytes
            + ($index->colorDescribed ? self::COLR_BYTES : 0);

        $starts = self::segmentStarts($index, $frames);
        $skips = [];
        for ($i = 1, $last = count($starts) - 1; $i < $last; $i++) {
            $frame = $frames->at($starts[$i]);
            $next = $frames->at($starts[$i + 1]);
            $start = $index->seconds($frame->earliestTicks);
            $end = $index->seconds($next->earliestTicks);
            if ($frame->leadingFrames === 0 || $frame->nextFrameBytes === 0 || !self::keyframeTakesTheFirstFrameTime($index, $frame, $frameNs)) {
                continue;
            }
            $samples = (int) round(($end - $start) / $frameSeconds);
            $holdsSecondKeyframe = $starts[$i + 1] - $starts[$i] > 1;
            $moofBytes = $holdsSecondKeyframe
                ? self::MOOF_FIXED_BYTES - self::FIRST_SAMPLE_FLAGS_BYTES + ($entryBytes + self::SAMPLE_FLAGS_BYTES) * $samples
                : self::MOOF_FIXED_BYTES + $entryBytes * $samples;
            $secondFrameStart = $headerBytes + $moofBytes + self::MDAT_HEADER_BYTES + $frame->bytes;
            if (self::crossesChunkBoundary($secondFrameStart, $secondFrameStart + $frame->nextFrameBytes)) {
                $skips[] = new PlexWebSkip($start, $end);
            }
        }

        return $skips;
    }

    /**
     * The positions in the frames list of the keyframes Plex starts a segment at.
     *
     * The first segment starts at the first keyframe. When keyframes sit more than the
     * schedule apart, the schedule falls behind and every keyframe starts a segment.
     *
     * @return list<int>
     */
    private static function segmentStarts(MatroskaVideoIndex $index, MatroskaKeyframeList $frames): array
    {
        $count = count($frames);
        if ($count === 0) {
            return [];
        }
        $first = $index->seconds($frames->ticks(0));
        $starts = [0];
        for ($position = 1; $position < $count; $position++) {
            if ($index->seconds($frames->ticks($position)) - $first >= self::SEGMENT_SECONDS * count($starts)) {
                $starts[] = $position;
            }
        }

        return $starts;
    }

    /**
     * Whether Plex gives the keyframe the time of the first frame its segment shows.
     *
     * Plex times the keyframe one frame after the frame shown before the segment, with the
     * frame rounded down to the millisecond, while the file rounds each frame time to the
     * nearest tick. The frame rate's grid gives the time of the frame shown before. A first
     * frame off that grid counts as agreeing, which keeps the prediction on the safe side.
     */
    private static function keyframeTakesTheFirstFrameTime(MatroskaVideoIndex $index, MatroskaKeyframeFrame $frame, int $frameNs): bool
    {
        [$spanNs, $framesPerSpan] = self::frameRate($frameNs);
        $scale = $index->timestampScale;
        $earliestNs = $frame->earliestTicks * $scale;
        $frameNumber = (int) round($earliestNs * $framesPerSpan / $spanNs);
        if (2 * abs(intdiv($frameNumber * $spanNs, $framesPerSpan) - $earliestNs) > $scale) {
            return true;
        }
        $previousNs = (int) round(($frameNumber - 1) * $spanNs / $framesPerSpan / $scale) * $scale;
        $plexFrameNs = intdiv($spanNs, $framesPerSpan * self::PLEX_TIME_UNIT_NS) * self::PLEX_TIME_UNIT_NS;

        return $previousNs + $plexFrameNs === $earliestNs;
    }

    /**
     * The frame rate as a span in nanoseconds and the whole frames it holds.
     *
     * Matroska states the frame duration in whole nanoseconds, so 29.97 fps arrives as
     * 33366666 and its frame times drift from the exact grid without this ratio.
     *
     * @return array{int, int}
     */
    private static function frameRate(int $frameNs): array
    {
        foreach (self::FRAME_RATE_SPANS_NS as $spanNs) {
            $frames = (int) round($spanNs / $frameNs);
            if ($frames > 0 && abs($spanNs - $frames * $frameNs) < $frames) {
                return [$spanNs, $frames];
            }
        }

        return [$frameNs, 1];
    }

    /** Whether a parse chunk boundary falls inside the byte range from start to before end. */
    private static function crossesChunkBoundary(int $start, int $end): bool
    {
        $boundary = intdiv($start + self::CHROMIUM_PARSE_CHUNK_BYTES - 1, self::CHROMIUM_PARSE_CHUNK_BYTES) * self::CHROMIUM_PARSE_CHUNK_BYTES;

        return $boundary < $end;
    }
}
