<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * One cue of a picture subtitle as it shows on screen: its times, and its picture drawn on black
 * as one byte of gray a pixel, cropped to what it shows.
 *
 * The gray is each pixel's luminance times its opacity, which is the picture over a black frame.
 * Tesseract reads light text on black as well as dark text on white, and drawing on black was
 * the best of the preparations measured on 2026-12-17.
 *
 * The picture is held compressed, because a reader keeps every cue of a track until Tesseract has
 * read them, and a picture is mostly black, so a track's pictures take about as much memory as the
 * track's own file rather than the area each cue names, which a damaged file can make as large as
 * the frame for every cue.
 *
 * A reader that is asked for the colors gives them as well, for a page that shows the cue. Every cue says
 * which bytes of the track its picture is drawn from, so a page that shows a few cues has only those bytes
 * read again.
 */
final readonly class PictureCue
{
    /** The black margin around the picture Tesseract gets, in pixels. */
    public const int MARGIN = 20;

    /** The gray bytes compressed with zlib, or as they are when `$compressed` is false. */
    private string $packed;

    private bool $compressed;

    /** A short name of the picture, by which two cues are compared even when neither has kept its picture. */
    private string $print;

    /**
     * @param int    $startMs Where the cue starts, in milliseconds of the video.
     * @param int    $endMs   Where it ends.
     * @param int    $width   The picture's width in pixels.
     * @param int    $height  Its height.
     * @param string $gray    `$width * $height` bytes, row after row.
     * @param int    $top     Where the picture's top row is on the video frame.
     * @param null|CueColors $colors The colors of its pixels, when the reader was asked for them.
     * @param int    $from    The byte of the track from which on the picture can be drawn with nothing before it,
     *     or -1 for a picture that needs the whole track.
     * @param int    $to      The byte after the last one the picture is drawn from.
     * @param null|CueLook $look Where the picture has ink, for a cue whose picture was let go.
     */
    public function __construct(
        public int $startMs,
        public int $endMs,
        public int $width,
        public int $height,
        string $gray,
        public int $top = 0,
        public ?CueColors $colors = null,
        public int $from = -1,
        public int $to = -1,
        public ?CueLook $look = null,
    ) {
        $this->print = hash('xxh128', $gray, true);
        $packed = gzcompress($gray, 1);
        $this->compressed = $packed !== false;
        $this->packed = $packed !== false ? $packed : $gray;
    }

    /** The picture's gray bytes, `$width * $height` of them, row after row. */
    public function gray(): string
    {
        if (!$this->compressed) {
            return $this->packed;
        }
        $gray = gzuncompress($this->packed);

        return $gray === false ? '' : $gray;
    }

    /**
     * Whether the other cue shows the same picture, as a disc that draws one cue twice in a row does.
     */
    public function samePicture(self $other): bool
    {
        return $this->width === $other->width && $this->height === $other->height && $this->print === $other->print;
    }

    /** The cue without its picture, whose {@see gray()} is empty, for a reader that lets the picture go. */
    public function withoutPicture(?CueLook $look = null): self
    {
        return clone($this, ['packed' => '', 'compressed' => false, 'colors' => null, 'look' => $look]);
    }

    /** The cue with the bytes of the track its picture is drawn from. */
    public function drawnFrom(int $from, int $to): self
    {
        return clone($this, ['from' => $from, 'to' => $to]);
    }

    /** The cue with another end, as a reader closes a cue when the next display set comes. */
    public function endingAt(int $endMs): self
    {
        return clone($this, ['endMs' => $endMs]);
    }

    /** The cue shown from `$startMs` to `$endMs`, as a reader joins a cue to the same picture before it. */
    public function shownBetween(int $startMs, int $endMs): self
    {
        return clone($this, ['startMs' => $startMs, 'endMs' => $endMs]);
    }

    /**
     * The picture with a black margin around it as a binary PGM file, the format Tesseract reads
     * without converting it. A margin keeps a letter at the edge whole for Tesseract's line finder.
     */
    public function pgm(int $margin = self::MARGIN): string
    {
        // pgmBytes() counts the bytes this writes, so a change here changes it too.
        $gray = $this->gray();
        $width = $this->width + 2 * $margin;
        $blank = str_repeat("\0", $width * $margin);
        $side = str_repeat("\0", $margin);
        $rows = '';
        for ($y = 0; $y < $this->height; $y++) {
            $rows .= $side . substr($gray, $y * $this->width, $this->width) . $side;
        }

        return 'P5' . "\n" . $width . ' ' . ($this->height + 2 * $margin) . "\n255\n" . $blank . $rows . $blank;
    }

    /** The size of the file {@see pgm()} writes with the same margin, without drawing it. */
    public function pgmBytes(int $margin = self::MARGIN): int
    {
        $width = $this->width + 2 * $margin;
        $height = $this->height + 2 * $margin;

        return strlen('P5' . "\n" . $width . ' ' . $height . "\n255\n") + $width * $height;
    }
}
