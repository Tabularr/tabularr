<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cues\WebVttCueText;
use App\MediaProcessing\Subtitles\CueTime;

/**
 * The cues of a WebVTT file. The header and the lines below it, every STYLE, REGION, and NOTE
 * block, and any block with no timing line stand between the cues, and the identifier above a
 * timing line and the settings after it belong to the cue. An empty line ends a block, and so does
 * the timing line of a cue that follows with no empty line. A line of spaces ends nothing, because
 * a player shows the lines after it as the rest of the cue.
 * {@see \App\MediaProcessing\Subtitles\Parsing\VttParsingRule} and
 * {@see \App\MediaProcessing\Subtitles\Fixing\WebVttWriteBack} find the cues through it.
 *
 * A file without the WEBVTT line gets one, because a player reads no WebVTT file without it.
 */
final readonly class WebVttCueFormat implements CueFileFormat
{
    private const string HEADER = '/\AWEBVTT(?:[ \t]|\z)/';

    private const string NOT_A_CUE = '/\A(?:NOTE|STYLE|REGION)(?:[ \t]|\z)/';

    private const string TIMING = '/\A([ \t]*)(' . CueTime::PATTERN . ')([ \t]*-->[ \t]*)(' . CueTime::PATTERN . ')(.*)\z/s';

    /** @return list<CueFilePiece> */
    #[\Override]
    public function pieces(string $text, string $lineEnding): array
    {
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pieces = [];
        $count = count($lines);
        $index = 0;
        if (preg_match(self::HEADER, rtrim($lines[0] ?? '', "\r\n")) !== 1) {
            $pieces[] = new CueFilePiece('WEBVTT' . $lineEnding, $lineEnding);
        }
        while ($index < $count) {
            $block = [];
            while ($index < $count && !self::isBlank($lines[$index])) {
                $block[] = $lines[$index++];
            }
            $gap = '';
            while ($index < $count && self::isBlank($lines[$index])) {
                $gap .= $lines[$index++];
            }
            if ($block === []) {
                $pieces[] = new CueFilePiece('', $gap);
                continue;
            }
            $cut = self::cut($block, $pieces === []);
            $last = array_pop($cut);
            array_push($pieces, ...$cut);
            $pieces[] = new CueFilePiece($last->text, $gap, $last->cue);
        }

        return $pieces;
    }

    #[\Override]
    public function time(int $ms, string $was): string
    {
        return CueTime::like(str_replace(',', '.', $was), $ms);
    }

    #[\Override]
    public function text(string $shown, ?CueFileCue $was, string $lineEnding): string
    {
        return str_replace("\n", $lineEnding, WebVttCueText::written($shown, $was->text ?? ''));
    }

    #[\Override]
    public function gap(string $lineEnding): string
    {
        return $lineEnding;
    }

    #[\Override]
    public function keepsStartOrder(): bool
    {
        return true;
    }

    #[\Override]
    public function number(int $number, string $lineEnding): ?string
    {
        return null;
    }

    /** The rows of a cue's text without those that hold only spaces, which part two cues of an SRT file. */
    public static function withoutBlankRows(string $body): string
    {
        return implode("\n", array_filter(explode("\n", $body), static fn(string $row): bool => trim($row, " \t") !== ''));
    }

    private static function isBlank(string $line): bool
    {
        return rtrim($line, "\r\n") === '';
    }

    /**
     * The pieces of one block, which is one cue, one block that is no cue, or a cue and the cues
     * that follow it with no blank line.
     *
     * @param non-empty-list<string> $block
     * @return non-empty-list<CueFilePiece>
     */
    private static function cut(array $block, bool $opensFile): array
    {
        $opensHeader = $opensFile && preg_match(self::HEADER, rtrim($block[0], "\r\n")) === 1;
        if (!$opensHeader && preg_match(self::NOT_A_CUE, rtrim($block[0], "\r\n")) === 1) {
            return [new CueFilePiece(implode('', $block))];
        }
        // Each cue starts at its timing line, or at the identifier above it: the first line of the
        // block, or a number, which is the one identifier a text line above cannot be taken for.
        $heads = [];
        foreach ($block as $index => $line) {
            if (($index === 0 && $opensHeader) || preg_match(self::TIMING, $line) !== 1) {
                continue;
            }
            $named = $index > 0 && !isset($heads[$index - 1])
                && (($index === 1 && !$opensHeader) || preg_match('/\A\s*\d+\s*\z/', $block[$index - 1]) === 1);
            $heads[$named ? $index - 1 : $index] = $index;
        }
        if ($heads === []) {
            return [new CueFilePiece(implode('', $block))];
        }
        $starts = array_keys($heads);
        $pieces = $starts[0] === 0 ? [] : [new CueFilePiece(implode('', array_slice($block, 0, $starts[0])))];
        foreach ($starts as $at => $start) {
            $pieces[] = self::cueOf(array_slice($block, $start, ($starts[$at + 1] ?? count($block)) - $start), $heads[$start] - $start);
        }

        return $pieces;
    }

    /** @param list<string> $lines */
    private static function cueOf(array $lines, int $timing): CueFilePiece
    {
        preg_match(self::TIMING, $lines[$timing], $time);
        $name = implode('', array_slice($lines, 0, $timing));
        $text = implode('', array_slice($lines, $timing + 1));
        $body = rtrim($text, "\r\n");
        $parts = [$name, $time[1] ?? '', $time[2] ?? '', $time[3] ?? '', $time[4] ?? '', $time[5] ?? '', $body, substr($text, strlen($body))];

        return new CueFilePiece(implode('', $lines), '', new CueFileCue(
            CueTime::toMs($time[2] ?? ''),
            CueTime::toMs($time[4] ?? ''),
            WebVttCueText::shown(str_replace(["\r\n", "\r"], "\n", $body)),
            $parts,
            2,
            4,
            6,
            0,
        ));
    }
}
