<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\CueTime;

/**
 * The events of an ASS or SSA file as cues. The two formats write an event alike and differ in the
 * first field, the script type, and the styles, all of which stay as the file has them. Every row
 * of `[Events]` that names an event is a cue, a Comment among them, and a row whose times cannot be
 * read stays as it is.
 */
final readonly class EventCueFormat implements CueFileFormat
{
    /** The event fields of a file that names none, where the first field is Layer in ASS and Marked in SSA. */
    private const array DEFAULT_FIELDS = ['layer', 'start', 'end', 'style', 'name', 'marginl', 'marginr', 'marginv', 'effect', 'text'];

    private const string EVENT = '/\A(\s*[A-Za-z]+[ \t]*:[ \t]*)([^\r\n]*)([\r\n]*)\z/';

    private const string TIME = '/\A(\s*)(\d+:\d{1,2}:\d{1,2}[.:,]\d{1,3})(\s*)\z/';

    #[\Override]
    public function pieces(string $text, string $lineEnding): \Generator
    {
        $between = '';
        $inEvents = false;
        $fields = self::DEFAULT_FIELDS;
        foreach (self::lines($text) as $line) {
            $trimmed = trim($line);
            $cue = null;
            if (str_starts_with($trimmed, '[')) {
                $inEvents = strtolower($trimmed) === '[events]';
            } elseif ($inEvents && preg_match('/\Aformat[ \t]*:(.*)\z/i', $trimmed, $format) === 1) {
                $fields = array_map(static fn(string $field): string => strtolower(trim($field)), explode(',', $format[1]));
            } elseif ($inEvents) {
                $cue = self::cueOf($line, $fields);
            }
            if ($cue === null) {
                $between .= $line;
                continue;
            }
            if ($between !== '') {
                yield new CueFilePiece($between);
                $between = '';
            }
            yield new CueFilePiece($line, '', $cue);
        }
        if ($between !== '') {
            yield new CueFilePiece($between);
        }
    }

    #[\Override]
    public function time(int $ms, string $was): string
    {
        return CueTime::ofEvent(max(0, (int) round($ms / 10)));
    }

    /**
     * Each line of the cue is joined to the next by the break the cue had there, and by `\N` where the
     * person made the break, because a player shows `\n`, the soft break, as a space unless the file's
     * wrap style says otherwise. An SRT italic tag becomes the override tag.
     */
    #[\Override]
    public function text(string $shown, ?CueFileCue $was, string $lineEnding): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $shown));
        $breaks = [];
        $before = [''];
        if ($was !== null) {
            $before = explode("\n", $was->text);
            preg_match_all('/\\\\[Nn]/', $was->parts[$was->textAt], $found);
            $breaks = $found[0];
        }
        // An empty line at either end of a cue is the person's own only where the cue had one, which
        // lifts the text off the edge of the picture.
        while (count($lines) > 1 && $lines[0] === '' && $before[0] !== '') {
            array_shift($lines);
        }
        while (count($lines) > 1 && array_last($lines) === '' && array_last($before) !== '') {
            array_pop($lines);
        }
        $text = $lines[0];
        $change = count($lines) - count($before);
        foreach (array_slice($lines, 1) as $index => $line) {
            $isSameFromStart = $change === 0 || array_slice($lines, 0, $index + 1) === array_slice($before, 0, $index + 1);
            $isSameToEnd = array_slice($lines, $index + 1) === array_slice($before, $index + 1 - $change);
            $text .= match (true) {
                $isSameFromStart => $breaks[$index] ?? '\N',
                $isSameToEnd => $breaks[$index - $change] ?? '\N',
                default => '\N',
            } . $line;
        }

        return preg_replace('/<i>(.*?)<\/i>/', '{\i1}\1{\i0}', $text) ?? $text;
    }

    #[\Override]
    public function gap(string $lineEnding): string
    {
        return '';
    }

    #[\Override]
    public function keepsStartOrder(): bool
    {
        return false;
    }

    #[\Override]
    public function number(int $number, string $lineEnding): ?string
    {
        return null;
    }

    /**
     * The lines of the text, each with its own ending.
     *
     * @return \Generator<int, string>
     */
    private static function lines(string $text): \Generator
    {
        for ($at = 0, $end = strlen($text); $at < $end; $at += strlen($line)) {
            $line = substr($text, $at, strcspn($text, "\r\n", $at));
            $line .= substr($text, $at + strlen($line), ($text[$at + strlen($line)] ?? '') === "\r" && ($text[$at + strlen($line) + 1] ?? '') === "\n" ? 2 : 1);
            yield $line;
        }
    }

    /** @param list<string> $fields */
    private static function cueOf(string $line, array $fields): ?CueFileCue
    {
        $start = array_search('start', $fields, true);
        $end = array_search('end', $fields, true);
        $text = array_search('text', $fields, true);
        if ($start === false || $end === false || $text === false || $start > $text || $end > $text || preg_match(self::EVENT, $line, $event) !== 1) {
            return null;
        }
        $values = explode(',', $event[2], $text + 1);
        if (count($values) < $text + 1
            || preg_match(self::TIME, $values[$start], $from) !== 1
            || preg_match(self::TIME, $values[$end], $to) !== 1) {
            return null;
        }
        // The fields are cut apart, with the spaces around each time apart from the time.
        $parts = [$event[1]];
        $at = [];
        foreach ($values as $index => $value) {
            $parts[] = $index === 0 ? '' : ',';
            if ($index === $start || $index === $end) {
                $time = $index === $start ? $from : $to;
                $parts[] = $time[1];
                $at[$index] = count($parts);
                array_push($parts, $time[2], $time[3]);
                continue;
            }
            $at[$index] = count($parts);
            $parts[] = $value;
        }
        $parts[] = $event[3];

        return new CueFileCue(
            CueTime::toMs(self::withPoint($from[2])),
            CueTime::toMs(self::withPoint($to[2])),
            str_replace(['\N', '\n'], "\n", $values[$text]),
            $parts,
            $at[$start],
            $at[$end],
            $at[$text],
            isShown: stripos(ltrim($event[1]), 'comment') !== 0,
        );
    }

    /** The time with a point before its hundredths, which some files write as a third colon. */
    private static function withPoint(string $time): string
    {
        return preg_replace('/[:,](\d+)\z/', '.$1', $time) ?? $time;
    }
}
