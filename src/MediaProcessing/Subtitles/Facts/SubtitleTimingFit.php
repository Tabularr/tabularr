<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * Measures a subtitle's cues against its video's length, the weak timing check of a row of
 * New Subtitles.
 *
 * The measure compares only where the cues start and stop with how long the video is. It
 * catches a subtitle made for another cut or another frame rate, but a subtitle two seconds
 * late passes it, so no sentence or label here says the subtitle is in sync. Each sentence says
 * what was measured instead, such as how far past the video's end the last cue ends, and each
 * label says it in at most three words, such as "Ends 41 min late", as CODING_STANDARDS "Alert
 * labels" asks.
 *
 * A subtitle that shows only some of the lines, such as a forced subtitle or one of signs and
 * songs, may stop long before the video does, so its early end asks for no look. Whether a
 * subtitle should run the whole video is the caller's to say, from its flags and its title.
 */
final class SubtitleTimingFit
{
    /** A last cue this far past the video's end is how many subtitles close, and is not flagged. */
    public const int END_TOLERANCE_MS = 10_000;

    /** Cues that stop before this share of the video are flagged, because credits rarely take a fifth of it. */
    private const float EARLY_SHARE = 0.8;

    /** An overrun smaller than this share of the video is not put down to a frame rate, because credits hide it. */
    private const float MIN_PAIR_SHARE = 0.01;

    /**
     * The Basic Sync speeds that make a subtitle shorter, in the order they are named. A subtitle
     * timed for 23.976 and one timed for 24 overrun a 25 frames per second video by amounts 0.1%
     * apart, which a length cannot tell apart, so the far more common 23.976 comes first.
     */
    private const array SHORTENING_PAIRS = [SubtitleSpeed::FilmToPal, SubtitleSpeed::CinemaToPal, SubtitleSpeed::FilmToCinema];

    /**
     * @param int|null $videoMs the video's length from MediaInfo, or null when no scan has read it
     * @param float|null $videoFps the video's frame rate from MediaInfo, or null when unknown
     * @param bool $wholeVideo whether the subtitle should run the whole video, which a forced subtitle or one of signs and songs need not
     */
    public static function measure(SubtitleContentFacts $facts, ?int $videoMs, ?float $videoFps, bool $wholeVideo = true): SubtitleTimingReading
    {
        if ($facts->unreadable !== '') {
            return new SubtitleTimingReading(SubtitleTimingKind::Unreadable, 'Cues unreadable', 'Tabularr could not read the cues of this subtitle. ' . $facts->unreadable);
        }
        if ($facts->cueCount === 0 || $facts->firstStartMs === null || $facts->lastEndMs === null) {
            return new SubtitleTimingReading(SubtitleTimingKind::NoCues, 'No cues', 'The subtitle holds no cues.');
        }
        if ($videoMs === null || $videoMs <= 0) {
            return new SubtitleTimingReading(SubtitleTimingKind::NoVideoLength, 'Video not measured', 'Tabularr does not know the length of the video yet, so the cues were not measured against it.');
        }

        $first = $facts->firstStartMs;
        $last = $facts->lastEndMs;
        if ($first > $videoMs + self::END_TOLERANCE_MS) {
            return new SubtitleTimingReading(SubtitleTimingKind::StartsAfterVideo, 'Starts after video', 'The first cue starts ' . self::words($first - $videoMs) . ' after the video ends.');
        }

        $over = $last - $videoMs;
        if ($over > self::END_TOLERANCE_MS) {
            $late = self::words($over);
            $sentence = 'The last cue ends ' . $late . ' after the video ends';
            $speed = self::pairFor($last, $videoMs, $videoFps);
            $rates = $speed?->rates();
            if ($speed === null || $rates === null) {
                return new SubtitleTimingReading(SubtitleTimingKind::EndsAfterVideo, 'Ends ' . DurationFormatter::alertLabel($over) . ' late', $sentence . '.');
            }
            [$from, $to] = $rates;

            return new SubtitleTimingReading(
                SubtitleTimingKind::EndsAfterVideo,
                'Speed ' . $speed->label(),
                $sentence . ', as a subtitle timed for ' . $from . ' frames per second does on a video of ' . $to . ' frames per second. The speed ' . $speed->label() . NameMark::fromStars(' in *Basic Sync* changes that.'),
                $speed,
            );
        }
        if ($last < $videoMs * self::EARLY_SHARE && !$wholeVideo) {
            return new SubtitleTimingReading(
                SubtitleTimingKind::EndsEarlyBySubtitle,
                'Ends early',
                'The last cue ends ' . self::words(-$over) . ' before the video ends, which a forced subtitle or a subtitle of signs and songs does, because it shows only some of the lines.',
            );
        }
        if ($last < $videoMs * self::EARLY_SHARE) {
            $share = (int) floor($last * 100 / $videoMs);

            return new SubtitleTimingReading(
                SubtitleTimingKind::EndsEarly,
                'Stops at ' . $share . '%',
                'The last cue ends ' . self::words(-$over) . ' before the video ends, so the cues reach only the first ' . $share . '% of the video.',
            );
        }
        if (abs($over) < 1000) {
            return new SubtitleTimingReading(SubtitleTimingKind::Fits, 'Ends with video', 'The last cue ends when the video ends.');
        }

        return new SubtitleTimingReading(
            SubtitleTimingKind::Fits,
            'Ends with video',
            'The last cue ends ' . self::words(abs($over)) . ($over > 0 ? ' after' : ' before') . ' the video ends.',
        );
    }

    /**
     * The speed that brings an overrunning last cue back inside the video, or null when the
     * video's frame rate is unknown or no pair explains the overrun.
     */
    private static function pairFor(int $lastEndMs, int $videoMs, ?float $videoFps): ?SubtitleSpeed
    {
        if ($videoFps === null || $lastEndMs - $videoMs < $videoMs * self::MIN_PAIR_SHARE) {
            return null;
        }
        foreach (self::SHORTENING_PAIRS as $speed) {
            $target = (float) ($speed->rates()[1] ?? 0);
            if (abs($videoFps - $target) >= 0.01) {
                continue;
            }
            $fixed = (int) round($lastEndMs * $speed->factor(1.0));
            if ($fixed <= $videoMs + self::END_TOLERANCE_MS && $fixed >= $videoMs * self::EARLY_SHARE) {
                return $speed;
            }
        }

        return null;
    }

    /** A span in words, in whole minutes from ten minutes up, because seconds there are noise. */
    private static function words(int $ms): string
    {
        $seconds = (int) round($ms / 1000);
        if ($seconds >= 600) {
            return CountFormatter::withNoun((int) round($seconds / 60), 'minute', 'minutes');
        }

        return DurationFormatter::words($seconds);
    }
}
