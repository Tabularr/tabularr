<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Writes cover events as an ASS script with one opaque box style.
 *
 * The script sets no `PlayResX` or `PlayResY`, so one file keeps its box size and height on
 * a 2160p, 1080p or 720p encode of the same video. `WrapStyle: 2` stops automatic wrapping,
 * so each row keeps its padding and the fix stage's wrap limit decides row length.
 */
final readonly class CoverAssWriter
{
    /**
     * @param list<CoverEvent> $events
     * @return Result<string>
     */
    public function write(array $events, CoverBoxStyle $style): Result
    {
        if ($events === []) {
            return Result::invalidArgumentFailure('No subtitles found to cover.', LogLevel::Error);
        }
        if (!$style->isValid()) {
            return Result::invalidArgumentFailure('The cover style has an invalid value.', LogLevel::Error);
        }

        $lines = [
            '[Script Info]',
            'ScriptType: v4.00+',
            'WrapStyle: 2',
            'ScaledBorderAndShadow: Yes',
            '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            $this->styleLine($style),
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
        ];
        foreach ($events as $event) {
            $lines[] = sprintf(
                'Dialogue: 0,%s,%s,Default,,0,0,0,,%s',
                $this->time($event->startMs),
                $this->time($event->endMs),
                $event->text,
            );
        }

        return Result::successWithString(implode("\n", $lines) . "\n");
    }

    /**
     * Whether a script is a cover: it has a style, and every style draws an opaque box, as
     * this writer's scripts and a cover made by hand do. A styled subtitle draws outlined text,
     * so a cover never replaces one.
     */
    public static function isCover(string $script): bool
    {
        $borderField = -1;
        $styles = 0;
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            if (preg_match('/^Format:(.*)$/i', $line, $match) === 1) {
                $index = array_search('borderstyle', array_map(static fn(string $name): string => strtolower(trim($name)), explode(',', $match[1])), true);
                // The events have a Format line too, without BorderStyle.
                $borderField = is_int($index) ? $index : $borderField;
            } elseif (preg_match('/^Style:(.*)$/i', $line, $match) === 1) {
                $fields = explode(',', $match[1]);
                if ($borderField < 0 || trim($fields[$borderField] ?? '') !== '3') {
                    return false;
                }
                $styles++;
            }
        }

        return $styles > 0;
    }

    /** The `Style:` line, with the box drawn in both the outline and the back color. */
    public function styleLine(CoverBoxStyle $style): string
    {
        $box = $this->color($style->boxColor, $style->boxOpacity);

        return sprintf(
            'Style: Default,%s,%s,%s,&H0000FFFF,%s,%s,%d,0,0,0,100,100,0,0,3,%s,0.0,2,10,10,%d,1',
            $style->font,
            $this->number($style->fontSize),
            $this->color($style->textColor, 100),
            $box,
            $box,
            $style->bold ? -1 : 0,
            $this->number($style->boxPadding),
            $style->bottomMargin,
        );
    }

    /** An ASS color is `&HAABBGGRR`, where alpha 00 is opaque and FF is transparent. */
    private function color(string $rgb, int $opacity): string
    {
        $alpha = (int) round((100 - $opacity) * 255 / 100);

        return sprintf('&H%02X%s', $alpha, strtoupper(substr($rgb, 5, 2) . substr($rgb, 3, 2) . substr($rgb, 1, 2)));
    }

    /** A size with at least one decimal, as `20.0` or `20.25`. */
    private function number(float $value): string
    {
        $text = rtrim(sprintf('%.2f', $value), '0');

        return str_ends_with($text, '.') ? $text . '0' : $text;
    }

    /** ASS times have centisecond precision, rounded to the nearest. */
    private function time(int $ms): string
    {
        $centiseconds = intdiv(max(0, $ms) + 5, 10);
        $hours = intdiv($centiseconds, 360000);
        $minutes = intdiv($centiseconds % 360000, 6000);
        $seconds = intdiv($centiseconds % 6000, 100);

        return sprintf('%d:%02d:%02d.%02d', $hours, $minutes, $seconds, $centiseconds % 100);
    }
}
