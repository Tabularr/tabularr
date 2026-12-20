<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * What ffprobe says of a file before it is played: the time its clock starts at, and which of its
 * video tracks holds the film.
 *
 * Every player shows a file's time from 0, and subtitles are timed the same way, so a file whose
 * own clock starts far from 0 is played with that start taken off every time, which
 * {@see shift()} gives. Most recordings of a broadcast start hours from 0, and an MKV cut from a
 * longer recording or an MP4 whose edit list starts late can start minutes from it. A start
 * within {@see FAR_SECONDS} of 0 is what encoders and muxers leave, and is kept, so such a file
 * plays as it always did.
 */
final readonly class SourceFacts
{
    /**
     * How far from 0 a file's clock may start and still be played on it. It is above the few
     * frames by which B-frames delay a first picture and the priming of a sound track, so an MKV,
     * an MP4, or a WebM plays on its own clock as before, and below any lateness a person sees
     * in subtitles. A transport stream that ffmpeg wrote starts at 1.4 seconds, so it is shifted.
     */
    public const float FAR_SECONDS = 0.5;

    /**
     * @param float $start the time in seconds the file's clock starts at, the earliest of its tracks
     * @param int|null $videoTrack which of the file's video tracks is played, counted among them
     *     from 0 as ffmpeg counts them, or null when none is, because the file has none or only pictures
     * @param int $coversBefore how many of the video tracks before the played one are covers
     *     flagged as such, which ffmpeg counts among the video tracks though the file holds them
     *     outside its tracks, as an MP4 holds its cover in its tags
     * @param float|null $length ffprobe's length of the file in seconds, or null when it gave none.
     *     For an MP4 it runs from the first picture or sound, which MediaInfo's Duration does not
     *     where the edit list starts late
     * @param bool $parametersApart whether the played track is H.264 whose decoding parameters the
     *     file holds once, apart from the pictures, as an MKV and an MP4 do and a transport stream
     *     does not
     */
    public function __construct(
        public float $start = 0.0,
        public ?int $videoTrack = 0,
        public int $coversBefore = 0,
        public ?float $length = null,
        public bool $parametersApart = false,
    ) {}

    /**
     * Which of the file's own video tracks is played, counted from 0 in the order of the file
     * without the covers ffmpeg counts among them, as {@see Mp4KeyframeIndex} counts an MP4's
     * tracks, or null when none is played.
     */
    public function trackInFile(): ?int
    {
        return $this->videoTrack === null ? null : $this->videoTrack - $this->coversBefore;
    }

    /** What a file is taken to hold when ffprobe could not say: a clock that starts at 0, and its first video track. */
    public static function unknown(): self
    {
        return new self();
    }

    /** The seconds taken off every time of the file, which is 0 for a file whose clock starts near 0. */
    public function shift(): float
    {
        return abs($this->start) >= self::FAR_SECONDS ? $this->start : 0.0;
    }

    /** The line a session keeps these facts in, which {@see parse()} reads back. */
    public function serialize(): string
    {
        return sprintf('start:%.6f video:%s', $this->start, $this->videoTrack ?? '-') . ($this->coversBefore > 0 ? ' covers:' . $this->coversBefore : '')
            . ($this->length !== null ? sprintf(' length:%.6f', $this->length) : '') . ($this->parametersApart ? ' parameters:apart' : '');
    }

    /** The facts a session kept, or null for a line that is not one {@see serialize()} wrote. */
    public static function parse(string $text): ?self
    {
        if (preg_match('/^start:(-?[0-9]+(?:\.[0-9]+)?) video:(\d+|-)(?: covers:(\d+))?(?: length:([0-9]+(?:\.[0-9]+)?))?( parameters:apart)?$/', trim($text), $parts) !== 1) {
            return null;
        }

        return new self(
            (float) $parts[1],
            $parts[2] === '-' ? null : (int) $parts[2],
            (int) (($parts[3] ?? '') === '' ? 0 : $parts[3]),
            ($parts[4] ?? '') === '' ? null : (float) $parts[4],
            ($parts[5] ?? '') !== '',
        );
    }
}
