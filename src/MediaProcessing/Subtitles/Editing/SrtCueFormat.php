<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\CueTime;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;

/**
 * The cues of an SRT file, found by the pattern {@see SrtParsingRule} finds them by, so the Edit step
 * lists the cues every other step lists. Text before the first cue stands between the cues, and the
 * number above a timing line and the coordinates after it belong to the cue.
 *
 * A person sees each line of a cue without the spaces around it and without its empty lines, as the
 * parser gives it, and a cue they change is written so. Every other cue keeps its own bytes.
 */
final readonly class SrtCueFormat implements CueFileFormat
{
    /** What parts the arrow of a timing line a person typed as text, a character no player draws. */
    private const string WORD_JOINER = "\u{2060}";

    #[\Override]
    public function pieces(string $text, string $lineEnding): ?array
    {
        if (preg_match_all(SrtParsingRule::CUE, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        $pieces = [];
        $read = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            if ($at > $read) {
                $pieces[] = new CueFilePiece(substr($text, $read, $at - $read));
            }
            $read = $at + strlen($whole);
            $pieces[] = self::cueOf($whole, $at, $match);
        }
        if ($read < strlen($text)) {
            $pieces[] = new CueFilePiece(substr($text, $read));
        }

        return $pieces;
    }

    #[\Override]
    public function time(int $ms, string $was): string
    {
        return CueTime::like($was, $ms, withHours: true);
    }

    /**
     * A line a person typed that reads as a timing line keeps its signs and gets a character no player
     * draws in its arrow, because an SRT file has no other way to say that it is text.
     */
    #[\Override]
    public function text(string $shown, ?CueFileCue $was, string $lineEnding): string
    {
        $text = self::trimmed(str_replace(["\r\n", "\r"], "\n", $shown));
        $text = preg_replace_callback(
            '/' . CueTime::TIMES . '/',
            static fn(array $match): string => strtr($match[0], ['-->' => '--' . self::WORD_JOINER . '>', '~' => '~' . self::WORD_JOINER]),
            $text,
        ) ?? $text;

        return str_replace("\n", $lineEnding, $text);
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
    public function number(int $number, string $lineEnding): string
    {
        return $number . $lineEnding;
    }

    /**
     * One cue from the match of its whole lines, which start at `$at`.
     *
     * @param array<array{string, int}> $match
     */
    private static function cueOf(string $whole, int $at, array $match): CueFilePiece
    {
        $start = $match['Start'][1] - $at;
        $end = $match['End'][1] - $at;
        $textAt = $match['Text'][1] - $at;
        $afterStart = $start + strlen($match['Start'][0]);
        $afterEnd = $end + strlen($match['End'][0]);
        $text = $match['Text'][0];
        $rest = substr($whole, $textAt + strlen($text));
        if ($text !== '') {
            // The spaces after the last line of text are its own, and so is the end of that line. Every
            // line after it stands between this cue and the next.
            $spaces = strcspn($rest, "\r\n");
            $text .= substr($rest, 0, $spaces);
            $rest = substr($rest, $spaces);
        }
        $own = $text === '' ? 0 : (int) preg_match('/\A(?:\r\n|\r|\n)/', $rest, $ending) * strlen($ending[0] ?? '');
        $parts = [
            substr($whole, 0, $start),
            $match['Start'][0],
            substr($whole, $afterStart, $end - $afterStart),
            $match['End'][0],
            substr($whole, $afterEnd, $textAt - $afterEnd),
            $text,
            substr($rest, 0, $own),
        ];

        return new CueFilePiece(implode('', $parts), substr($rest, $own), new CueFileCue(
            CueTime::toMs($match['Start'][0]),
            CueTime::toMs($match['End'][0]),
            self::trimmed(str_replace(['--' . self::WORD_JOINER . '>', '~' . self::WORD_JOINER], ['-->', '~'], str_replace(["\r\n", "\r"], "\n", $text))),
            $parts,
            1,
            3,
            5,
            0,
        ));
    }

    private static function trimmed(string $text): string
    {
        return implode("\n", array_filter(array_map(mb_trim(...), explode("\n", $text)), static fn(string $line): bool => $line !== ''));
    }
}
