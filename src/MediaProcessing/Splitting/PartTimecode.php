<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\Cast;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;

/**
 * The timecode track of a MOV, from which each later part of a split gets one of its own.
 *
 * Such a track holds one number, for the first frame of the file, so FFmpeg copies it into the first part
 * alone. A later part starts at that number plus the frames before it, counted at the rate the
 * track itself counts at, which need not be the video's: a camera can count 25 a second beside 50 pictures.
 * A track that drops frame numbers, as 29.97 a second does to keep up with the clock, goes on dropping them.
 */
final readonly class PartTimecode
{
    /** How much of a frame a part may start before the frame it is counted as, because times are rounded. */
    private const float ROUNDING = 0.05;

    private const int HOURS = 24;

    /**
     * @param int $first The number of the frame the track starts at, counted without the dropped numbers.
     * @param int $second How many numbers a second has, such as 30 for 29.97 frames a second.
     * @param bool $drops Whether the track leaves numbers out at the start of a minute.
     * @param string $rate The frames of a second as FFmpeg reads them, such as `30000/1001`.
     * @param float $startsAt When the track starts, in seconds after the start of the video.
     * @param bool $isTheVideos Whether the track counts the frames of the video.
     */
    private function __construct(
        private int $first,
        private int $second,
        private bool $drops,
        private string $rate,
        private float $framesASecond,
        private float $startsAt,
        private bool $isTheVideos,
    ) {}

    /**
     * The timecode of a file, or null for one with no such track and for one whose number does not read.
     *
     * @param list<array<string, mixed>> $streams as ffprobe reports them
     */
    public static function of(array $streams): ?self
    {
        $track = array_find($streams, static fn(array $stream): bool => ($stream['codec_tag_string'] ?? null) === 'tmcd');
        $video = array_find($streams, static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'video' && !FfmpegStreamMap::isCover($stream));
        $rate = self::rate($track);
        $code = Cast::toString(is_array($track['tags'] ?? null) ? $track['tags']['timecode'] ?? '' : '');
        if ($video === null || $rate === null || preg_match('/^(\d{2}):(\d{2}):(\d{2})([:;.])(\d{2,3})$/D', $code, $parts) !== 1) {
            return null;
        }
        $second = (int) round($rate);
        $drops = $parts[4] !== ':' && $second % 30 === 0;
        $minutes = (int) $parts[1] * 60 + (int) $parts[2];
        $first = ($minutes * 60 + (int) $parts[3]) * $second + (int) $parts[5];

        return new self(
            $first - ($drops ? self::dropped($second) * ($minutes - intdiv($minutes, 10)) : 0),
            $second,
            $drops,
            Cast::toString($track['avg_frame_rate'] ?? ''),
            $rate,
            Cast::toFloat($track['start_time'] ?? 0) - Cast::toFloat($video['start_time'] ?? 0),
            abs((self::rate($video) ?? 0.0) - $rate) < 0.001,
        );
    }

    /**
     * The FFmpeg options that give a part the timecode of the picture it starts on, which is shown `$seconds`
     * after the start of the video. FFmpeg makes the track from a tag of the video and counts it at the
     * rate the video is said to have, so another rate is said for it, which changes no time of a picture.
     *
     * @return list<string>
     */
    public function options(float $seconds): array
    {
        return ['-metadata:s:v:0', 'timecode=' . $this->at($seconds), ...$this->isTheVideos ? [] : ['-r:v:0', $this->rate]];
    }

    /** The timecode of the picture shown `$seconds` after the start of the video, such as `01:23:45:12`. */
    public function at(float $seconds): string
    {
        $frame = $this->first + (int) floor(max(0.0, $seconds - $this->startsAt) * $this->framesASecond + self::ROUNDING);
        if ($this->drops) {
            // Every minute but each tenth leaves out its first numbers.
            $dropped = self::dropped($this->second);
            $minute = 60 * $this->second - $dropped;
            $tenMinutes = 10 * $minute + $dropped;
            [$tens, $left] = [intdiv($frame, $tenMinutes), $frame % $tenMinutes];
            $frame += $dropped * (9 * $tens + ($left < 60 * $this->second ? 0 : intdiv($left - $dropped, $minute)));
        }
        $whole = intdiv($frame, $this->second);

        $numbers = array_map(static fn(int $number): string => sprintf('%02d', $number), [intdiv($whole, 3600) % self::HOURS, intdiv($whole, 60) % 60, $whole % 60]);

        return implode(':', $numbers) . ($this->drops ? ';' : ':') . sprintf('%02d', $frame % $this->second);
    }

    /** How many numbers a minute leaves out at this rate, 2 at 29.97 and 4 at 59.94. */
    private static function dropped(int $second): int
    {
        return intdiv($second, 15);
    }

    /** @param array<string, mixed>|null $stream */
    private static function rate(?array $stream): ?float
    {
        return preg_match('~^([1-9]\d*)/([1-9]\d*)$~D', Cast::toString($stream['avg_frame_rate'] ?? ''), $parts) === 1 ? (int) $parts[1] / (int) $parts[2] : null;
    }
}
