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
 */
final readonly class PictureCue
{
    /**
     * @param int    $startMs Where the cue starts, in milliseconds of the video.
     * @param int    $endMs   Where it ends.
     * @param int    $width   The picture's width in pixels.
     * @param int    $height  Its height.
     * @param string $gray    `$width * $height` bytes, row after row.
     * @param int    $top     Where the picture's top row is on the video frame.
     */
    public function __construct(
        public int $startMs,
        public int $endMs,
        public int $width,
        public int $height,
        public string $gray,
        public int $top = 0,
    ) {}

    /** The cue with another end, as a reader closes a cue when the next display set comes. */
    public function endingAt(int $endMs): self
    {
        return new self($this->startMs, $endMs, $this->width, $this->height, $this->gray, $this->top);
    }

    /**
     * The picture with a black margin around it as a binary PGM file, the format Tesseract reads
     * without converting it. A margin keeps a letter at the edge whole for Tesseract's line finder.
     */
    public function pgm(int $margin = 20): string
    {
        $width = $this->width + 2 * $margin;
        $blank = str_repeat("\0", $width * $margin);
        $side = str_repeat("\0", $margin);
        $rows = '';
        for ($y = 0; $y < $this->height; $y++) {
            $rows .= $side . substr($this->gray, $y * $this->width, $this->width) . $side;
        }

        return 'P5' . "\n" . $width . ' ' . ($this->height + 2 * $margin) . "\n255\n" . $blank . $rows . $blank;
    }
}
