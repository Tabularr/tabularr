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
    private const int ID_CRC = 0xBF;

    public const int ID_ATTACHMENTS = 0x1941A469;
    public const int ID_CHAPTERS = 0x1043A770;

    /** What stands in a Segment beside its clusters. */
    public const array IDS_OF_PARTS = [
        MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS, self::ID_ATTACHMENTS, self::ID_CHAPTERS, MatroskaSegment::ID_CUES,
    ];

    /** The parts whose fields are read to their end, because an edit writes them again. */
    private const array IDS_READ_TO_THEIR_END = [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS];

    /** The elements mkvpropedit writes at the end of a file that has no room for them before its clusters. */
    private const array IDS_AN_EDIT_ADDS = [
        MatroskaSegment::ID_SEEK_HEAD, MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS,
        self::ID_ATTACHMENTS, self::ID_CHAPTERS, self::ID_VOID,
    ];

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

    /** How much of the clusters' content one of {@see contentPlaces()} covers. */
    private const int CONTENT_BYTES = 4096;

    /**
     * @param int<0, max> $fileBytes The size of the file.
     * @param list<array{start: int, end: int}> $spans The parts an edit can change, in file order.
     * @param bool $whole Whether the spans hold every byte an edit can change, which is not so where a
     *                    SeekHead names an element that stands before further clusters, where an element
     *                    does not read, or where much stands after the last one.
     * @param int $tracks How many tracks the file lists.
     * @param bool $mayGrow Whether the file can be one that a program still writes: its Segment has no
     *                      size, and nothing is known to stand after its clusters.
     * @param array<int, array{id: int, bytes: int|null}> $parts Each of {@see IDS_OF_PARTS} the file holds, by its position, and how
     *                        long it says it is.
     * @param array<int, bool> $named Each of those IDs a SeekHead names, and whether such an element stands where it says.
     * @param bool $clean Whether the Segment holds any element, every one before the clusters is one a Segment holds, and the fields of the parts
     *                    an edit writes again fill them.
     * @param int $clustersAt Where the first cluster stands, or the end of the file without one.
     */
    private function __construct(
        public int $fileBytes,
        public array $spans,
        public bool $whole,
        public int $tracks,
        public bool $mayGrow,
        public array $parts,
        public array $named,
        public bool $clean,
        public int $clustersAt,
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

    /**
     * What {@see fromStored()} makes the layout of again, for a process that reads it later.
     *
     * @return array{bytes: int, spans: list<array{start: int, end: int}>, whole: bool, tracks: int, grows: bool, parts: list<array{int, int, int|null}>, named: list<array{int, bool}>, clean: bool, clusters: int}
     */
    public function toStored(): array
    {
        return ['bytes' => $this->fileBytes, 'spans' => $this->spans, 'whole' => $this->whole, 'tracks' => $this->tracks, 'grows' => $this->mayGrow,
            'parts' => array_map(static fn(int $at, array $part): array => [$at, $part['id'], $part['bytes']], array_keys($this->parts), $this->parts),
            'named' => array_map(static fn(int $id, bool $stands): array => [$id, $stands], array_keys($this->named), $this->named), 'clean' => $this->clean, 'clusters' => $this->clustersAt];
    }

    /** @param array<array-key, mixed> $stored What {@see toStored()} gave, or null for anything else. */
    public static function fromStored(array $stored): ?self
    {
        $spans = [];
        foreach (is_array($stored['spans'] ?? null) ? $stored['spans'] : [] as $span) {
            $start = is_array($span) ? $span['start'] ?? null : null;
            $end = is_array($span) ? $span['end'] ?? null : null;
            if (!is_int($start) || !is_int($end) || $start < 0 || $end < $start) {
                return null;
            }
            $spans[] = ['start' => $start, 'end' => $end];
        }
        $parts = [];
        foreach (is_array($stored['parts'] ?? null) ? $stored['parts'] : [] as $part) {
            [$at, $id, $long] = is_array($part) ? [$part[0] ?? null, $part[1] ?? null, $part[2] ?? null] : [null, null, null];
            if (!is_int($at) || !is_int($id)) {
                return null;
            }
            $parts[$at] = ['id' => $id, 'bytes' => is_int($long) ? $long : null];
        }
        $named = [];
        foreach (is_array($stored['named'] ?? null) ? $stored['named'] : [] as $entry) {
            if (is_array($entry) && is_int($entry[0] ?? null)) {
                $named[$entry[0]] = ($entry[1] ?? null) === true;
            }
        }
        $bytes = $stored['bytes'] ?? null;
        $tracks = $stored['tracks'] ?? null;

        return is_int($bytes) && $bytes >= 0 && is_int($tracks) && $spans !== []
            ? new self($bytes, $spans, ($stored['whole'] ?? null) === true, $tracks, ($stored['grows'] ?? null) === true, $parts, $named, ($stored['clean'] ?? null) === true, is_int($stored['clusters'] ?? null) ? $stored['clusters'] : $bytes)
            : null;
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
        $readable = $clean = true;
        while ($at < $segment->end && !($clusterSeen && $seekHeadSeen)) {
            $header = self::headerAt($window, $at);
            if ($header === null) {
                $readable = false;
                break;
            }
            $clusterSeen = $clusterSeen || $header['id'] === self::ID_CLUSTER;
            $clean = $clean && ($clusterSeen || in_array($header['id'], [...self::IDS_OF_PARTS, MatroskaSegment::ID_SEEK_HEAD, self::ID_VOID, self::ID_CRC], true));
            $seekHeadSeen = $seekHeadSeen || $header['id'] === MatroskaSegment::ID_SEEK_HEAD;
            $end = $header['size'] === null
                ? self::endOfUnknownSize($window, $at + $header['length'], $segment->end)
                : $at + $header['length'] + $header['size'];
            $end = min($end, $fileBytes);
            $elements[$at] = ['id' => $header['id'], 'end' => $end];
            $at = $end;
        }
        $readTo = $at;
        $named = self::addNamedElements($window, $segment, $fileBytes, $elements);
        ksort($elements);

        $hasNoSize = (self::headerAt($window, $segment->position)['size'] ?? null) === null;
        $mayGrow = $hasNoSize && (array_last($elements)['id'] ?? null) === self::ID_CLUSTER;

        return self::fromElements($window, $elements, $readTo, $fileBytes, $readable, $mayGrow, $named, $clean && $readable && $elements !== []);
    }

    /**
     * Places in the content of the clusters, which no edit of the header changes, so that a file whose
     * bytes there are others is not the one this layout was read of. They stand at the start and at
     * the end of that content and twice between, and there is none in a file without clusters.
     *
     * @return list<array{offset: int, length: int}>
     */
    public function contentPlaces(): array
    {
        $content = [];
        foreach ($this->spans as $index => $span) {
            $end = $this->spans[$index + 1]['start'] ?? $this->fileBytes;
            if ($end > $span['end']) {
                $content[] = ['start' => $span['end'], 'end' => $end];
            }
        }
        if ($content === []) {
            return [];
        }
        $first = $content[0]['start'];
        $last = $content[count($content) - 1]['end'];
        $places = [];
        foreach ([$first, $first + intdiv($last - $first, 3), $first + intdiv(2 * ($last - $first), 3), $last - self::CONTENT_BYTES] as $wanted) {
            $part = array_find($content, static fn(array $part): bool => $wanted < $part['end']) ?? $content[0];
            $offset = max($part['start'], $wanted);
            $places[$offset] = ['offset' => $offset, 'length' => min(self::CONTENT_BYTES, $part['end'] - $offset)];
        }

        return array_values($places);
    }

    /**
     * Whether what stands in the open file from `$at` on begins as an element an edit of the header adds
     * at the end of a file does, rather than as the picture and sound another program adds there.
     *
     * @param resource $handle
     */
    public static function isAddedByAnEdit($handle, int $at): bool
    {
        $header = self::headerAt(new MediaFileWindow($handle, MatroskaSegment::HEADER_BYTES), $at);

        return $header !== null && $header['size'] !== null && in_array($header['id'], self::IDS_AN_EDIT_ADDS, true);
    }

    /**
     * @param array<int, array{id: int, end: int|null}> $elements Each known element by its position, in file order.
     * @param int<0, max> $fileBytes
     * @param int $readTo Where the read of one element after another ended, past which only a SeekHead named them.
     * @param array<int, bool> $named
     */
    private static function fromElements(MediaFileWindow $window, array $elements, int $readTo, int $fileBytes, bool $readable, bool $mayGrow, array $named, bool $clean): self
    {
        $positions = array_keys($elements);
        // The EBML header and the size of the Segment stand before the first element.
        $spans = [['start' => 0, 'end' => $positions[0] ?? $fileBytes]];
        $whole = $readable && $positions !== [];
        $tracks = 0;
        $clustersAt = array_find_key($elements, static fn(array $element): bool => $element['id'] === self::ID_CLUSTER) ?? $fileBytes;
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

        $parts = [];
        foreach ($elements as $position => ['id' => $id]) {
            $header = in_array($id, self::IDS_OF_PARTS, true) ? self::headerAt($window, $position) : null;
            if ($header !== null && $header['id'] === $id) {
                $parts[$position] = ['id' => $id, 'bytes' => $header['size']];
                $clean = $clean && (!in_array($id, self::IDS_READ_TO_THEIR_END, true) || self::isFilled($window, $position, $header, $fileBytes));
            }
        }

        return new self($fileBytes, self::joined($spans), $whole, $tracks, $mayGrow, $parts, $named, $clean, $clustersAt);
    }

    /**
     * Whether the fields of a part follow one another to its very end, which a part of which only some
     * was written does not.
     *
     * @param array{id: int, size: int|null, length: int} $header
     */
    private static function isFilled(MediaFileWindow $window, int $position, array $header, int $fileBytes): bool
    {
        $at = $position + $header['length'];
        $end = $header['size'] === null ? $fileBytes + 1 : $at + $header['size'];
        while ($at < $end && $end <= $fileBytes) {
            $field = self::headerAt($window, $at);
            if ($field === null || $field['size'] === null) {
                return false;
            }
            $at += $field['length'] + $field['size'];
        }

        return $at === $end;
    }

    /**
     * The part whose head stands at one place of the open file, or null where another element stands there.
     *
     * @param resource $handle
     * @return array{id: int, bytes: int|null}|null
     */
    public static function partAt($handle, int $at): ?array
    {
        $header = self::headerAt(new MediaFileWindow($handle, MatroskaSegment::HEADER_BYTES), $at);

        return $header === null || !in_array($header['id'], self::IDS_OF_PARTS, true) ? null : ['id' => $header['id'], 'bytes' => $header['size']];
    }

    /**
     * The parts that stand behind the clusters of the open file, by their position, read one after another
     * from each of `$places` that no earlier one led past. A read ends at a cluster and at what no
     * Segment holds. What an edit took out stays as bytes in the empty space it left, so such a place is
     * never read by itself.
     *
     * @param resource $handle
     * @param list<int> $places
     * @return array<int, array{id: int, bytes: int|null}>
     */
    public function partsBehindTheClusters($handle, array $places): array
    {
        $window = new MediaFileWindow($handle, self::READ_AHEAD_BYTES);
        $parts = [];
        $readTo = $this->clustersAt;
        sort($places);
        foreach ($places as $at) {
            while ($at >= $readTo && ($header = self::headerAt($window, $at)) !== null && $header['size'] !== null) {
                if (in_array($header['id'], self::IDS_OF_PARTS, true)) {
                    $parts[$at] = ['id' => $header['id'], 'bytes' => $header['size']];
                } elseif (!in_array($header['id'], [MatroskaSegment::ID_SEEK_HEAD, self::ID_VOID, self::ID_CRC], true)) {
                    break;
                }
                $readTo = $at += $header['length'] + $header['size'];
            }
        }

        return $parts;
    }

    /**
     * Adds every element a SeekHead names, and those that a SeekHead named by one names, with no end
     * of their own.
     *
     * @param array<int, array{id: int, end: int|null}> $elements
     * @param-out array<int, array{id: int, end: int|null}> $elements
     * @return array<int, bool> Each of {@see IDS_OF_PARTS} that is named, and whether each entry of it leads to one.
     */
    private static function addNamedElements(MediaFileWindow $window, MatroskaSegment $segment, int $fileBytes, array &$elements): array
    {
        $leads = [];
        $unread = array_keys(array_filter($elements, static fn(array $element): bool => $element['id'] === MatroskaSegment::ID_SEEK_HEAD));
        while (($position = array_pop($unread)) !== null) {
            $header = self::headerAt($window, $position);
            if ($header === null || $header['id'] !== MatroskaSegment::ID_SEEK_HEAD || $header['size'] === null) {
                continue;
            }
            $payload = (string) MatroskaSegment::payload($window, $position + $header['length'], $header['size']);
            foreach ($segment->seekEntries($payload, PHP_INT_MAX) as [$id, $named]) {
                if (in_array($id, self::IDS_OF_PARTS, true)) {
                    $leads[$id] = ($leads[$id] ?? true) && $named < $fileBytes && (self::headerAt($window, $named)['id'] ?? null) === $id;
                }
                if ($named >= $fileBytes) {
                    continue;
                }
                if (isset($elements[$named])) {
                    continue;
                }
                $elements[$named] = ['id' => $id, 'end' => null];
                if ($id === MatroskaSegment::ID_SEEK_HEAD) {
                    $unread[] = $named;
                }
            }
        }

        return $leads;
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
