<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Dvd;

/**
 * One VobSub track of a DVD's VOB file with what the title set's IFO file says of it: its colors,
 * its language, and the size of the frame its pictures are placed in, none of which the VOB holds.
 */
final readonly class DvdSubtitleStream
{
    /**
     * @param int $substream the substream number its packets carry, 0x20 for the first
     * @param string $language the two-letter code the IFO gives, or '' where it gives none
     * @param list<int> $palette the 16 colors as RGB
     * @param int $height the height of the frame, 576 for PAL and 480 for NTSC
     */
    public function __construct(
        public int $substream,
        public string $language,
        public array $palette,
        public int $height,
    ) {}

    /**
     * The lines of a VobSub `.idx` file that come before its `timestamp:` lines, as mkvmerge and
     * {@see \App\MediaProcessing\Subtitles\Ocr\VobSubReader} read them.
     */
    public function indexHeader(): string
    {
        return "# VobSub index file, v7 (do not modify this line!)\n"
            . 'size: 720x' . $this->height . "\n"
            . 'palette: ' . implode(', ', array_map(static fn(int $rgb): string => sprintf('%06x', $rgb), $this->palette)) . "\n"
            . "langidx: 0\n\n"
            . 'id: ' . ($this->language === '' ? '--' : $this->language) . ", index: 0\n";
    }

    /** The `timestamp:` line of a picture shown from `$ms` milliseconds, whose packs start at byte `$position` of the `.sub` file. */
    public static function indexEntry(int $ms, int $position): string
    {
        return sprintf("timestamp: %02d:%02d:%02d:%03d, filepos: %09x\n", intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000, $position);
    }
}
