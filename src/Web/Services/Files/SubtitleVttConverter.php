<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

/**
 * Stateless service that converts subtitle formats (SRT/ASS/SSA) to WebVTT.
 */
final class SubtitleVttConverter
{
    /** Converts SubRip (.srt) content to WebVTT format. */
    public function srtToVtt(string $srt): string
    {
        // Replace the SRT timecode separator comma with a dot, so that 00:00:00,000
        // becomes 00:00:00.000
        $vtt = preg_replace(
            '/(\d{2}:\d{2}:\d{2}),(\d{3})/',
            '$1.$2',
            $srt,
        ) ?? $srt;

        return "WEBVTT\n\n" . ltrim($vtt);
    }

    /** Strips ASS/SSA formatting to produce a bare-bones WebVTT. */
    public function assToVtt(string $ass): string
    {
        $lines = explode("\n", $ass);
        $cues = [];
        $index = 1;

        foreach ($lines as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'Dialogue:')) {
                continue;
            }
            // Dialogue: Layer,Start,End,Style,Name,MarginL,MarginR,MarginV,Effect,Text
            $parts = explode(',', $line, 10);
            if (count($parts) < 10) {
                continue;
            }
            $start = $this->assTimeToVtt(trim($parts[1]));
            $end = $this->assTimeToVtt(trim($parts[2]));
            $text = trim($parts[9]);
            // Strip ASS override tags like {\an8}, {\i1}, etc.
            $text = preg_replace('/\{[^}]*}/', '', $text) ?? $text;
            // Replace the soft line break \N and the hard \n with a newline
            $text = str_replace(['\\N', '\\n', '\\h'], ["\n", "\n", ' '], $text);
            $text = trim($text);
            if ($text === '') {
                continue;
            }
            $cues[] = $index++ . "\n" . $start . ' --> ' . $end . "\n" . $text;
        }

        return "WEBVTT\n\n" . implode("\n\n", $cues);
    }

    /** Converts ASS timestamp (H:MM:SS.cs) to VTT format (HH:MM:SS.mmm). */
    private function assTimeToVtt(string $time): string
    {
        // ASS format: H:MM:SS.cs (centiseconds)
        if (!preg_match('/^(\d+):(\d{2}):(\d{2})\.(\d{2})$/', $time, $m)) {
            return $time;
        }
        $cs = (int) $m[4];
        $ms = $cs * 10; // Centiseconds to milliseconds
        return sprintf('%02d:%02d:%02d.%03d', (int) $m[1], (int) $m[2], (int) $m[3], $ms);
    }
}
