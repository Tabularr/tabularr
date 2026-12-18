<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Streaming\SourceFacts;

/**
 * Takes the start of a file's clock off the lengths that count from 0 of that clock, so a file
 * whose clock starts far from 0 keeps the length it plays for.
 *
 * Every player shows a file's time from 0, as {@see SourceFacts} says. An MKV cut out of a longer
 * recording by ffmpeg starts at 10 minutes and holds 9 minutes 35 seconds of film, and MediaInfo
 * gives its length as 19:35, because ffmpeg writes the end of the film on the file's own clock as
 * the file's length, and the length of each subtitle track the same way. MediaInfo reads the
 * length of each video and audio track from the file's blocks, so those say 9:35 and give each
 * track's start as its delay. mkvmerge writes the length of the same film as 9:35, so a length
 * counts from 0 only when it holds the start and the longest video or audio track after it.
 *
 * The start is the earliest delay of the video and audio tracks, as the player's rule reads it,
 * and it counts at {@see SourceFacts::FAR_SECONDS} or later. A length counts from 0 when it is at
 * least the start and the longest of those tracks less {@see SPAN_MARGIN_SECONDS}, which is half
 * of that line. A length that already counts from the start meets that only when a subtitle track
 * runs on past the last picture and sound by the start less that margin or more. A file whose
 * tracks give no delay, or no length, keeps what MediaInfo gave.
 *
 * MediaInfo gives an MP4 whose edit list starts late, as one that holds 2 minutes of film from 10
 * minutes on, no delay at all, and 12:00 as its length and as each of its tracks' lengths. It gives
 * the start and each track's own length only as the track's source delay, in milliseconds, and its
 * source length, so a track with no delay takes those first, and the rule above then reads the file
 * as it reads the MKV. Such a video track also takes the frames of its own length at its frame rate,
 * because MediaInfo counts its frames from 0 of the clock, and the file takes that count where it
 * held the video's old one.
 */
final class LateClockLength
{
    /** How far below the start and the longest track a length that counts from 0 may come. */
    public const float SPAN_MARGIN_SECONDS = SourceFacts::FAR_SECONDS / 2;

    /** Takes the start off the file's length and its subtitle tracks' lengths when they count from 0 of its clock. */
    public static function apply(MediaInfoRecordBuilder $record): void
    {
        $firstVideo = $record->videoTracks === [] ? null : $record->videoTracks[array_key_first($record->videoTracks)];
        $record->setVideoTracks(array_map(static function (MediaInfoVideo $track): MediaInfoVideo {
            $times = self::sourceTimes($track);
            if ($times === null) {
                return $track;
            }
            $timed = $track->withSourceTimes(...$times);
            $frames = self::framesOfOwnLength($track);

            return $frames === null ? $timed : $timed->withFrameCount($frames);
        }, $record->videoTracks));
        // MediaInfo gives a file the frame count of its first video track, so the file keeps the count
        // that track now holds where it held the track's old one.
        $video = $record->videoTracks === [] ? null : $record->videoTracks[array_key_first($record->videoTracks)];
        if ($record->general !== null && $firstVideo !== null && $video !== null && $video->frameCount !== $firstVideo->frameCount
            && $record->general->frameCount === $firstVideo->frameCount) {
            $record->setGeneral($record->general->withFrameCount($video->frameCount));
        }
        $record->setAudioTracks(array_map(static function (MediaInfoAudio $track): MediaInfoAudio {
            $times = self::sourceTimes($track);

            return $times === null ? $track : $track->withSourceTimes(...$times);
        }, $record->audioTracks));
        $general = $record->general;
        $start = self::start($record->videoTracks, $record->audioTracks);
        $span = self::longest($record->videoTracks, $record->audioTracks);
        if ($general === null || $general->duration === null || $start === null || $span === null
            || $general->duration < $start + $span - self::SPAN_MARGIN_SECONDS) {
            return;
        }

        $record->setGeneral($general->withDuration($general->duration - $start));
        $record->setTextTracks(array_map(
            static fn(MediaInfoText $track): MediaInfoText => $track->duration !== null && $track->duration > $start
                ? $track->withDuration($track->duration - $start)
                : $track,
            $record->textTracks,
        ));
    }

    /**
     * Whether the file's clock starts {@see SourceFacts::FAR_SECONDS} or later, as the earliest delay of
     * its video and audio tracks gives it, which is the file whose lengths {@see apply()} may change.
     */
    public static function startsLate(MediaInfoRecord $record): bool
    {
        return self::start($record->videoTracks, $record->audioTracks) !== null;
    }

    /**
     * The start and the length of the track's source, which MediaInfo gives as `Source_Delay` in
     * milliseconds and `Source_Duration` in seconds, as the arguments of the track's
     * `withSourceTimes()`, or null when MediaInfo gives the track a delay of its own, or no source
     * delay that is a finite number. A track with no such source length keeps its own length.
     *
     * @return array{float, ?string, ?float}|null
     */
    private static function sourceTimes(MediaInfoVideo|MediaInfoAudio $track): ?array
    {
        if ($track->delay !== null) {
            return null;
        }
        $delayMs = self::number($track->extra['Source_Delay'] ?? $track->misc['Source_Delay'] ?? null);
        if ($delayMs === null) {
            return null;
        }
        $length = self::number($track->misc['Source_Duration'] ?? $track->extra['Source_Duration'] ?? null);
        $source = $track->extra['Source_Delay_Source'] ?? $track->misc['Source_Delay_Source'] ?? null;

        return [
            $delayMs / 1000,
            is_string($source) && trim($source) !== '' ? trim($source) : $track->delaySource,
            $length !== null && $length > 0 ? $length : $track->duration,
        ];
    }

    /**
     * The frames of the video track's own length at its frame rate, `Source_Duration` times the frame
     * rate, rounded, for a track whose start comes from its source delay, or null when the track has
     * no source length or no frame rate. MediaInfo counts the frames of an MP4 whose edit list starts
     * late from 0 of its clock, 17,263 for the 2,877 frames of 2 minutes at 23.976 that start at
     * 10:00. A variable frame rate track keeps its count, and this is null for it, because MediaInfo
     * counts the frames it holds, 2,400 of 2,400 in the lab's copy, while its frame rate is that count
     * over the track's own length rounded to three decimals, so two hours of 172,805 frames read
     * 24.001 frames a second, whose product with 7,200 s is 172,807.
     */
    private static function framesOfOwnLength(MediaInfoVideo $track): ?int
    {
        if (strtoupper(trim((string) $track->frameRateMode)) === 'VFR') {
            return null;
        }
        $length = self::number($track->misc['Source_Duration'] ?? $track->extra['Source_Duration'] ?? null);
        $rate = $track->frameRate;
        if ($length === null || $length <= 0 || $rate === null || !is_finite($rate) || $rate <= 0) {
            return null;
        }

        return (int) round($length * $rate);
    }

    /** A finite number MediaInfo wrote as text or as a number, or null for anything else. */
    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $number = (float) trim($value);
        } else {
            return null;
        }

        return is_finite($number) ? $number : null;
    }

    /**
     * The earliest finite delay of the video and audio tracks, when it is
     * {@see SourceFacts::FAR_SECONDS} or later, or null.
     *
     * @param array<int, MediaInfoVideo> $video
     * @param array<int, MediaInfoAudio> $audio
     */
    private static function start(array $video, array $audio): ?float
    {
        $delays = array_filter(
            [...array_map(static fn(MediaInfoVideo $track): ?float => $track->delay, $video), ...array_map(static fn(MediaInfoAudio $track): ?float => $track->delay, $audio)],
            static fn(?float $delay): bool => $delay !== null && is_finite($delay),
        );
        if ($delays === []) {
            return null;
        }
        $start = min($delays);

        return $start >= SourceFacts::FAR_SECONDS ? $start : null;
    }

    /**
     * The longest finite length of the video and audio tracks, or null when none gives one.
     *
     * @param array<int, MediaInfoVideo> $video
     * @param array<int, MediaInfoAudio> $audio
     */
    private static function longest(array $video, array $audio): ?float
    {
        $lengths = array_filter(
            [...array_map(static fn(MediaInfoVideo $track): ?float => $track->duration, $video), ...array_map(static fn(MediaInfoAudio $track): ?float => $track->duration, $audio)],
            static fn(?float $length): bool => $length !== null && is_finite($length) && $length > 0,
        );

        return $lengths === [] ? null : max($lengths);
    }
}
