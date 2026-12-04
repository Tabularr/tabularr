<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;

/** Generates one invisible cue from zero to three seconds in a text subtitle format. */
enum BlankSubtitleFormat: string
{
    case Srt = 'srt';
    case Ass = 'ass';
    case Ssa = 'ssa';
    case Vtt = 'vtt';

    /** Matches a single supported subtitle format and falls back to SRT for ambiguous layouts. */
    public static function automaticFor(ContainerLayout $layout): self
    {
        $selected = null;
        foreach ($layout->tracks as $track) {
            if (!$track->isSubtitle()) {
                continue;
            }
            $format = match (strtolower($track->codecId)) {
                's_text/utf8', 'subrip' => self::Srt,
                's_text/ass', 'ass' => self::Ass,
                's_text/ssa', 'ssa' => self::Ssa,
                's_text/webvtt', 'webvtt' => self::Vtt,
                default => null,
            };
            if ($format === null || ($selected !== null && $selected !== $format)) {
                return self::Srt;
            }
            $selected = $format;
        }

        return $selected ?? self::Srt;
    }

    /** A zero-width space keeps the cue nonempty for subtitle demuxers. */
    public function contents(): string
    {
        $invisible = "\u{200B}";

        return match ($this) {
            self::Srt => "1\n00:00:00,000 --> 00:00:03,000\n" . $invisible . "\n\n",
            self::Vtt => "WEBVTT\n\n00:00:00.000 --> 00:00:03.000\n" . $invisible . "\n\n",
            self::Ass => "[Script Info]\nScriptType: v4.00+\nPlayResX: 1920\nPlayResY: 1080\n\n"
                . "[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
                . "Style: Default,Arial,20,&HFF000000,&HFF000000,&HFF000000,&HFF000000,0,0,0,0,100,100,0,0,1,0,0,2,10,10,10,1\n\n"
                . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                . "Dialogue: 0,0:00:00.00,0:00:03.00,Default,,0,0,0,,{\\alpha&HFF&}" . $invisible . "\n",
            self::Ssa => "[Script Info]\nScriptType: v4.00\n\n"
                . "[V4 Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\n"
                . "Style: Default,Arial,20,0,0,0,0,0,0,1,0,0,2,10,10,10,255,1\n\n"
                . "[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                . "Dialogue: Marked=0,0:00:00.00,0:00:03.00,Default,,0,0,0,," . $invisible . "\n",
        };
    }
}
