<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleFile;

/** Formats SRT cues as ASS with one user-selected style. */
final readonly class SrtToAssFormatter
{
    /** @return Result<string> */
    public function format(SubtitleFile $file, AssStyle $style): Result
    {
        if ($file->getLines() === []) {
            return Result::parsingFailure('No cues found to convert.');
        }

        $color = strtoupper(substr($style->textColor, 5, 2) . substr($style->textColor, 3, 2) . substr($style->textColor, 1, 2));
        $lines = [
            '[Script Info]',
            'ScriptType: v4.00+',
            // The style's sizes and margins are in 1080p pixels. Without these two lines a
            // renderer measures them against 384 by 288 and the text is almost four times too big.
            'PlayResX: 1920',
            'PlayResY: 1080',
            'WrapStyle: 0',
            'ScaledBorderAndShadow: Yes',
            '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            sprintf(
                'Style: Default,%s,%d,&H00%s,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,%s,%s,2,10,10,%d,1',
                $style->font,
                $style->size,
                $color,
                self::number($style->outline),
                self::number($style->shadow),
                $style->bottomMargin,
            ),
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
        ];
        foreach ($file->getLines() as $cue) {
            $text = AssEventText::fromSrt($cue->getText());
            $lines[] = sprintf(
                'Dialogue: 0,%s,%s,Default,,0,0,0,,%s',
                self::time($cue->getStartTime() ?? 0.0),
                self::time($cue->getEndTime() ?? 0.0),
                $text,
            );
        }

        return Result::successWithString(implode("\n", $lines) . "\n");
    }

    /** ASS times have centisecond precision. */
    private static function time(float $seconds): string
    {
        $centiseconds = (int) round(max(0.0, $seconds) * 100);
        $hours = intdiv($centiseconds, 360000);
        $minutes = intdiv($centiseconds % 360000, 6000);
        $wholeSeconds = intdiv($centiseconds % 6000, 100);

        return sprintf('%d:%02d:%02d.%02d', $hours, $minutes, $wholeSeconds, $centiseconds % 100);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.2f', $value), '0'), '.');
    }
}
