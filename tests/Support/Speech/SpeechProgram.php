<?php

declare(strict_types=1);

namespace Tests\Support\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechProfile;

/**
 * The open films of tests/Fixtures/SpeechSync played one after another, as a speech profile and
 * as one SubRip subtitle of all three, which a test moves or stretches to make a subtitle that
 * needs a sync.
 */
final class SpeechProgram
{
    public const string FIXTURES = __DIR__ . '/../../Fixtures/SpeechSync/';

    /** Each film's subtitle and where the film starts in the program, in milliseconds. */
    private const array FILMS = [
        ['Tears of Steel (2012).es.srt', 0],
        ['Cosmos Laundromat (2015).en.srt', 734_167],
        ['Sprite Fright (2021).pt.srt', 1_464_783],
    ];

    private static ?string $profile = null;

    /**
     * The program's speech profile as the aligner reads it, one byte for each hundredth of a
     * second, each the steps under the loudest level, so 0 is the loudest.
     */
    public static function profile(): string
    {
        return self::$profile ??= (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'program.profile.zlib'));
    }

    /**
     * The same profile as Read Audio for Subtitle Checks keeps it in a {@see SpeechProfile}, where 255 is
     * the loudest, so a test that stores it goes through the turn the app makes before it aligns.
     */
    public static function keptProfile(): string
    {
        return SpeechProfile::turned(self::profile());
    }

    /**
     * The program's subtitle as SubRip text, each time multiplied by `$factor` and moved by
     * `$shiftMs`, with the lines whose numbers `$without` lists left out.
     *
     * @param list<int> $without
     */
    public static function srt(int $shiftMs = 0, float $factor = 1.0, array $without = []): string
    {
        $blocks = [];
        $n = 0;
        foreach (self::lines() as $i => [$start, $end, $text]) {
            if (in_array($i + 1, $without, true)) {
                continue;
            }
            $blocks[] = ++$n . "\n" . self::time((int) round($start * $factor) + $shiftMs) . ' --> ' . self::time((int) round($end * $factor) + $shiftMs) . "\n" . $text;
        }

        return implode("\n\n", $blocks) . "\n";
    }

    /**
     * The program's lines as start, end, and text, in milliseconds of the program.
     *
     * @return list<array{int, int, string}>
     */
    public static function lines(): array
    {
        $lines = [];
        foreach (self::FILMS as [$file, $at]) {
            $raw = str_replace("\r", '', (string) file_get_contents(self::FIXTURES . $file));
            foreach (preg_split('/\n\s*\n/', trim($raw)) ?: [] as $block) {
                $rows = explode("\n", trim($block));
                if (count($rows) < 3 || preg_match('/(\d+):(\d+):(\d+)[,.](\d+)\s*-->\s*(\d+):(\d+):(\d+)[,.](\d+)/', $rows[1], $m) !== 1) {
                    continue;
                }
                $start = (((int) $m[1] * 60 + (int) $m[2]) * 60 + (int) $m[3]) * 1000 + (int) $m[4];
                $end = (((int) $m[5] * 60 + (int) $m[6]) * 60 + (int) $m[7]) * 1000 + (int) $m[8];
                $lines[] = [$start + $at, $end + $at, implode("\n", array_slice($rows, 2))];
            }
        }

        return $lines;
    }

    private static function time(int $ms): string
    {
        $ms = max(0, $ms);

        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
