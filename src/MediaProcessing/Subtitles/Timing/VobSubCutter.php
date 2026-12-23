<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Cuts a VobSub subtitle, an `.idx` index beside a `.sub` file of DVD pictures, at a stretch of
 * its video, so a part of a split video gets the pictures of its own stretch, moved to start where
 * the part starts.
 *
 * The index names each picture by the time it shows and the place in the `.sub` file where its
 * packs begin, under the `id:` line of its language. Players and mkvmerge take the time from the
 * index, so the cut writes a new index with the kept pictures' times moved back by the stretch's
 * start, and a new `.sub` file of only those pictures' packs, with each place in the index moved
 * to where its packs now are. A `delay:` line moves every later time of its language, so its
 * delay is added into those times and the line is not written. Every other line of the index and
 * every byte of a kept picture is kept.
 *
 * A `.sub` file that holds several languages may interleave their packs, so a picture's packs are
 * gathered by its stream ID from its first pack until its picture is whole, and packs of another
 * language between them stay with their own picture.
 *
 * A picture that shows before the start and is still on screen at it is kept at the part's first
 * moment, as the text cutter keeps a cue across a cut in both parts, which needs the time the
 * picture's own control sequence clears it. A picture whose packs cannot be read is taken to be
 * off the screen by then.
 *
 * {@see retime()} moves the pictures by a {@see SubtitleSyncChange} instead, in parts, where each
 * picture of a language is a line. A part's factor changes both when each picture shows and how
 * long, so the delay of each control sequence inside the picture's bytes, which counts from the
 * time the picture shows, is scaled by the factor too, and every other byte is kept. Two pictures
 * cannot overlap on screen, because a DVD player shows one picture of a language at a time and the
 * next replaces it, so a join needs only its pictures kept in order.
 */
final class VobSubCutter
{
    private const string TIMESTAMP = '/^timestamp:\s*(\d+):(\d{2}):(\d{2}):(\d{3}),\s*filepos:\s*([0-9a-fA-F]+)\s*$/';

    private const string DELAY = '/^delay:\s*(-?)(\d+):(\d{2}):(\d{2}):(\d{3})\s*$/';

    private const string PACK_START = "\x00\x00\x01\xBA";

    private const string PRIVATE_STREAM = "\x00\x00\x01\xBD";

    /**
     * The part's index and `.sub` bytes, or an empty list when no picture of any language is on
     * screen in the stretch, or a failure for an index that names no picture or a place past the
     * end of the `.sub` file.
     *
     * @param int|null $untilMs The end of the stretch, or null for the rest of the file.
     * @return Result<list<string>> The index, then the `.sub` bytes.
     */
    public function cut(string $idx, string $sub, int $fromMs, ?int $untilMs): Result
    {
        $lines = preg_split('/(?<=\n)/', $idx) ?: [];
        $entries = self::entries($lines, $sub);
        if ($entries->isFailure()) {
            return $entries;
        }
        $entries = $entries->getValue();

        $kept = $this->keptEntries($lines, $entries, $sub, $fromMs, $untilMs);
        if ($kept === []) {
            return Result::successWithArray([], 'No picture in the stretch.', LogLevel::Debug);
        }

        return Result::successWithArray(self::written($lines, $entries, $kept, $sub), 'Cut a VobSub subtitle.', LogLevel::Debug);
    }

    /**
     * The index and `.sub` bytes with each picture moved by the part of the change that covers it,
     * or an empty list when the change keeps no picture. Each language numbers its pictures from 1
     * in the order of the index, so a change in parts needs an index of one language, and a change
     * of one part over every picture moves every language alike. A picture moved before the start
     * shows at zero while it is still on screen then, and is left out when it is not. A change is
     * refused when a part would show a picture before a picture of an earlier part.
     *
     * @return Result<list<string>> The index, then the `.sub` bytes.
     */
    public function retime(string $idx, string $sub, SubtitleSyncChange $change): Result
    {
        $lines = preg_split('/(?<=\n)/', $idx) ?: [];
        $entries = self::entries($lines, $sub);
        if ($entries->isFailure()) {
            return $entries;
        }
        $entries = $entries->getValue();
        $languages = count(array_unique(array_column($entries, 'language')));
        if ($languages > 1 && !$change->coversEveryLine()) {
            return Result::invalidArgumentFailure(sprintf('The index holds pictures in %d languages, and a change in parts numbers the pictures of one.', $languages))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $moved = $partOf = $lineOf = [];
        foreach ($entries as $number => $entry) {
            $part = $change->partIndexOf($entry['picture']);
            if ($part === null) {
                continue;
            }
            $factor = $change->parts[$part]->factor;
            $ms = $change->parts[$part]->timeOf($entry['ms']);
            if ($ms < 0) {
                $shownFor = self::shownForMs($sub, $entry['pos']);
                if ($shownFor === null || $ms + $shownFor * $factor <= 0) {
                    continue;
                }
                $ms = 0;
            }
            $moved[$number] = ['ms' => $ms, 'pos' => $entry['pos'], 'factor' => $factor];
            $partOf[$number] = $part;
            $lineOf[$number] = $entry['picture'];
        }
        $earliest = [];
        foreach ($moved as $number => $entry) {
            $part = $partOf[$number];
            if (!isset($earliest[$part]) || $entry['ms'] < $earliest[$part][0]) {
                $earliest[$part] = [$entry['ms'], $lineOf[$number]];
            }
        }
        krsort($earliest);
        $after = [];
        $soonest = null;
        foreach ($earliest as $part => $first) {
            $after[$part] = $soonest;
            $soonest = $soonest === null || $first[0] < $soonest[0] ? $first : $soonest;
        }
        foreach ($moved as $number => $entry) {
            $limit = $after[$partOf[$number]];
            if ($limit !== null && $entry['ms'] >= $limit[0]) {
                return Result::invalidArgumentFailure(sprintf(
                    'Picture %d would show before picture %d, so the parts would put the pictures out of order.',
                    $limit[1],
                    $lineOf[$number],
                ))->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($moved === []) {
            return Result::successWithArray([], 'The change keeps no picture.', LogLevel::Debug);
        }

        return Result::successWithArray(self::written($lines, $entries, $moved, $sub), 'Retimed a VobSub subtitle.', LogLevel::Debug);
    }

    /**
     * The pictures the index names, by line, each with its time with the delays of its language
     * added in, its place in the `.sub` file, its language's place among the `id:` lines, and its
     * number among its language's pictures, or a failure for an index that names no picture or a
     * place past the end of the `.sub` file.
     *
     * @param list<string> $lines
     * @return Result<array<int, array{ms: int, pos: int, language: int, picture: int}>>
     */
    private static function entries(array $lines, string $sub): Result
    {
        $entries = [];
        $delay = 0;
        $language = 0;
        $picture = 0;
        foreach ($lines as $number => $line) {
            $text = rtrim($line, "\r\n");
            if (str_starts_with($text, 'id:')) {
                $delay = 0;
                $language++;
                $picture = 0;
            } elseif (preg_match(self::DELAY, $text, $match) === 1) {
                $delay += ($match[1] === '-' ? -1 : 1) * self::milliseconds($match, 2);
            } elseif (preg_match(self::TIMESTAMP, $text, $match) === 1) {
                $position = (int) hexdec($match[5]);
                if ($position >= strlen($sub)) {
                    return self::refused('The index names a picture past the end of the .sub file.');
                }
                $entries[$number] = ['ms' => self::milliseconds($match, 1) + $delay, 'pos' => $position, 'language' => $language, 'picture' => ++$picture];
            }
        }
        if ($entries === []) {
            return self::refused('The index names no picture.');
        }

        return Result::successWithArray($entries);
    }

    /**
     * The new index and `.sub` bytes of the kept pictures: every line of the index but the delays
     * and the pictures left out, each kept picture at its new time and the place its packs now
     * start, and a `.sub` file of only the kept pictures' packs.
     *
     * @param list<string> $lines
     * @param array<int, array{ms: int, pos: int, language: int, picture: int}> $entries
     * @param array<int, array{ms: int, pos: int, factor?: float}> $kept
     * @return list<string>
     */
    private static function written(array $lines, array $entries, array $kept, string $sub): array
    {
        // A picture whose packs cannot be read runs from its place to the next place any picture
        // starts at, which holds all of it when its file keeps each picture's packs together.
        $starts = array_values(array_unique(array_column($entries, 'pos')));
        sort($starts);
        $ends = [];
        foreach ($starts as $index => $start) {
            $ends[$start] = $starts[$index + 1] ?? strlen($sub);
        }
        $factors = array_column($kept, 'factor', 'pos');
        $keptStarts = array_values(array_unique(array_column($kept, 'pos')));
        sort($keptStarts);
        $newSub = '';
        $moved = [];
        foreach ($keptStarts as $start) {
            $moved[$start] = strlen($newSub);
            $picture = self::picture($sub, $start);
            $newSub .= $picture === null ? substr($sub, $start, $ends[$start] - $start) : self::scaled($picture, $factors[$start] ?? 1.0);
        }

        $newIdx = '';
        foreach ($lines as $number => $line) {
            $text = rtrim($line, "\r\n");
            $ending = substr($line, strlen($text));
            if (preg_match(self::DELAY, $text) === 1 || (isset($entries[$number]) && !isset($kept[$number]))) {
                continue;
            }
            if (isset($kept[$number])) {
                $line = sprintf('timestamp: %s, filepos: %09x', self::clock($kept[$number]['ms']), $moved[$kept[$number]['pos']]) . $ending;
            }
            $newIdx .= $line;
        }

        return [$newIdx, $newSub];
    }

    /**
     * The entries the part keeps, by line, with their times moved back by the start: each one
     * that shows in the stretch, and of each language the last one before the start that is
     * still on screen at it, at the part's first moment.
     *
     * @param list<string> $lines
     * @param array<int, array{ms: int, pos: int, language: int, picture: int}> $entries
     * @return array<int, array{ms: int, pos: int}>
     */
    private function keptEntries(array $lines, array $entries, string $sub, int $fromMs, ?int $untilMs): array
    {
        $kept = [];
        $lastBefore = null;
        foreach ($lines as $number => $line) {
            if (str_starts_with($line, 'id:')) {
                $kept += $this->stillShown($lastBefore, $entries, $sub, $fromMs);
                $lastBefore = null;
            }
            $entry = $entries[$number] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($entry['ms'] < $fromMs) {
                $lastBefore = $number;
            } elseif ($untilMs === null || $entry['ms'] < $untilMs) {
                $kept[$number] = ['ms' => $entry['ms'] - $fromMs, 'pos' => $entry['pos']];
            }
        }
        $kept += $this->stillShown($lastBefore, $entries, $sub, $fromMs);
        ksort($kept);

        return $kept;
    }

    /**
     * The entry on this line at the part's first moment, when its picture is still on screen at
     * the start, or nothing.
     *
     * @param array<int, array{ms: int, pos: int, language: int, picture: int}> $entries
     * @return array<int, array{ms: int, pos: int}>
     */
    private function stillShown(?int $number, array $entries, string $sub, int $fromMs): array
    {
        if ($number === null) {
            return [];
        }
        $entry = $entries[$number];
        $shownFor = self::shownForMs($sub, $entry['pos']);

        return $shownFor !== null && $entry['ms'] + $shownFor > $fromMs ? [$number => ['ms' => 0, 'pos' => $entry['pos']]] : [];
    }

    /**
     * How long the picture whose packs begin here stays on screen, read from the stop command of
     * its control sequences, or null when its packs cannot be read or it names no stop.
     */
    private static function shownForMs(string $sub, int $position): ?int
    {
        $unit = self::pictureUnit($sub, $position);

        return $unit === null ? null : self::shownFor($unit);
    }

    /**
     * How long the picture with these bytes, gathered from its packs as a Matroska or an MP4 file holds
     * them, stays on screen, in milliseconds, or null when it names no stop.
     */
    public static function shownFor(string $unit): ?int
    {
        foreach (self::sequences($unit) as [$offset, $stops]) {
            if ($stops) {
                // The delay counts 1,024 ticks of the 90 kHz clock.
                return intdiv(self::number($unit, $offset) * 1024, 90);
            }
        }

        return null;
    }

    /**
     * The picture with these bytes as it is once it has been shown for `$ms` milliseconds: each of its
     * control sequences, the one that clears it among them, runs that much sooner, and one whose time
     * has passed runs at once.
     */
    public static function shownAlready(string $unit, int $ms): string
    {
        foreach (self::sequences($unit) as [$offset]) {
            $unit = substr_replace($unit, pack('n', max(0, self::number($unit, $offset) - (int) round($ms * 90 / 1024))), $offset, 2);
        }

        return $unit;
    }

    /**
     * The control sequences of a picture's bytes, each as the place of its delay and whether it
     * holds the stop command, in the order the picture runs them, up to the last one or the first
     * that cannot be read.
     *
     * @return list<array{int, bool}>
     */
    private static function sequences(string $unit): array
    {
        if (strlen($unit) < 4) {
            return [];
        }
        $sequences = [];
        $offset = self::number($unit, 2);
        for ($guard = 0; $guard < 64 && $offset + 4 <= strlen($unit); $guard++) {
            $next = self::number($unit, $offset + 2);
            $stops = false;
            for ($command = $offset + 4; $command < strlen($unit);) {
                $code = ord($unit[$command]);
                if ($code === 0xFF) {
                    break;
                }
                $stops = $stops || $code === 0x02;
                $command += match ($code) {
                    0x00, 0x01, 0x02 => 1,
                    0x03, 0x04 => 3,
                    0x05 => 7,
                    0x06 => 5,
                    default => strlen($unit),
                };
            }
            $sequences[] = [$offset, $stops];
            if ($next === $offset) {
                break;
            }
            $offset = $next;
        }

        return $sequences;
    }

    /**
     * The picture's packs with the delay of each of its control sequences scaled by the factor,
     * so the picture shows for as much longer or shorter as the part's times are stretched. The
     * delays are written where their bytes stand in the packs, which may be in a later pack than
     * the picture's first.
     *
     * @param array{unit: string, packs: string, places: list<int>} $picture
     */
    private static function scaled(array $picture, float $factor): string
    {
        $packs = $picture['packs'];
        if ($factor === 1.0) {
            return $packs;
        }
        foreach (self::sequences($picture['unit']) as [$offset]) {
            $delay = min(0xFFFF, max(0, (int) round(self::number($picture['unit'], $offset) * $factor)));
            $packs[$picture['places'][$offset]] = chr($delay >> 8);
            $packs[$picture['places'][$offset + 1]] = chr($delay & 0xFF);
        }

        return $packs;
    }

    /**
     * The bytes of the picture whose first pack begins here, gathered from its packs, or null
     * when they are not the packs of a DVD picture.
     */
    private static function pictureUnit(string $sub, int $position): ?string
    {
        return self::picture($sub, $position)['unit'] ?? null;
    }

    /**
     * The picture whose first pack begins here: its bytes gathered from the packs of its stream,
     * and those packs as they stand in the file with the padding that follows each, skipping the
     * packs of other streams between them, and for each byte of the picture its place in those
     * packs. Null when they are not the packs of a whole DVD picture.
     *
     * @return array{unit: string, packs: string, places: list<int>}|null
     */
    private static function picture(string $sub, int $position): ?array
    {
        $unit = '';
        $packs = '';
        $places = [];
        $size = null;
        $stream = null;
        for ($pack = $position, $guard = 0; $guard < 256 && $pack + 14 <= strlen($sub); $guard++) {
            if (substr($sub, $pack, 4) !== self::PACK_START) {
                return null;
            }
            // An MPEG-2 pack header is 14 bytes and the stuffing its last byte names, and an MPEG-1 one 12.
            $pes = (ord($sub[$pack + 4]) & 0xC0) === 0x40 ? $pack + 14 + (ord($sub[$pack + 13]) & 0x07) : $pack + 12;
            if (substr($sub, $pes, 4) !== self::PRIVATE_STREAM || $pes + 9 > strlen($sub)) {
                return null;
            }
            $end = $pes + 6 + self::number($sub, $pes + 4);
            $payload = $pes + 9 + ord($sub[$pes + 8]);
            if ($payload >= $end || $end > strlen($sub)) {
                return null;
            }
            // A padding packet may follow the picture's packet in the same pack.
            $next = $end;
            while ($next + 6 <= strlen($sub) && substr($sub, $next, 4) === "\x00\x00\x01\xBE") {
                $next += 6 + self::number($sub, $next + 4);
            }
            $id = ord($sub[$payload]);
            $stream ??= $id;
            if ($id === $stream) {
                $places = [...$places, ...range(strlen($packs) + $payload + 1 - $pack, strlen($packs) + $end - 1 - $pack)];
                $unit .= substr($sub, $payload + 1, $end - $payload - 1);
                $packs .= substr($sub, $pack, min($next, strlen($sub)) - $pack);
                $size ??= strlen($unit) >= 2 ? self::number($unit, 0) : null;
                if ($size !== null && strlen($unit) >= $size) {
                    return ['unit' => substr($unit, 0, $size), 'packs' => $packs, 'places' => array_slice($places, 0, $size)];
                }
            }
            $pack = $next;
        }

        return null;
    }

    /** @param array<int, string> $match */
    private static function milliseconds(array $match, int $first): int
    {
        return (((int) $match[$first] * 60 + (int) $match[$first + 1]) * 60 + (int) $match[$first + 2]) * 1000 + (int) $match[$first + 3];
    }

    private static function clock(int $ms): string
    {
        $ms = max(0, $ms);

        return sprintf('%02d:%02d:%02d:%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    private static function number(string $bytes, int $offset): int
    {
        return (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);
    }

    /** @return Result<never> */
    private static function refused(string $reason): Result
    {
        return Result::parsingFailure($reason, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
