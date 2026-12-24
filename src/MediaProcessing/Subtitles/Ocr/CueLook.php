<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Where the picture of one cue has ink: for each row of pixels, how many are letter, the first one that is, and
 * the one after the last. {@see CueLines} finds the lines of text from it, so nothing has to keep the picture.
 *
 * It is held packed, at six bytes a row, because the map of a track has the look of every cue in memory at once.
 */
final readonly class CueLook
{
    /** How much of a pixel has to be letter to count. */
    private const int INK = 96;

    /** @param null|string $packed Three 16-bit numbers for each row, or null for a cue that keeps its own look. */
    private function __construct(private ?string $packed) {}

    public static function of(PictureCue $cue): self
    {
        $ink = CueInk::of($cue);
        if ($ink === null) {
            return new self(null);
        }
        $marks = strtr($ink, self::levels(), str_repeat('0', self::INK) . str_repeat('1', 256 - self::INK));
        $packed = '';
        foreach (str_split($marks, max(1, $cue->width)) as $row) {
            $first = strpos($row, '1');
            $packed .= pack('vvv', substr_count($row, '1'), $first === false ? 0 : $first, $first === false ? 0 : (int) strrpos($row, '1') + 1);
        }

        return new self($packed);
    }

    /** Whether the letters of the cue can be shown as plain ink. */
    public function hasInk(): bool
    {
        return $this->packed !== null;
    }

    /** @return list<array{0: int, 1: int, 2: int}> For each row how many pixels are letter, the first, and the one after the last. */
    public function rows(): array
    {
        $rows = [];
        foreach (str_split($this->packed ?? '', 6) as $row) {
            if ($row !== '') {
                $rows[] = [ord($row[0]) | ord($row[1]) << 8, ord($row[2]) | ord($row[3]) << 8, ord($row[4]) | ord($row[5]) << 8];
            }
        }

        return $rows;
    }

    private static function levels(): string
    {
        return implode('', array_map(static fn(int $value): string => chr($value & 0xFF), range(0, 255)));
    }
}
