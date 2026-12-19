<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Utils\NameMark;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;

/**
 * A timing change of a subtitle as a list of parts, each a list of its lines whose times are
 * multiplied by the part's factor and then moved by its offset. A line that no part covers is
 * taken out.
 *
 * Basic Sync's one offset and one speed is the change of one part that covers every line, so
 * every caller reads the same parts whether the change has one or several. A change in several
 * parts is what a sync against the speech finds when the video was cut differently from the copy
 * the subtitle was timed for: each stretch moves by its own shift, and the lines of a scene the
 * video lacks are taken out. {@see takenOut()} lists them by number, for the person who checks
 * the sync before it is written.
 *
 * The speed works from the start of the video, so an offset is in the video's time. A time that
 * comes out before zero is clamped by {@see SubtitleRetimer}, which also keeps a line moved across
 * a join from overlapping the next part.
 */
final readonly class SubtitleSyncChange
{
    /** The largest offset either way, ten hours in milliseconds. */
    public const int MAX_OFFSET_MS = 36_000_000;

    public const float MIN_FACTOR = 0.5;

    public const float MAX_FACTOR = 2.0;

    /** The least time a held line shows for, unless its own length is shorter, so a person can read it. */
    private const int HELD_LINE_MIN_MS = 1_000;

    /**
     * @param non-empty-list<SubtitleSyncPart> $parts In the order of the stretches of the video
     *        they move, with no line in two parts.
     * @param SubtitleSpeed $speed The speed Basic Sync chose, which names the factor of a change
     *        of one part in its description.
     * @param int|null $untilMs Where a cut ends the subtitle, in its own time before the change,
     *        or null when nothing ends it. {@see window()} sets it.
     * @param array<int, SubtitleSyncPart> $placed The kept lines that no part of `$parts` covers,
     *        each by its number with a part of its own line: one that has no place between the
     *        lines around it, which {@see keeping()} places after the line before it, and one held
     *        at the start, which `$atStart` also names. No join is made at them and no line of a
     *        part ends where they start.
     * @param array<int, array{int, int}> $atStart The kept lines that the change would end at or
     *        before the start of the video, by number, each with the start and end in milliseconds
     *        that {@see keeping()} holds it at instead of taking it out.
     */
    private function __construct(
        public array $parts,
        private SubtitleSpeed $speed,
        public ?int $untilMs = null,
        public array $placed = [],
        public array $atStart = [],
    ) {}

    /**
     * The change these option values describe, one part over every line, or why they describe
     * none.
     *
     * @return Result<self>
     */
    public static function fromValues(mixed $offsetMs, mixed $speed, mixed $customFactor): Result
    {
        $offset = Cast::toInt($offsetMs);
        $chosen = SubtitleSpeed::tryFrom(strtolower(trim(Cast::toString($speed))));
        if ($chosen === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('The speed is not one *Basic Sync* knows.'));
        }
        if (abs($offset) > self::MAX_OFFSET_MS) {
            return Result::invalidArgumentFailure('The offset is more than ten hours.');
        }
        $factor = $chosen->factor(Cast::toFloat($customFactor));
        if (!self::factorFits($factor)) {
            return Result::invalidArgumentFailure('The custom speed factor is outside 0.5 to 2.');
        }

        return Result::successWithObject(new self([SubtitleSyncPart::everyLine($factor, $offset)], $chosen));
    }

    /**
     * The change these parts describe, or why they describe none: each part lists at least one
     * line, its lines run in the order of the file from line 1 on, no line is in two parts, only
     * one part may run through the end of the file and then after every line another part lists,
     * and each keeps its offset within ten hours and its factor within 0.5 to 2. The parts keep
     * the order they are given in, which is the order of the stretches of the video they move,
     * because {@see SubtitleRetimer} ends a line of one part where a later part's first line starts.
     *
     * @param list<SubtitleSyncPart> $parts
     * @return Result<self>
     */
    public static function inParts(array $parts): Result
    {
        if ($parts === []) {
            return Result::invalidArgumentFailure('A change in parts needs at least one part.');
        }
        $owner = [];
        $throughEnd = null;
        $lastListed = 0;
        foreach ($parts as $index => $part) {
            $number = $index + 1;
            $refusal = match (true) {
                $part->lines === [] => sprintf('Part %d lists no line.', $number),
                $part->lines[0] < 1 => sprintf('Part %d starts at line %d, and lines are numbered from 1.', $number, $part->lines[0]),
                !self::ascending($part->lines) => sprintf('Part %d lists its lines out of the order of the file.', $number),
                $part->throughEnd && $throughEnd !== null => sprintf('Parts %d and %d both run through the end of the file, so only one may.', $throughEnd, $number),
                abs($part->offsetMs) > self::MAX_OFFSET_MS => sprintf('The offset of part %d is more than ten hours.', $number),
                !self::factorFits($part->factor) => sprintf('The speed factor of part %d is outside 0.5 to 2.', $number),
                default => null,
            };
            if ($refusal === null) {
                foreach ($part->lines as $line) {
                    if (isset($owner[$line])) {
                        $refusal = sprintf('Line %d is in part %d and in part %d.', $line, $owner[$line], $number);
                        break;
                    }
                    $owner[$line] = $number;
                }
            }
            if ($refusal !== null) {
                return Result::invalidArgumentFailure($refusal);
            }
            $throughEnd = $part->throughEnd ? $number : $throughEnd;
            $lastListed = max($lastListed, $part->lines[count($part->lines) - 1]);
        }
        if ($throughEnd !== null && $parts[$throughEnd - 1]->lines[count($parts[$throughEnd - 1]->lines) - 1] < $lastListed) {
            return Result::invalidArgumentFailure(sprintf("Part %d runs through the end of the file, which another part's line %d is in.", $throughEnd, $lastListed));
        }

        return Result::successWithObject(new self(array_values($parts), SubtitleSpeed::Custom));
    }

    /** @param list<int> $lines */
    private static function ascending(array $lines): bool
    {
        for ($i = 1, $count = count($lines); $i < $count; $i++) {
            if ($lines[$i] <= $lines[$i - 1]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stretch of a subtitle from `$fromMs` to `$untilMs`, moved so that it starts at zero,
     * which is how Split Multi-Episode Files gives each part the cues of its own stretch. A cue
     * that starts at or after `$untilMs` is removed, and one that runs past it ends there, so a
     * cue across a cut is in both parts. Null for `$untilMs` keeps every cue to the end.
     */
    public static function window(int $fromMs, ?int $untilMs): self
    {
        return new self([SubtitleSyncPart::everyLine(1.0, -$fromMs)], SubtitleSpeed::None, $untilMs);
    }

    /**
     * The change with each of these lines kept where it would be taken out, moved by a part
     * beside it: the part of the line before it when the line lands after that line and before
     * the next part starts, and otherwise the part of the line after it when the line lands
     * before that line and after the line before it. Lines are kept in the order of the file, so
     * a run of kept lines keeps its order.
     *
     * A line that lands out of order under both neighbors, as a line of a scene the video lacks
     * does, has no place between them, so it is placed after the line before it: it starts where
     * that line ends in the written file, and it keeps its own length, so it shows long enough to
     * read, over the lines around it. The retimer ends a line that runs over a join where the
     * next part starts, so the placed line starts there and never after the line after it. A line
     * before it that itself starts after the next part's first line keeps its whole length, and
     * the placed line then waits for it to end, though the line after it has started, because
     * starting with the line after it would show three lines at once. Each next line of such a
     * run starts where the placed line before it ends, so a player shows the run one line after
     * another even when the scene has no time left in the video, and the retimer writes the cues
     * in the order they start. A line with no line before it ends where the line after it starts.
     * {@see isPlaced()} names such a line.
     *
     * A line that the change would end at or before the start of the video is held at the start,
     * whatever part it is in, so a sync that moves the first lines earlier than the video starts,
     * such as the Comment events that mark an episode's chapters at 0:00, takes none of them out.
     * A line no part covers is such a line when the part of the line after it, or else of the line
     * before it, would end it there, as the signs of a cold open that the speech check reads as
     * lines of a scene the video lacks. {@see isHeldAtStart()} names such a line, and
     * {@see heldSlots()} says where it plays.
     *
     * @param list<int> $lines The lines to keep, numbered from 1.
     * @param array<int, array{int, int}> $spansMs Each line's start and end before the change, by its number.
     */
    public function keeping(array $lines, array $spansMs): self
    {
        /** @var non-empty-list<SubtitleSyncPart> $parts */
        $parts = $this->parts;
        $startsMs = array_map(static fn(array $span): int => $span[0], $spansMs);
        $lines = array_values(array_unique($lines));
        sort($lines);
        $noPlace = [];
        $beforeTheStart = [];
        foreach ($lines as $line) {
            if (!isset($startsMs[$line]) || self::indexIn($parts, $line) !== null) {
                continue;
            }
            [$before, $after] = self::neighbors($parts, $line, $startsMs);
            $place = self::placeOf($parts, $line, $startsMs, $before, $after);
            if ($place === null) {
                $mover = $this->partEndingBeforeTheStart($parts, $spansMs, $line, $after, $before);
                if ($mover !== null) {
                    $beforeTheStart[$line] = new SubtitleSyncPart([$line], $mover->factor, $mover->offsetMs);
                    continue;
                }
                $noPlace[] = $line;
                continue;
            }
            $part = $parts[$place];
            $listed = [...$part->lines, $line];
            sort($listed);
            $grown = new SubtitleSyncPart($listed, $part->factor, $part->offsetMs, $part->throughEnd);
            $parts = array_map(static fn(SubtitleSyncPart $other): SubtitleSyncPart => $other === $part ? $grown : $other, $parts);
        }

        $placed = self::placedAfter($parts, $noPlace, $spansMs, array_diff_key($this->placed, $this->atStart)) + array_intersect_key($this->placed, $this->atStart) + $beforeTheStart;
        $kept = new self($parts, $this->speed, $this->untilMs, $placed, $this->atStart);
        $held = array_keys($this->atStart);
        foreach ($lines as $line) {
            if (isset($spansMs[$line]) && $kept->endsBeforeTheStart($line, $spansMs[$line])) {
                $held[] = $line;
            }
        }
        $held = array_values(array_unique($held));
        sort($held);
        if ($held === array_keys($this->atStart) || $held === []) {
            return $kept;
        }

        return new self($kept->parts, $this->speed, $this->untilMs, $kept->placed, $kept->heldSlots($held, $spansMs));
    }

    /**
     * The part that would end a line no part covers at or before the start of the video, so it is
     * held there, or null. That is the part of the line after it, or of the line before it when no
     * line follows, and only while no line before it plays after the start, because a line with
     * such a line before it is placed after that line.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param array<int, array{int, int}> $spansMs Each line's start and end before the change, by its number.
     * @param array{int, int}|null $after
     * @param array{int, int}|null $before
     */
    private function partEndingBeforeTheStart(array $parts, array $spansMs, int $line, ?array $after, ?array $before): ?SubtitleSyncPart
    {
        if ($before !== null && !$this->endsBeforeTheStartUnder($parts[$before[1]], $spansMs[$before[0]] ?? [0, 0])) {
            return null;
        }
        $mover = $after ?? $before;

        return $mover !== null && $this->endsBeforeTheStartUnder($parts[$mover[1]], $spansMs[$line]) ? $parts[$mover[1]] : null;
    }

    /**
     * Whether this part moves a line, which ends after the start before the change, to end at or
     * before the start, in milliseconds or in the hundredths ASS writes. A line a cut ends the
     * subtitle before is no such line.
     *
     * @param array{int, int} $span The line's start and end before the change.
     */
    private function endsBeforeTheStartUnder(SubtitleSyncPart $part, array $span): bool
    {
        if ($span[1] <= 0 || ($this->untilMs !== null && $span[0] >= $this->untilMs)) {
            return false;
        }
        $end = $part->timeOf($this->untilMs === null ? $span[1] : min($span[1], $this->untilMs));

        return min($end, (int) round($end / 10) * 10) <= 0;
    }

    /**
     * Where each held line plays, which is one after another from the start of the video in the
     * order of the file, each for its own length after the change. When they would run past the
     * start of the first line that stays, they share the time before it in proportion to their
     * lengths, but each keeps at least {@see HELD_LINE_MIN_MS}, or its own length when that is
     * shorter, so a person can read it, and the held lines that do not fit then show over the first
     * lines that stay. When that line starts at the start of the video, nothing fits before it, so
     * the held lines keep their own lengths.
     *
     * @param list<int> $held The held lines' numbers, ascending.
     * @param array<int, array{int, int}> $spansMs Each line's start and end before the change, by its number.
     * @return array<int, array{int, int}>
     */
    private function heldSlots(array $held, array $spansMs): array
    {
        $lengths = [];
        foreach ($held as $line) {
            $part = $this->partOf($line);
            $span = $spansMs[$line] ?? [0, 0];
            $end = $this->untilMs === null ? $span[1] : min($span[1], $this->untilMs);
            $lengths[$line] = $part === null ? 0 : max(0, $part->timeOf($end) - $part->timeOf($span[0]));
        }
        $total = array_sum($lengths);
        $room = $this->firstStayingStart($held, $spansMs);
        $share = $room !== null && $room > 0 && $total > $room ? $room / $total : 1.0;

        $slots = [];
        $at = 0;
        foreach ($lengths as $line => $length) {
            $shown = max((int) round($length * $share), min($length, self::HELD_LINE_MIN_MS));
            $slots[$line] = [$at, $at + $shown];
            $at += $shown;
        }

        return $slots;
    }

    /**
     * Where the first line the change keeps in place starts after it, at the start of the video at
     * the earliest, or null when it keeps no line in place but the held ones.
     *
     * @param list<int> $held
     * @param array<int, array{int, int}> $spansMs
     */
    private function firstStayingStart(array $held, array $spansMs): ?int
    {
        $first = null;
        foreach ($spansMs as $line => $span) {
            $part = $this->partOf($line);
            if ($part === null || in_array($line, $held, true) || $this->endsBeforeTheStart($line, $span)
                || ($this->untilMs !== null && $span[0] >= $this->untilMs && $span[1] > 0)) {
                continue;
            }
            $start = max(0, $part->timeOf($span[0]));
            $first = $first === null ? $start : min($first, $start);
        }

        return $first;
    }

    /** Whether this line is kept at the start of the video, where the change would end it at or before the start, so {@see keeping()} holds it there. */
    public function isHeldAtStart(int $line): bool
    {
        return isset($this->atStart[$line]);
    }

    /**
     * The numbers of the lines the change takes out of a subtitle with these lines, in order:
     * every line no part covers and {@see keeping()} did not place, and every line the change ends
     * at or before the start of the video that {@see keeping()} did not hold there, which
     * {@see cueTimes()} removes.
     *
     * @param array<int, array{int, int}> $spansMs Each line's start and end before the change, by its number.
     * @return list<int>
     */
    public function takenOutOf(array $spansMs): array
    {
        $out = [];
        ksort($spansMs);
        foreach ($spansMs as $line => $span) {
            if ($this->partOf($line) === null || (!$this->isHeldAtStart($line) && $this->endsBeforeTheStart($line, $span))) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Whether the change moves this line, which ends after the start before the change, to end at
     * or before the start, in milliseconds or in the hundredths ASS writes, so {@see cueTimes()}
     * removes it unless it is held there. A line a cut ends the subtitle before is no such line.
     *
     * @param array{int, int} $span The line's start and end before the change.
     */
    private function endsBeforeTheStart(int $line, array $span): bool
    {
        $part = $this->partOf($line);

        return $part !== null && $this->endsBeforeTheStartUnder($part, $span);
    }

    /**
     * The lines with no place between their neighbors, each with a part of its own line that
     * puts it after the line before it and keeps its length.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param list<int> $lines In the order of the file.
     * @param array<int, array{int, int}> $spansMs
     * @param array<int, SubtitleSyncPart> $placed The lines placed already.
     * @return array<int, SubtitleSyncPart>
     */
    private static function placedAfter(array $parts, array $lines, array $spansMs, array $placed): array
    {
        $startsMs = array_map(static fn(array $span): int => $span[0], $spansMs);
        $joins = self::joinsOf($parts, $startsMs);
        foreach ($lines as $line) {
            [$start, $end] = $spansMs[$line];
            $before = null;
            for ($other = $line - 1; $other >= 1 && $before === null; $other--) {
                $index = self::indexIn($parts, $other);
                $part = $placed[$other] ?? ($index === null ? null : $parts[$index]);
                if ($part === null || !isset($spansMs[$other])) {
                    continue;
                }
                $from = $part->timeOf($spansMs[$other][0]);
                $until = $part->timeOf($spansMs[$other][1]);
                // The retimer ends a part's line that runs over the next part's first start there,
                // unless the line itself starts at or after it; a placed line keeps its length.
                $join = isset($placed[$other]) || $index === null ? null : $joins[$index];
                $before = [$join !== null && $from < $join && $until > $join ? $join : $until, $part];
            }
            [, $after] = self::neighbors($parts, $line, $startsMs);
            $nextStart = $after === null ? null : $parts[$after[1]]->timeOf($startsMs[$after[0]]);
            $factor = $before !== null ? $before[1]->factor : ($after !== null ? $parts[$after[1]]->factor : 1.0);
            $length = max(0, (int) round(($end - $start) * $factor));
            $at = match (true) {
                $before !== null => $before[0],
                $nextStart !== null => $nextStart - $length,
                default => $start,
            };
            $placed[$line] = new SubtitleSyncPart([$line], $factor, max(0, $at) - (int) round($start * $factor));
        }

        return $placed;
    }

    /**
     * Where each part's lines must end, as {@see SubtitleRetimer} ends them at a join: the
     * earliest start of any later part's line, by the part's place in the list, or null for the
     * last part and for a part no later part follows.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param array<int, int> $startsMs
     * @return array<int, int|null>
     */
    private static function joinsOf(array $parts, array $startsMs): array
    {
        $joins = [];
        $soonest = null;
        for ($k = count($parts) - 1; $k >= 0; $k--) {
            $joins[$k] = $soonest;
            foreach ($parts[$k]->lines as $line) {
                if (isset($startsMs[$line])) {
                    $at = $parts[$k]->timeOf($startsMs[$line]);
                    $soonest = $soonest === null ? $at : min($soonest, $at);
                }
            }
        }

        return $joins;
    }

    /** Whether this line is kept though it has no place between the lines around it, so {@see keeping()} placed it after the line before it. */
    public function isPlaced(int $line): bool
    {
        return isset($this->placed[$line]) && !isset($this->atStart[$line]);
    }

    /**
     * The nearest covered line before and after a line, with each one's part, or null where
     * there is none.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param array<int, int> $startsMs
     * @return array{array{int, int}|null, array{int, int}|null}
     */
    private static function neighbors(array $parts, int $line, array $startsMs): array
    {
        $before = null;
        for ($other = $line - 1; $other >= 1 && $before === null; $other--) {
            $index = self::indexIn($parts, $other);
            $before = $index === null ? null : [$other, $index];
        }
        $after = null;
        $last = $startsMs === [] ? 0 : max(array_keys($startsMs));
        for ($other = $line + 1; $other <= $last && $after === null; $other++) {
            $index = self::indexIn($parts, $other);
            $after = $index === null ? null : [$other, $index];
        }

        return [$before, $after];
    }

    /**
     * The part a kept line joins, or null when it lands out of order under both neighbors.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param array<int, int> $startsMs
     * @param array{int, int}|null $before
     * @param array{int, int}|null $after
     */
    private static function placeOf(array $parts, int $line, array $startsMs, ?array $before, ?array $after): ?int
    {
        $at = $startsMs[$line];
        $low = $before === null ? null : $parts[$before[1]]->timeOf($startsMs[$before[0]]);
        $high = $after === null ? null : $parts[$after[1]]->timeOf($startsMs[$after[0]]);
        foreach ([$before, $after] as $neighbor) {
            if ($neighbor === null) {
                continue;
            }
            $moved = $parts[$neighbor[1]]->timeOf($at);
            if (($low === null || $moved >= $low) && ($high === null || $moved <= $high) && $moved >= 0) {
                return $neighbor[1];
            }
        }

        return null;
    }

    /** @param list<SubtitleSyncPart> $parts */
    private static function indexIn(array $parts, int $line): ?int
    {
        foreach ($parts as $index => $part) {
            if ($part->covers($line)) {
                return $index;
            }
        }

        return null;
    }

    /** Whether every time stays where it is and no line is taken out. */
    public function isNoChange(): bool
    {
        return $this->coversEveryLine() && $this->parts[0]->movesNothing() && $this->untilMs === null;
    }

    /** The part that moves the line with this number, a placed line's own included, or null when the line is taken out. */
    public function partOf(int $line): ?SubtitleSyncPart
    {
        $index = $this->partIndexOf($line);

        return $index === null ? $this->placed[$line] ?? null : $this->parts[$index];
    }

    /** The place in {@see $parts} of the part that moves this line, or null when it is taken out, {@see isPlaced()}, or held at the start with no part. */
    public function partIndexOf(int $line): ?int
    {
        foreach ($this->parts as $index => $part) {
            if ($part->covers($line)) {
                return $index;
            }
        }

        return null;
    }

    /** Whether no part covers the line with this number, so the change takes it out. */
    public function takesOut(int $line): bool
    {
        return $this->partOf($line) === null;
    }

    /**
     * The numbers of the lines the change takes out of a subtitle of `$lineCount` lines, in
     * order: every line no part covers and {@see keeping()} did not place.
     *
     * @return list<int>
     */
    public function takenOut(int $lineCount): array
    {
        $out = [];
        for ($line = 1; $line <= $lineCount; $line++) {
            if ($this->partOf($line) === null) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /** Where a time of this line lands, in milliseconds, before any clamp, or null when the line is taken out. */
    public function timeOf(int $ms, int $line): ?int
    {
        return $this->partOf($line)?->timeOf($ms);
    }

    /**
     * A cue's start and end after the change, or null when the change takes its line out or ends
     * it at or before zero, which removes it. A line {@see keeping()} holds at the start instead
     * plays where {@see heldSlots()} puts it. A start before zero becomes zero, and a cue that
     * already ends at zero, as an ASS template comment does, stays there. A window's end removes
     * a cue that starts at or after it and ends a cue that runs past it. `$hundredths` rounds both
     * as ASS writes them.
     *
     * @return array{int, int}|null
     */
    public function cueTimes(int $startMs, int $endMs, int $line, bool $hundredths = false): ?array
    {
        $part = $this->partOf($line);
        if ($part === null) {
            return null;
        }
        if ($this->untilMs !== null) {
            if ($startMs >= $this->untilMs && $endMs > 0) {
                return null;
            }
            $endMs = min($endMs, $this->untilMs);
        }
        $start = $part->timeOf($startMs);
        $end = $part->timeOf($endMs);
        if ($hundredths) {
            $start = (int) round($start / 10) * 10;
            $end = (int) round($end / 10) * 10;
        }

        if ($end <= 0) {
            $slot = $this->atStart[$line] ?? null;

            return match (true) {
                $endMs <= 0 => [0, 0],
                $slot !== null => $hundredths ? [(int) round($slot[0] / 10) * 10, (int) round($slot[1] / 10) * 10] : $slot,
                default => null,
            };
        }

        return [max(0, $start), $end];
    }

    /** The change in words, as a task report and the panel's summary say it. */
    public function describe(): string
    {
        if ($this->coversEveryLine()) {
            return ucfirst(self::moveInWords($this->parts[0], $this->speed) ?? 'No timing change');
        }
        $offsets = array_map(static fn(SubtitleSyncPart $part): int => $part->offsetMs, $this->parts);
        $earliest = min($offsets);
        $latest = max($offsets);
        $words = ['In ' . CountFormatter::withNoun(count($this->parts), 'part', 'parts')];
        $words[] = $earliest === $latest
            ? self::offsetInWords($earliest)
            : 'from ' . self::offsetInWords($earliest) . ' to ' . self::offsetInWords($latest);
        $stretched = array_filter($this->parts, static fn(SubtitleSyncPart $part): bool => abs($part->factor - 1.0) >= 1e-9);
        if ($stretched !== []) {
            $words[] = 'with a speed change';
        }

        return implode(', ', $words);
    }

    /** Whether the change has one part, from the first line through the end, so it moves every line alike. */
    public function coversEveryLine(): bool
    {
        return count($this->parts) === 1 && $this->parts[0]->coversEveryLine();
    }

    /** One part's move and speed in words, or null when it moves nothing. */
    private static function moveInWords(SubtitleSyncPart $part, SubtitleSpeed $speed): ?string
    {
        $words = [];
        if ($part->offsetMs !== 0) {
            $words[] = self::offsetInWords($part->offsetMs);
        }
        if (abs($part->factor - 1.0) >= 1e-9) {
            $words[] = $speed === SubtitleSpeed::Custom
                ? 'speed times ' . rtrim(rtrim(sprintf('%.6f', $part->factor), '0'), '.')
                : 'speed ' . $speed->label() . ' fps';
        }

        return $words === [] ? null : implode(', ', $words);
    }

    private static function offsetInWords(int $offsetMs): string
    {
        return $offsetMs === 0 ? 'not moved' : ($offsetMs > 0 ? 'later by ' : 'earlier by ') . self::seconds(abs($offsetMs));
    }

    private static function factorFits(float $factor): bool
    {
        return is_finite($factor) && $factor >= self::MIN_FACTOR && $factor <= self::MAX_FACTOR;
    }

    /** A length in milliseconds as seconds, with the decimals it needs, as "1.25 s". */
    public static function seconds(int $ms): string
    {
        $text = rtrim(rtrim(sprintf('%.3f', $ms / 1000), '0'), '.');

        return $text . ' s';
    }
}
