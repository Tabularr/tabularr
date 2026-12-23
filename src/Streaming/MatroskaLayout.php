<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Process\WindowsLongPath;

/**
 * Where the parts of a Matroska file stand that an edit of its header can change, which is every
 * byte except the content of its clusters.
 *
 * mkvpropedit reads the elements one after another until it met a SeekHead and a cluster, and then
 * takes the rest from the SeekHeads, each of which can name another. In a file without a SeekHead it
 * goes on to the end. It takes an element a SeekHead names to end where the next one it knows starts,
 * so a span here ends there too. This class finds the parts in the same way (MKVToolNix,
 * `kax_analyzer.cpp`), so it reads no more of a file than the edit does.
 */
final readonly class MatroskaLayout
{
    public const int ID_CLUSTER = 0x1F43B675;

    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_VOID = 0xEC;

    /** What a cluster can hold, by which the end of a cluster of unknown size is found. */
    private const array IDS_IN_A_CLUSTER = [0xE7, 0x5854, 0xA7, 0xAB, 0xA3, 0xA0, 0xAF, 0xBF, self::ID_VOID];

    /**
     * The bytes kept at the start of a cluster. An edit can move its ID and size by one byte or
     * write its size when it had none.
     */
    private const int CLUSTER_HEAD_BYTES = 16;

    /** The most bytes after the file's last element that count as part of it, such as padding. */
    private const int TAIL_BYTES = 64 * 1024 * 1024;

    private const int READ_AHEAD_BYTES = 4096;

    /**
     * @param int<0, max> $fileBytes The size of the file.
     * @param list<array{start: int, end: int}> $spans The parts an edit can change, in file order.
     * @param bool $whole Whether the spans hold every byte an edit can change, which is not so where a
     *                    SeekHead names an element that stands before further clusters, where an element
     *                    does not read, or where much stands after the last one.
     * @param int $tracks How many tracks the file lists.
     */
    private function __construct(
        public int $fileBytes,
        public array $spans,
        public bool $whole,
        public int $tracks,
    ) {}

    /** The layout of the file, or null when it does not open or does not read as Matroska. */
    public static function read(string $path): ?self
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $fileBytes = max(0, fstat($handle)['size'] ?? 0);
        $layout = self::of(new MediaFileWindow($handle, self::READ_AHEAD_BYTES), $fileBytes);
        fclose($handle);

        return $layout;
    }

    /** @param int<0, max> $fileBytes */
    private static function of(MediaFileWindow $window, int $fileBytes): ?self
    {
        $opened = MatroskaSegment::open($window, $fileBytes);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        if ($segment === null) {
            return null;
        }
        /** @var array<int, array{id: int, end: int|null}> $elements Each known element by its position. */
        $elements = [];
        $at = $segment->start;
        $clusterSeen = $seekHeadSeen = false;
        $readable = true;
        while ($at < $segment->end && !($clusterSeen && $seekHeadSeen)) {
            $header = self::headerAt($window, $at);
            if ($header === null) {
                $readable = false;
                break;
            }
            $clusterSeen = $clusterSeen || $header['id'] === self::ID_CLUSTER;
            $seekHeadSeen = $seekHeadSeen || $header['id'] === MatroskaSegment::ID_SEEK_HEAD;
            $end = $header['size'] === null
                ? self::endOfUnknownSize($window, $at + $header['length'], $segment->end)
                : $at + $header['length'] + $header['size'];
            $end = min($end, $fileBytes);
            $elements[$at] = ['id' => $header['id'], 'end' => $end];
            $at = $end;
        }
        $readTo = $at;
        self::addNamedElements($window, $segment, $fileBytes, $elements);
        ksort($elements);

        return self::fromElements($window, $elements, $readTo, $fileBytes, $readable);
    }

    /**
     * @param array<int, array{id: int, end: int|null}> $elements Each known element by its position, in file order.
     * @param int<0, max> $fileBytes
     * @param int $readTo Where the read of one element after another ended, past which only a SeekHead named them.
     */
    private static function fromElements(MediaFileWindow $window, array $elements, int $readTo, int $fileBytes, bool $readable): self
    {
        $positions = array_keys($elements);
        // The EBML header and the size of the Segment stand before the first element.
        $spans = [['start' => 0, 'end' => $positions[0] ?? $fileBytes]];
        $whole = $readable && $positions !== [];
        $tracks = 0;
        foreach ($positions as $index => $position) {
            ['id' => $id, 'end' => $end] = $elements[$position];
            if ($id === self::ID_CLUSTER) {
                $spans[] = ['start' => $position, 'end' => min($position + self::CLUSTER_HEAD_BYTES, $fileBytes)];
                continue;
            }
            $next = $positions[$index + 1] ?? $fileBytes;
            if ($end === null || $position >= $readTo) {
                $cluster = self::clusterWithin($window, $position, $next);
                $whole = $whole && $cluster === null;
                $end = $cluster ?? $next;
            } elseif ($next === $fileBytes) {
                // An edit cuts off what follows the last element when that element is empty space.
                $whole = $whole && $fileBytes - $end <= self::TAIL_BYTES;
                $end = $fileBytes - $end <= self::TAIL_BYTES ? $fileBytes : $end;
            }
            $tracks += $id === MatroskaSegment::ID_TRACKS ? self::tracksAt($window, $position) : 0;
            $spans[] = ['start' => $position, 'end' => $end];
        }

        return new self($fileBytes, self::joined($spans), $whole, $tracks);
    }

    /**
     * Adds every element a SeekHead names, and those that a SeekHead named by one names, with no end
     * of their own.
     *
     * @param array<int, array{id: int, end: int|null}> $elements
     * @param-out array<int, array{id: int, end: int|null}> $elements
     */
    private static function addNamedElements(MediaFileWindow $window, MatroskaSegment $segment, int $fileBytes, array &$elements): void
    {
        $unread = array_keys(array_filter($elements, static fn(array $element): bool => $element['id'] === MatroskaSegment::ID_SEEK_HEAD));
        while (($position = array_pop($unread)) !== null) {
            $header = self::headerAt($window, $position);
            if ($header === null || $header['id'] !== MatroskaSegment::ID_SEEK_HEAD || $header['size'] === null) {
                continue;
            }
            $payload = (string) MatroskaSegment::payload($window, $position + $header['length'], $header['size']);
            foreach ($segment->seekEntries($payload, $fileBytes) as [$id, $named]) {
                if (isset($elements[$named])) {
                    continue;
                }
                $elements[$named] = ['id' => $id, 'end' => null];
                if ($id === MatroskaSegment::ID_SEEK_HEAD) {
                    $unread[] = $named;
                }
            }
        }
    }

    /** Where a cluster of unknown size ends, which is where the first element stands that no cluster holds. */
    private static function endOfUnknownSize(MediaFileWindow $window, int $at, int $end): int
    {
        while ($at < $end) {
            $header = self::headerAt($window, $at);
            if ($header === null || $header['size'] === null || !in_array($header['id'], self::IDS_IN_A_CLUSTER, true)) {
                return $header === null ? $end : $at;
            }
            $at += $header['length'] + $header['size'];
        }

        return $end;
    }

    /** Where the first cluster in a part of the file stands, or null when it holds none. */
    private static function clusterWithin(MediaFileWindow $window, int $at, int $end): ?int
    {
        while ($at < $end) {
            $header = self::headerAt($window, $at);
            if ($header === null || $header['size'] === null) {
                return $header !== null && $header['id'] === self::ID_CLUSTER ? $at : null;
            }
            if ($header['id'] === self::ID_CLUSTER) {
                return $at;
            }
            $at += $header['length'] + $header['size'];
        }

        return null;
    }

    private static function tracksAt(MediaFileWindow $window, int $position): int
    {
        $header = self::headerAt($window, $position);
        if ($header === null || $header['id'] !== MatroskaSegment::ID_TRACKS || $header['size'] === null) {
            return 0;
        }
        $tracks = 0;
        foreach (EbmlReader::children((string) MatroskaSegment::payload($window, $position + $header['length'], $header['size'])) as $entry) {
            $tracks += $entry['id'] === self::ID_TRACK_ENTRY ? 1 : 0;
        }

        return $tracks;
    }

    /** @return array{id: int, size: int|null, length: int}|null */
    private static function headerAt(MediaFileWindow $window, int $position): ?array
    {
        $head = $window->read($position, MatroskaSegment::HEADER_BYTES);

        return $head === null ? null : EbmlReader::elementHeaderAt($head, 0);
    }

    /**
     * The spans with those that touch or overlap made one.
     *
     * @param non-empty-list<array{start: int, end: int}> $spans
     * @return list<array{start: int, end: int}>
     */
    private static function joined(array $spans): array
    {
        $joined = [array_shift($spans)];
        foreach ($spans as $span) {
            $last = count($joined) - 1;
            if ($span['start'] <= $joined[$last]['end']) {
                $joined[$last]['end'] = max($joined[$last]['end'], $span['end']);
                continue;
            }
            $joined[] = $span;
        }

        return $joined;
    }
}
