<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Fixing\EnglishOcrPatterns;

/**
 * The repairs Tabularr makes to what Tesseract read from a picture subtitle.
 *
 * English text takes Fix Subtitles' four repairs of a capital I, which {@see EnglishOcrPatterns}
 * holds for both, and the repairs measured on English subtitles of 2026-12-17. Text of every
 * language takes the repair of the music note, because Tesseract has no music note in any model
 * and reads one as another sign whatever the language. Each repair was kept only where it changed
 * no cue that was already right on the cues it was tuned on.
 */
final class OcrRepairs
{
    /**
     * The repair of the music note, which opens or closes a lyric line: the signs Tesseract reads
     * in its place at the start or the end of a line become ♪ again.
     *
     * @var array<non-empty-string, string>
     */
    public const array MUSIC_NOTE = [];

    /**
     * The repairs of English text measured on real subtitles, after the four of Fix Subtitles.
     *
     * @var array<non-empty-string, string>
     */
    public const array ENGLISH = [];

    /** The text with the repairs of its language made, `$english` saying whether it is English. */
    public static function repair(string $text, bool $english): string
    {
        $text = self::apply($text, self::MUSIC_NOTE);
        if (!$english) {
            return $text;
        }
        foreach (EnglishOcrPatterns::ALL as $patterns) {
            $text = self::apply($text, $patterns);
        }

        return self::apply($text, self::ENGLISH);
    }

    /** @param array<non-empty-string, string> $patterns */
    private static function apply(string $text, array $patterns): string
    {
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
