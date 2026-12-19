<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\CueTime;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * Rewrites the cue times of an SRT, WebVTT, ASS or SSA text by a {@see SubtitleSyncChange}
 * and leaves every other byte as it was.
 *
 * Each cue moves by the part of the change that covers its line, where lines are numbered from 1
 * in file order: each timing line of SRT or WebVTT, and each Dialogue or Comment event of ASS or
 * SSA. A line no part covers is taken out, unless the change placed it as a kept line with no
 * place between the lines around it, which keeps its own times. Where one part ends and the next
 * begins, a line of the earlier part that would run past the start of the later part's first line
 * ends there, so the written file never overlaps a join. Where parts cross, so a line starts at
 * or after a line of a later part, or a run of kept lines with no place in the video runs past the
 * next part's first line, the lines keep their times and an SRT or WebVTT file holds its cues in
 * the order they start, numbered again in SRT, because a player shows the lines of a
 * file in the order it lists them. An ASS or SSA file keeps its events in their order, because a
 * player sorts them by their times.
 *
 * The times on an SRT or WebVTT timing line, the timestamps inside a WebVTT cue's text, and the
 * Start and End fields of an ASS event change. A speed also scales the lengths an ASS event's
 * override tags hold. The words, the styling, the cue settings, the line endings, and the byte
 * order mark stay. A UTF-16 or UTF-32 text with a byte order mark is decoded and written back in
 * its own encoding. A removed cue takes only its own lines, and an SRT file then numbers its
 * cues again. ASS times round to 10 ms.
 */
final class SubtitleRetimer
{
    /** The reason a track with no cue timing is left as it is. */
    public const string NO_TIMING = 'No cue timing';

    /** The reason a track the sync would empty is left as it is. */
    public const string EVERY_CUE_REMOVED = 'Would lose every cue';

    /** The first line of the failure for a result that keeps too few cues. */
    public const string TOO_MANY_REMOVED = 'The sync would remove too many cues';

    /**
     * A timing line, joined by the arrow or by a tilde as {@see CueTime::TIMES} reads them, so a
     * tilde joins two times only on a line of their own. A mark before the first time, such as a
     * direction mark, stays with it.
     */
    private const string TIMING_LINE = '/^(?|(\D*?)(' . CueTime::PATTERN . ')([ \t]*-->[ \t]*)(' . CueTime::PATTERN . ')(.*)'
        . '|()(' . CueTime::PATTERN . ')([ \t]*~[ \t]*)(' . CueTime::PATTERN . ')([ \t]*))$/';

    /** A timestamp inside a WebVTT cue's text, which shows the words after it from that time on. */
    private const string VTT_TIMESTAMP = '/<((?:\d+:)?\d{2}:\d{2}\.\d{3})>/';

    private const string CUE_NUMBER = '/^(\s*)\d+(\s*)$/';

    /**
     * The byte order marks this reads past, longest first, with the encoding each names. A
     * UTF-8 text is read as it is.
     */
    private const array BYTE_ORDER_MARKS = [
        "\xEF\xBB\xBF" => '',
        "\xFF\xFE\x00\x00" => 'UTF-32LE',
        "\x00\x00\xFE\xFF" => 'UTF-32BE',
        "\xFF\xFE" => 'UTF-16LE',
        "\xFE\xFF" => 'UTF-16BE',
    ];

    /** An override tag of an ASS event that holds a length or a time inside the event. */
    private const string ASS_TIMED_TAG = '/\\\\(?:(?<karaoke>k[fot]?)\s*(?<length>\d+(?:\.\d+)?)|(?<call>t|move|fade?)\((?<arguments>[^()\\\\}]*))/i';

    /** The ASS event fields before the text, used when the file names no Format line. */
    private const array DEFAULT_EVENT_FIELDS = ['layer', 'start', 'end', 'style', 'name', 'marginl', 'marginr', 'marginv', 'effect', 'text'];

    /** Whether this retimes a file of this extension. */
    public static function canRetime(string $extension): bool
    {
        return SubtitleFormat::fromExtension($extension)->canRetime();
    }

    /**
     * The text with every cue time changed, or a failure for a format it does not read and
     * for a text with no cue timing.
     *
     * @return Result<SubtitleRetiming>
     */
    public function retime(string $text, string $extension, SubtitleSyncChange $change): Result
    {
        $format = strtolower(ltrim($extension, '.'));
        if (!self::canRetime($format)) {
            return Result::invalidFileExtensionFailure(NameMark::fromStars('*Basic Sync* reads SRT, WebVTT, ASS, and SSA subtitles only.'));
        }
        [$body, $mark, $encoding] = self::decode($text);
        $lines = self::lines($body);
        $retimed = in_array($format, ['ass', 'ssa'], true)
            ? self::retimeEvents($lines, $change)
            : self::retimeCues($lines, $change, $format === 'srt');
        if ($retimed->isFailure()) {
            return $retimed;
        }
        [$lines, $cues, $dropped, $clamped, $takenOut] = $retimed->getValue();
        if ($cues === 0) {
            return Result::parsingFailure('The subtitle holds no cue timing.', LogLevel::Notice);
        }
        $written = '';
        foreach ($lines as [$line, $end]) {
            $written .= $line . $end;
        }

        return Result::successWithObject(
            new SubtitleRetiming(self::encode($written, $mark, $encoding), $cues, $dropped, $clamped, $takenOut),
            'Retimed ' . $cues . ' cues.',
            LogLevel::Debug,
        );
    }

    /**
     * What a track rewrite takes from a retime: the text to write, a no-op for a track with
     * no cue timing and for one that would keep no cue, or a failure, which a result that
     * loses too many of its cues is.
     *
     * @param Result<SubtitleRetiming> $retimed
     * @return Result<string>
     */
    public static function trackResult(Result $retimed): Result
    {
        if ($retimed->isParsingFailure()) {
            return Result::noOp(self::NO_TIMING, LogLevel::Verbose);
        }
        if ($retimed->isFailure()) {
            return Result::parsingFailure('Could not sync the subtitle track')->withCause($retimed);
        }
        if ($retimed->getValue()->keepsNoCue()) {
            return Result::noOp(self::EVERY_CUE_REMOVED, LogLevel::Verbose);
        }
        $loss = $retimed->getValue()->refusal();

        return $loss === null
            ? Result::successWithString($retimed->getValue()->text)
            : Result::invalidArgumentFailure(self::TOO_MANY_REMOVED . "\n" . $loss, LogLevel::Error);
    }

    /**
     * Retimes the timing lines of SRT or WebVTT. A removed cue takes the lines
     * {@see cueBlock()} gives it.
     *
     * @param list<array{string, string}> $lines
     * @return Result<array{list<array{string, string}>, int, int, int, list<int>}> The lines, the
     *         count of cues, of removed cues, and of cues that start at zero, and the numbers of
     *         the lines the change takes out.
     */
    private static function retimeCues(array $lines, SubtitleSyncChange $change, bool $srt): Result
    {
        $timings = [];
        foreach ($lines as $index => [$line]) {
            if (preg_match(self::TIMING_LINE, $line, $match) === 1) {
                $timings[] = [$index, $match];
            }
        }
        $times = $partOf = [];
        $takenOut = [];
        foreach ($timings as $at => [, $match]) {
            $number = $at + 1;
            $part = $change->partIndexOf($number);
            if ($change->takesOut($number)) {
                $takenOut[] = $number;
                continue;
            }
            $cue = $change->cueTimes(self::readTime($match[2]), self::readTime($match[4]), $number);
            if ($cue !== null) {
                $times[$number] = $cue;
                // A line held at the start of the video is no line of its part's stretch, so its
                // start makes no join that would end the lines of an earlier part there.
                if ($part !== null && !$change->isHeldAtStart($number)) {
                    $partOf[$number] = $part;
                }
            }
        }
        [$times, $crossed] = self::joined($times, $partOf);
        // A run of lines kept with no place in the video plays one line after another, so it can
        // run past the next part's first line without any part crossing another, and a line held
        // at the start can start before a line above it.
        $crossed = $crossed || ($change->placed !== [] || $change->atStart !== []) && self::startsOutOfOrder($times);

        $dropped = $clamped = 0;
        $removed = [];
        foreach ($timings as $at => [$index, $match]) {
            $number = $at + 1;
            [$first, $last] = self::cueBlock($lines, $index, $timings[$at + 1][0] ?? null, $srt);
            if (!isset($times[$number])) {
                $dropped++;
                $removed += array_fill_keys(range($first, $last), true);
                continue;
            }
            [$start, $finish] = $times[$number];
            $clamped += $change->timeOf(self::readTime($match[2]), $number) < 0 ? 1 : 0;
            $lines[$index] = [
                $match[1] . self::writeTime($start, $match[2], $srt) . $match[3] . self::writeTime($finish, $match[4], $srt) . $match[5],
                $lines[$index][1],
            ];
            for ($text = $index + 1; !$srt && $text <= $last; $text++) {
                $lines[$text] = [self::retimeVttText($lines[$text][0], $change, $number), $lines[$text][1]];
            }
        }
        if ($removed !== []) {
            $lines = array_values(array_filter($lines, static fn(int $index): bool => !isset($removed[$index]), ARRAY_FILTER_USE_KEY));
        }
        if ($crossed) {
            $lines = self::inStartOrder($lines, $srt);
        }
        if ($srt && ($removed !== [] || $crossed)) {
            $lines = self::renumber($lines);
        }

        return Result::successWithArray([$lines, count($timings), $dropped, $clamped, $takenOut]);
    }

    /**
     * The kept lines' times with every join made safe: a line of one part that would run past the
     * earliest start of a later part ends at that start. A line that itself starts there or later
     * crosses the later part and keeps its times, and the second value says whether any line
     * does, so the lines are written in the order they start. A change of one part has no join,
     * so its lines keep the overlaps they had, and so does a line kept with no place between the
     * lines around it, which has no part here, because {@see SubtitleSyncChange::keeping()} placed
     * it in order and it keeps its length on purpose.
     *
     * @param array<int, array{int, int}> $times Each kept line's start and end, by its number.
     * @param array<int, int> $partOf Each kept line's part, by its number, which a placed line has none of.
     * @return array{array<int, array{int, int}>, bool}
     */
    private static function joined(array $times, array $partOf): array
    {
        $earliest = [];
        foreach ($times as $line => [$start]) {
            if (!isset($partOf[$line])) {
                continue;
            }
            $part = $partOf[$line];
            if (!isset($earliest[$part]) || $start < $earliest[$part]) {
                $earliest[$part] = $start;
            }
        }
        krsort($earliest);
        $after = [];
        $soonest = null;
        foreach ($earliest as $part => $first) {
            $after[$part] = $soonest;
            if ($soonest === null || $first < $soonest) {
                $soonest = $first;
            }
        }
        $crossed = false;
        foreach ($times as $line => [$start, $end]) {
            if (!isset($partOf[$line])) {
                continue;
            }
            $limit = $after[$partOf[$line]];
            if ($limit === null || $end <= $limit) {
                continue;
            }
            if ($start >= $limit) {
                $crossed = true;
                continue;
            }
            $times[$line][1] = $limit;
        }

        return [$times, $crossed];
    }

    /**
     * Whether a kept line starts before a line the file lists above it.
     *
     * @param array<int, array{int, int}> $times Each kept line's start and end, by its number.
     */
    private static function startsOutOfOrder(array $times): bool
    {
        ksort($times);
        $latest = PHP_INT_MIN;
        foreach ($times as [$start]) {
            if ($start < $latest) {
                return true;
            }
            $latest = $start;
        }

        return false;
    }

    /**
     * The lines of an SRT or WebVTT file with its cues in the order they start. Each cue moves
     * with the lines up to the next cue, as a WebVTT note after it, and the lines before the first
     * cue, as the WebVTT header, stay first. Every cue but the last ends with a blank line, and the
     * file ends as it did.
     *
     * @param list<array{string, string}> $lines
     * @return list<array{string, string}>
     */
    private static function inStartOrder(array $lines, bool $srt): array
    {
        $heads = [];
        foreach ($lines as $index => [$line]) {
            if (preg_match(self::TIMING_LINE, $line, $match) === 1) {
                $heads[] = [self::cueHead($lines, $index, $srt), self::readTime($match[2])];
            }
        }
        if (count($heads) < 2) {
            return $lines;
        }
        $eol = "\n";
        foreach ($lines as [, $end]) {
            if ($end !== '') {
                $eol = $end;
                break;
            }
        }
        $blocks = [];
        foreach ($heads as $i => [$head, $start]) {
            $block = array_slice($lines, $head, ($heads[$i + 1][0] ?? count($lines)) - $head);
            $gap = [];
            while ($block !== [] && trim($block[count($block) - 1][0]) === '') {
                array_unshift($gap, array_pop($block));
            }
            if ($block !== [] && $block[count($block) - 1][1] === '') {
                $block[count($block) - 1][1] = $eol;
            }
            $blocks[] = ['lines' => $block, 'gap' => $gap, 'start' => $start, 'at' => $i];
        }
        $ending = $blocks[count($blocks) - 1]['gap'];
        $bare = $ending === [] && ($lines[count($lines) - 1][1] ?? '') === '';
        usort($blocks, static fn(array $a, array $b): int => [$a['start'], $a['at']] <=> [$b['start'], $b['at']]);
        $sorted = array_slice($lines, 0, $heads[0][0]);
        foreach ($blocks as $i => $block) {
            $last = $i === count($blocks) - 1;
            $gap = $last ? $ending : ($block['gap'] === [] || $block['gap'] === [['', '']] ? [['', $eol]] : $block['gap']);
            array_push($sorted, ...$block['lines'], ...$gap);
        }
        $final = array_pop($sorted);
        if ($final !== null) {
            // A file that ended with no line break still does.
            $sorted[] = [$final[0], $bare ? '' : $final[1]];
        }

        return $sorted;
    }

    /**
     * The first and last line of one cue, with no line of another cue. An SRT cue starts at its
     * number and holds every line before the next cue. A WebVTT cue starts at its identifier
     * and ends with its blank line, because a note can follow.
     *
     * @param list<array{string, string}> $lines
     * @param int|null $next the next cue's timing line
     * @return array{int, int}
     */
    private static function cueBlock(array $lines, int $timing, ?int $next, bool $srt): array
    {
        $end = $next === null ? count($lines) : self::cueHead($lines, $next, $srt);
        $last = $timing;
        while ($last + 1 < $end && ($srt || trim($lines[$last][0]) !== '')) {
            $last++;
        }

        return [self::cueHead($lines, $timing, $srt), $last];
    }

    /**
     * The line a cue starts at: its number, its WebVTT identifier, or its timing line. A text
     * line right above the timing line belongs to the cue before it unless it is a number, or
     * an identifier after a blank line.
     *
     * @param list<array{string, string}> $lines
     */
    private static function cueHead(array $lines, int $timing, bool $srt): int
    {
        $above = $timing - 1;
        while ($srt && $above > 0 && trim($lines[$above][0]) === '') {
            $above--;
        }
        if ($above < 0) {
            return $timing;
        }
        $isNumber = preg_match(self::CUE_NUMBER, $lines[$above][0]) === 1;
        $isIdentifier = !$srt && $above > 0 && trim($lines[$above][0]) !== '' && trim($lines[$above - 1][0]) === '';

        return $isNumber || $isIdentifier ? $above : $timing;
    }

    /** One line of a WebVTT cue's text with its timestamps retimed by the cue's part, none of them before zero. */
    private static function retimeVttText(string $line, SubtitleSyncChange $change, int $cue): string
    {
        return preg_replace_callback(
            self::VTT_TIMESTAMP,
            static fn(array $match): string => '<' . self::writeTime(max(0, (int) $change->timeOf(self::readTime($match[1]), $cue)), $match[1], false) . '>',
            $line,
        ) ?? $line;
    }

    /**
     * Numbers the SRT cues from 1 again, on each number line right before a timing line.
     *
     * @param list<array{string, string}> $lines
     * @return list<array{string, string}>
     */
    private static function renumber(array $lines): array
    {
        $number = 0;
        foreach ($lines as $index => [$line]) {
            if ($index === 0 || preg_match(self::TIMING_LINE, $line) !== 1) {
                continue;
            }
            $number++;
            [$previous, $end] = $lines[$index - 1];
            if (preg_match(self::CUE_NUMBER, $previous, $match) === 1) {
                $lines[$index - 1] = [$match[1] . $number . $match[2], $end];
            }
        }

        return $lines;
    }

    /**
     * Retimes the Start and End fields of the Dialogue and Comment lines of an ASS or SSA
     * `[Events]` section. Both are numbered as lines, and only Dialogue lines count as cues. An
     * event whose times cannot be read stays as it is unless the change takes its line out.
     *
     * @param list<array{string, string}> $lines
     * @return Result<array{list<array{string, string}>, int, int, int, list<int>}> The lines, the
     *         count of cues, of removed cues, and of cues that start at zero, and the numbers of
     *         the lines the change takes out.
     */
    private static function retimeEvents(array $lines, SubtitleSyncChange $change): Result
    {
        $events = [];
        $section = '';
        $fields = self::DEFAULT_EVENT_FIELDS;
        foreach ($lines as $index => [$line]) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '[')) {
                $section = strtolower($trimmed);
            } elseif ($section === '[events]' && preg_match('/^format\s*:(.*)$/i', $trimmed, $format) === 1) {
                $fields = array_map(static fn(string $field): string => strtolower(trim($field)), explode(',', $format[1]));
            } elseif ($section === '[events]' && preg_match('/^(\s*(dialogue|comment)\s*:)(.*)$/i', $line, $event) === 1) {
                $events[] = [
                    'index' => $index,
                    'key' => $event[1],
                    'dialogue' => strtolower($event[2]) === 'dialogue',
                    'read' => self::readEvent($event[3], $fields),
                ];
            }
        }

        $times = $partOf = [];
        $takenOut = [];
        foreach ($events as $at => $event) {
            $number = $at + 1;
            $part = $change->partIndexOf($number);
            if ($change->takesOut($number)) {
                $takenOut[] = $number;
                continue;
            }
            $read = $event['read'];
            $cue = $read === null ? null : $change->cueTimes($read['startMs'], $read['endMs'], $number, hundredths: true);
            if ($cue !== null) {
                $times[$number] = $cue;
                if ($part !== null && !$change->isHeldAtStart($number)) {
                    $partOf[$number] = $part;
                }
            }
        }
        // A player sorts the events of an ASS file by their times, so crossing parts leave
        // the events in their order.
        [$times] = self::joined($times, $partOf);

        $cues = $dropped = $clamped = 0;
        $removed = [];
        $out = array_flip($takenOut);
        foreach ($events as $at => $event) {
            $number = $at + 1;
            $read = $event['read'];
            $cues += $event['dialogue'] && $read !== null ? 1 : 0;
            if ($read === null || !isset($times[$number])) {
                if ($read !== null || isset($out[$number])) {
                    $dropped += $event['dialogue'] && $read !== null ? 1 : 0;
                    $removed[$event['index']] = true;
                }
                continue;
            }
            $part = $change->partOf($number);
            $clamped += $event['dialogue'] && $change->timeOf($read['startMs'], $number) < 0 ? 1 : 0;
            $lines[$event['index']] = [$event['key'] . self::writeEvent($read, $times[$number], $part === null ? 1.0 : $part->factor), $lines[$event['index']][1]];
        }
        $kept = array_values(array_filter($lines, static fn(int $index): bool => !isset($removed[$index]), ARRAY_FILTER_USE_KEY));

        return Result::successWithArray([$kept, $cues, $dropped, $clamped, $takenOut]);
    }

    /**
     * One event's fields with where its Start and End sit, and both times in milliseconds, or
     * null when the line holds no readable times.
     *
     * @param list<string> $fields
     * @return array{parts: list<string>, startAt: int, endAt: int, textAt: int|false, start: array<int, string>, end: array<int, string>, startMs: int, endMs: int}|null
     */
    private static function readEvent(string $values, array $fields): ?array
    {
        $startAt = array_search('start', $fields, true);
        $endAt = array_search('end', $fields, true);
        $parts = explode(',', $values, max(1, count($fields)));
        if ($startAt === false || $endAt === false || !isset($parts[$startAt], $parts[$endAt])) {
            return null;
        }
        $pattern = '/^(\s*)(\d+:\d{1,2}:\d{1,2}[.:]\d{1,3})(\s*)$/';
        if (preg_match($pattern, $parts[$startAt], $start) !== 1 || preg_match($pattern, $parts[$endAt], $finish) !== 1) {
            return null;
        }

        return [
            'parts' => $parts,
            'startAt' => $startAt,
            'endAt' => $endAt,
            'textAt' => array_search('text', $fields, true),
            'start' => $start,
            'end' => $finish,
            'startMs' => self::readTime($start[2]),
            'endMs' => self::readTime($finish[2]),
        ];
    }

    /**
     * An event's fields with its new Start and End, and the lengths in its text scaled by its
     * part's factor.
     *
     * @param array{parts: list<string>, startAt: int, endAt: int, textAt: int|false, start: array<int, string>, end: array<int, string>, startMs: int, endMs: int} $read
     * @param array{int, int} $times
     */
    private static function writeEvent(array $read, array $times, float $factor): string
    {
        $parts = $read['parts'];
        $parts[$read['startAt']] = $read['start'][1] . self::assTime(intdiv($times[0], 10)) . $read['start'][3];
        $parts[$read['endAt']] = $read['end'][1] . self::assTime(intdiv($times[1], 10)) . $read['end'][3];
        $textAt = $read['textAt'];
        // An event at zero, as an ASS template comment is, stays there with its text.
        if ($textAt !== false && isset($parts[$textAt]) && $times[1] > 0) {
            $parts[$textAt] = self::scaleOverrides($parts[$textAt], $factor);
        }

        return implode(',', $parts);
    }

    /**
     * An ASS event's text with the lengths in its override blocks scaled by the speed: `\k`,
     * `\kf`, `\ko`, and `\kt` in hundredths, and the times of `\t`, `\move`, `\fad`, and
     * `\fade` in milliseconds. Karaoke lengths round as a running total, so a long line keeps
     * its length.
     */
    private static function scaleOverrides(string $text, float $factor): string
    {
        if (abs($factor - 1.0) < 1e-9) {
            return $text;
        }
        $sung = 0.0;

        return preg_replace_callback(
            '/\{[^}]*\}/',
            static function (array $block) use ($factor, &$sung): string {
                return preg_replace_callback(self::ASS_TIMED_TAG, static function (array $tag) use ($factor, &$sung): string {
                    $call = $tag['call'] ?? '';
                    if ($call !== '') {
                        return '\\' . $call . '(' . self::scaleArguments(strtolower($call), $tag['arguments'] ?? '', $factor);
                    }
                    $length = (float) $tag['length'];
                    $scaled = (int) round($length * $factor);
                    if (strtolower($tag['karaoke']) !== 'kt') {
                        $scaled = (int) round(($sung + $length) * $factor) - (int) round($sung * $factor);
                        $sung += $length;
                    }

                    return substr($tag[0], 0, -strlen($tag['length'])) . $scaled;
                }, $block[0]) ?? $block[0];
            },
            $text,
        ) ?? $text;
    }

    /**
     * The arguments of a timed ASS tag with the times among them scaled. `\t` holds two times
     * first when it names more than an acceleration, `\move` holds them last of six, and a fade
     * holds two times, or three opacities and four times.
     */
    private static function scaleArguments(string $tag, string $arguments, float $factor): string
    {
        $parts = explode(',', $arguments);
        $times = match (true) {
            $tag === 't' && count($parts) >= 3 => [0, 1],
            $tag === 'move' && count($parts) === 6 => [4, 5],
            str_starts_with($tag, 'fad') && count($parts) === 2 => [0, 1],
            str_starts_with($tag, 'fad') && count($parts) === 7 => [3, 4, 5, 6],
            default => [],
        };
        foreach ($times as $at) {
            $parts[$at] = preg_replace_callback(
                '/\A(\s*)(-?\d+(?:\.\d+)?)(\s*)\z/',
                static fn(array $time): string => $time[1] . (int) round((float) $time[2] * $factor) . $time[3],
                $parts[$at],
            ) ?? $parts[$at];
        }

        return implode(',', $parts);
    }

    /** A time as `H:MM:SS.cc`, from hundredths of a second. */
    private static function assTime(int $centiseconds): string
    {
        return sprintf(
            '%d:%02d:%02d.%02d',
            intdiv($centiseconds, 360_000),
            intdiv($centiseconds, 6_000) % 60,
            intdiv($centiseconds, 100) % 60,
            $centiseconds % 100,
        );
    }

    /**
     * A time as SRT or WebVTT writes it, with the fraction separator `$was` used. SRT always
     * writes the hours, and WebVTT writes them when `$was` had them or the time needs them.
     */
    private static function writeTime(int $ms, string $was, bool $srt): string
    {
        $separator = str_contains($was, ',') ? ',' : '.';
        $hours = intdiv($ms, 3_600_000);
        $rest = sprintf('%02d:%02d%s%03d', intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $separator, $ms % 1000);

        return $srt || $hours > 0 || substr_count($was, ':') === 2 ? sprintf('%02d:', $hours) . $rest : $rest;
    }

    /** A time in milliseconds, from `H:MM:SS,mmm`, `MM:SS.mmm` or a shorter fraction, where `,50` is 500 ms. */
    private static function readTime(string $time): int
    {
        $parts = preg_split('/[:,.]/', trim($time)) ?: [];
        $fraction = (int) str_pad((string) array_pop($parts), 3, '0');
        $seconds = 0;
        foreach ($parts as $part) {
            $seconds = $seconds * 60 + (int) $part;
        }

        return $seconds * 1000 + $fraction;
    }

    /**
     * The text split into lines, each with the line ending it had.
     *
     * @return list<array{string, string}>
     */
    private static function lines(string $text): array
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $lines = [];
        for ($index = 0; $index < count($parts); $index += 2) {
            $lines[] = [$parts[$index], $parts[$index + 1] ?? ''];
        }

        return $lines;
    }

    /**
     * The text without its byte order mark, as UTF-8 or its own single-byte encoding, the
     * mark, and the encoding the mark names, which is empty for UTF-8.
     *
     * @return array{string, string, string}
     */
    private static function decode(string $text): array
    {
        foreach (self::BYTE_ORDER_MARKS as $mark => $encoding) {
            if (str_starts_with($text, $mark)) {
                $body = substr($text, strlen($mark));

                return [$encoding === '' ? $body : mb_convert_encoding($body, 'UTF-8', $encoding), $mark, $encoding];
            }
        }

        return [$text, '', ''];
    }

    private static function encode(string $text, string $mark, string $encoding): string
    {
        return $mark . ($encoding === '' ? $text : mb_convert_encoding($text, $encoding, 'UTF-8'));
    }
}
