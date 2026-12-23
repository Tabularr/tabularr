<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * What one DVB subtitle track shows at the two cuts of a part, told from its packets in order.
 *
 * A DVB subtitle has no length of its own. A page composition names the regions a page shows and how many
 * seconds it may show them, and the page stays on the screen until the next page of its number or
 * until those seconds are over, as {@see \App\MediaProcessing\Subtitles\Ocr\DvbSubReader} reads it. What a region holds
 * can come from packets before it, back to the last page that starts afresh and brings everything it
 * shows. So the packets since then draw the screen at the cut that starts the part, and a page without a
 * region clears it at the cut that ends the part.
 *
 * A track can carry pages of more than one number, such as one for people who are hard of hearing, and each
 * is followed on its own.
 *
 * @phpstan-type DvbPage array{at: float, until: float, regions: int, version: int, packet: int, seconds: int}
 */
final class DvbPagesAtCuts
{
    private const int SYNC = 0x0F;

    private const int PAGE_COMPOSITION = 0x10;

    private const int END_OF_DISPLAY_SET = 0x80;

    /** The bytes a transport stream puts before the segments, which some containers keep. */
    private const string DATA_IDENTIFIER = "\x20\x00";

    /** @var list<array{at: float, length: float|null, data: string, besides: string}> The packets before the part that draw its first screen. */
    private array $packets = [];

    /** @var array<int, int> The packet each page last started afresh in, or was first seen in, by its number. */
    private array $afresh = [];

    /** @var array<int, DvbPage> Each page as it is at the start of the part. */
    private array $atStart = [];

    /** @var array<int, DvbPage> Each page as it is at the end of the part. */
    private array $atEnd = [];

    /** @var array<int, true> The pages composed in the part so far. */
    private array $followed = [];

    private bool $leansBack = false;

    private string $identifier = '';

    /**
     * Takes the next packet of the track.
     *
     * @param array{at: float, length: float|null, data: string, besides: string} $packet
     */
    public function take(array $packet, bool $isBeforeThePart, bool $isBeforeItsEnd): void
    {
        $pages = self::pagesOf($packet['data']);
        $this->identifier = str_starts_with($packet['data'], self::DATA_IDENTIFIER) ? self::DATA_IDENTIFIER : $this->identifier;
        if ($isBeforeThePart) {
            $this->packets[] = $packet;
        } elseif ($pages === [] && $this->followed === []) {
            $this->leansBack = true;
        }
        foreach ($pages as $number => $page) {
            $length = $packet['length'] !== null && $packet['length'] > 0.0 ? $packet['length'] : INF;
            $state = [
                'at' => $packet['at'],
                // A page that names no time is shown until the next one.
                'until' => $packet['at'] + min($length, $page['seconds'] === 0 ? INF : (float) $page['seconds']),
                'regions' => $page['regions'],
                'version' => $page['version'],
                'packet' => count($this->packets) - 1,
                'seconds' => $page['seconds'],
            ];
            if ($isBeforeThePart) {
                $this->afresh[$number] = $page['isAfresh'] ? $state['packet'] : $this->afresh[$number] ?? $state['packet'];
                $this->atStart[$number] = $state;
            } elseif (!isset($this->followed[$number])) {
                $this->followed[$number] = true;
                $this->leansBack = $this->leansBack || !$page['isAfresh'];
            }
            if ($isBeforeItsEnd) {
                $this->atEnd[$number] = $state;
            }
        }
        $unneeded = $isBeforeThePart && $this->afresh !== [] ? min($this->afresh) : 0;
        if ($unneeded > 0) {
            array_splice($this->packets, 0, $unneeded);
            $this->afresh = array_map(static fn(int $at): int => $at - $unneeded, $this->afresh);
            $this->atStart = array_map(static fn(array $page): array => ['packet' => $page['packet'] - $unneeded] + $page, $this->atStart);
        }
    }

    /**
     * The packets that draw the screen at `$from`, the start of the part, in order, each shown from there on,
     * or none when the screen is empty there and no later page draws with what they hold. A page is shown
     * for as many whole seconds as it had left, rounded up, because it names its time in whole seconds.
     *
     * @return list<array{data: string, left: float|null, besides: string, was: string}>
     */
    public function shownFrom(float $from): array
    {
        $shown = array_filter($this->atStart, static fn(array $page): bool => self::isShown($page, $from));
        if ($shown === [] && !$this->leansBack) {
            return [];
        }
        $data = array_column($this->packets, 'data');
        $left = [];
        foreach ($shown as $number => $page) {
            if ($page['seconds'] > 0) {
                $data[$page['packet']] = self::shownFor($data[$page['packet']], $number, (int) ceil(round($page['at'] + $page['seconds'] - $from, 3)));
            }
            if (($this->packets[$page['packet']]['length'] ?? 0.0) > 0.0) {
                $left[$page['packet']] = $page['until'] - $from;
            }
        }
        $lines = [];
        foreach ($this->packets as $position => $packet) {
            $lines[] = ['data' => $data[$position], 'left' => $left[$position] ?? null, 'besides' => $packet['besides'], 'was' => $packet['data']];
        }
        // What they draw is over by then, though a later page needs what they hold.
        $over = array_filter($this->atStart, static fn(array $page): bool => $page['regions'] > 0 && !self::isShown($page, $from));
        if ($over !== []) {
            $empty = $this->emptyPages($over);
            $lines[] = ['data' => $empty, 'left' => null, 'besides' => '', 'was' => $empty];
        }

        return $lines;
    }

    /** The packet that clears the screen at `$end`, the end of the part, or null when it shows nothing there. */
    public function clearedAt(float $end): ?string
    {
        $shown = array_filter($this->atEnd, static fn(array $page): bool => self::isShown($page, $end));

        return $shown === [] ? null : $this->emptyPages($shown);
    }

    /** @param DvbPage $page */
    private static function isShown(array $page, float $at): bool
    {
        return $page['regions'] > 0 && $page['until'] > $at + 0.001;
    }

    /** @param array<int, DvbPage> $pages */
    private function emptyPages(array $pages): string
    {
        $segments = $this->identifier;
        foreach ($pages as $number => $page) {
            // Its time, the next version, a page that changes what is shown and starts nothing afresh, and no region.
            $composition = pack('CC', max(1, $page['seconds']), (($page['version'] + 1) & 0x0F) << 4 | 0x03);
            $segments .= pack('CCnn', self::SYNC, self::PAGE_COMPOSITION, $number, strlen($composition)) . $composition
                . pack('CCnn', self::SYNC, self::END_OF_DISPLAY_SET, $number, 0);
        }

        return $segments;
    }

    /** The packet with the time its page `$number` may be shown for set to `$seconds`, of 255 at most. */
    private static function shownFor(string $data, int $number, int $seconds): string
    {
        foreach (self::compositions($data) as [$page, $at]) {
            if ($page === $number) {
                $data[$at] = pack('C', max(1, min(0xFF, $seconds)));
            }
        }

        return $data;
    }

    /**
     * The pages a packet composes, by their numbers, each as its last composition in the packet says, and whether one of
     * them starts afresh.
     *
     * @return array<int, array{isAfresh: bool, regions: int, version: int, seconds: int}>
     */
    private static function pagesOf(string $data): array
    {
        $pages = [];
        foreach (self::compositions($data) as [$number, $at, $size]) {
            $flags = ord($data[$at + 1]);
            $pages[$number] = [
                'isAfresh' => ($flags >> 2 & 3) !== 0 || ($pages[$number]['isAfresh'] ?? false),
                'regions' => intdiv($size - 2, 6),
                'version' => $flags >> 4,
                'seconds' => ord($data[$at]),
            ];
        }

        return $pages;
    }

    /** @return \Generator<int, array{int, int, int}> The number of each page composition's page, where its bytes start, and how many there are. */
    private static function compositions(string $data): \Generator
    {
        $at = str_starts_with($data, self::DATA_IDENTIFIER) ? strlen(self::DATA_IDENTIFIER) : 0;
        while ($at + 6 <= strlen($data) && ord($data[$at]) === self::SYNC) {
            $size = ord($data[$at + 4]) << 8 | ord($data[$at + 5]);
            if ($at + 6 + $size > strlen($data)) {
                return;
            }
            if (ord($data[$at + 1]) === self::PAGE_COMPOSITION && $size >= 2) {
                yield [ord($data[$at + 2]) << 8 | ord($data[$at + 3]), $at + 6, $size];
            }
            $at += 6 + $size;
        }
    }
}
