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
    public function pieces(string $text, string $lineEnding): array
    {
        $pieces = [];
        $between = '';
        $inEvents = false;
        $fields = self::DEFAULT_FIELDS;
        foreach (preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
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
                $pieces[] = new CueFilePiece($between);
                $between = '';
            }
            $pieces[] = new CueFilePiece($line, '', $cue);
        }
        if ($between !== '') {
            $pieces[] = new CueFilePiece($between);
        }

        return $pieces;
    }

    #[\Override]
    public function time(int $ms, string $was): string
    {
        return CueTime::ofEvent(max(0, (int) round($ms / 10)));
    }

    /** Each line of the cue is joined to the next by `\N`, and an SRT italic tag becomes the override tag. */
    #[\Override]
    public function text(string $shown, string $before, string $lineEnding): string
    {
        $text = str_replace(["\r\n", "\r", "\n"], '\N', trim($shown, "\r\n"));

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
