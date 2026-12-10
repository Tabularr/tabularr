<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * The speech of one audio track of a video, as the aligner reads it: one byte for each
 * hundredth of a second from the container's time 0, each the power of the speech band in steps
 * of half a decibel under the loudest, {@see $topDb}, so byte 255 is the loudest and byte 0 is
 * 127.5 decibels under it or quieter.
 *
 * Byte n covers the hundredth of a second that starts at n hundredths, which is the same second
 * the subtitle's own times count, because the read keeps the container's timeline and pads the
 * audio with silence from time 0.
 */
final readonly class SpeechProfile
{
    /** How many bytes a second of audio takes. */
    public const int VALUES_PER_SECOND = 100;

    /** How many decibels one step of a byte is. */
    public const float DECIBELS_PER_STEP = 0.5;

    /** The byte of the loudest level. */
    public const int LOUDEST = 255;

    /**
     * @param string $bytes One byte for each hundredth of a second.
     * @param float $topDb The loudest level in decibels, which byte 255 stands for.
     * @param SpeechAudioTrack $track The audio track it was read from.
     * @param SpeechChannel $channel The channel of that track it was read from.
     */
    public function __construct(
        public string $bytes,
        public float $topDb,
        public SpeechAudioTrack $track,
        public SpeechChannel $channel,
    ) {}

    /** How many hundredths of a second it covers. */
    public function length(): int
    {
        return strlen($this->bytes);
    }

    /** How many seconds it covers. */
    public function seconds(): float
    {
        return $this->length() / self::VALUES_PER_SECOND;
    }

    /**
     * The bytes as {@see \App\MediaProcessing\Subtitles\Timing\SpeechAligner} reads them, where 0
     * is the loudest and a larger byte is quieter, which is this profile's scale turned over.
     */
    public function forAligner(): string
    {
        return self::turned($this->bytes);
    }

    /**
     * Profile bytes on the other of the two scales: a byte b becomes 255 - b, so the kept scale,
     * where 255 is the loudest, becomes the aligner's, where 0 is, and back.
     */
    public static function turned(string $bytes): string
    {
        static $map = null;
        if ($map === null) {
            $from = '';
            $to = '';
            for ($b = 0; $b <= self::LOUDEST; $b++) {
                $from .= chr($b);
                $to .= chr(self::LOUDEST - $b);
            }
            $map = [$from, $to];
        }

        return strtr($bytes, $map[0], $map[1]);
    }

    /** The power at hundredth `$at` in decibels, which the loudest byte holds as {@see $topDb}. */
    public function decibelsAt(int $at): float
    {
        return $this->topDb - (self::LOUDEST - ord($this->bytes[$at])) * self::DECIBELS_PER_STEP;
    }
}
