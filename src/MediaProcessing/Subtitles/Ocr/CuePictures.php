<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * What a reader keeps of the picture of each cue it reads. The pictures of a long film take more memory than
 * the process of a page may use, so a reader keeps only what its caller goes on to need.
 *
 * Tesseract needs the gray picture of every cue. The map of a track needs the {@see CueLook} of every cue and
 * no picture. A page that shows a few cues needs the colors of those.
 */
final readonly class CuePictures
{
    /** @param null|array<int, true> $ends */
    private function __construct(
        public bool $colors,
        private bool $looks = false,
        private ?array $ends = null,
    ) {}

    /** The gray picture of every cue, as Tesseract reads it. */
    public static function gray(): self
    {
        return new self(false);
    }

    /**
     * The picture of every cue with its colors, or of the cues whose pictures end at these bytes of the track alone.
     *
     * @param null|array<int, true> $ends
     */
    public static function colors(?array $ends = null): self
    {
        return new self(true, ends: $ends);
    }

    /** No picture, and where each cue has ink. */
    public static function looks(): self
    {
        return new self(true, looks: true);
    }

    /** The cue as the caller of the reader needs it. */
    public function keep(PictureCue $cue): PictureCue
    {
        if ($this->looks) {
            return $cue->withoutPicture(CueLook::of($cue));
        }

        return $this->ends === null || isset($this->ends[$cue->to]) ? $cue : $cue->withoutPicture();
    }
}
