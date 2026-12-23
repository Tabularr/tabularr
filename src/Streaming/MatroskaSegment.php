<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Where the Segment of a Matroska file starts and ends, and the reads every walk over its top-level
 * elements shares.
 *
 * The keyframe index of the player and the subtitle reader both open a file through
 * {@see self::open()}, so a file one of them calls Matroska the other does too, and a size or
 * position past the end of the file fails both with the same sentence.
 */
final readonly class MatroskaSegment
{
    public const int ID_EBML = 0x1A45DFA3;
    public const int ID_SEGMENT = 0x18538067;
    public const int ID_SEEK_HEAD = 0x114D9B74;
    public const int ID_INFO = 0x1549A966;
    public const int ID_TIMESTAMP_SCALE = 0x2AD7B1;
    public const int ID_TRACKS = 0x1654AE6B;
    public const int ID_CUES = 0x1C53BB6B;
    public const int ID_TAGS = 0x1254C367;

    /** The timestamp scale a file without one in its Info has, a millisecond in nanoseconds. */
    public const int DEFAULT_TIMESTAMP_SCALE = 1000000;

    private const int ID_SEEK = 0x4DBB;
    private const int ID_SEEK_ID = 0x53AB;
    private const int ID_SEEK_POSITION = 0x53AC;

    /** The bytes one header read asks for, enough for the longest ID and size. */
    public const int HEADER_BYTES = 12;

    /**
     * @param int $position Where the Segment element starts in the file.
     * @param int $start Where its payload starts, which every position its elements name counts from.
     * @param int $end Where its payload ends, the end of the file for a Segment of unknown size.
     */
    public function __construct(
        public int $position,
        public int $start,
        public int $end,
    ) {}

    /**
     * Reads the EBML header and the Segment's header, null when the file does not begin as a
     * Matroska file does.
     *
     * @return Result<MatroskaSegment|null>
     */
    public static function open(MediaFileWindow $window, int $fileBytes): Result
    {
        $head = $window->read(0, self::HEADER_BYTES);
        if ($head === null) {
            return self::readFailure(0);
        }
        $header = EbmlReader::elementHeaderAt($head, 0);
        if ($header === null || $header['id'] !== self::ID_EBML || $header['size'] === null) {
            return self::none();
        }
        if ($header['size'] > $fileBytes - $header['length']) {
            return self::pastTheEnd('The EBML header', 0);
        }
        $position = $header['length'] + $header['size'];
        $head = $window->read($position, self::HEADER_BYTES);
        if ($head === null) {
            return self::readFailure($position);
        }
        $segment = EbmlReader::elementHeaderAt($head, 0);
        if ($segment === null || $segment['id'] !== self::ID_SEGMENT) {
            return self::none();
        }
        $start = $position + $segment['length'];
        if ($segment['size'] !== null && $segment['size'] > $fileBytes - $start) {
            return self::pastTheEnd('The Segment', $position);
        }

        return Result::successWithNullableObject(
            new self($position, $start, $segment['size'] === null ? $fileBytes : $start + $segment['size']),
            self::class,
        );
    }

    /**
     * The file position of each element a SeekHead names, by the element's ID, the first entry of
     * each ID only. A position past the end of the file is false.
     *
     * @return array<int, int|false>
     */
    public function seekPositions(string $seekHeadPayload, int $fileBytes): array
    {
        $positions = [];
        foreach ($this->entriesOf($seekHeadPayload, $fileBytes) as [$id, $position]) {
            $positions[$id] ??= $position;
        }

        return $positions;
    }

    /**
     * Each element a SeekHead names, as its ID and its position in the file, in the order it names
     * them. An entry past the end of the file is left out.
     *
     * @return list<array{int, int}>
     */
    public function seekEntries(string $seekHeadPayload, int $fileBytes): array
    {
        $entries = [];
        foreach ($this->entriesOf($seekHeadPayload, $fileBytes) as [$id, $position]) {
            if ($position !== false && $position < $fileBytes) {
                $entries[] = [$id, $position];
            }
        }

        return $entries;
    }

    /** @return \Generator<int, array{int, int|false}> */
    private function entriesOf(string $seekHeadPayload, int $fileBytes): \Generator
    {
        foreach (EbmlReader::children($seekHeadPayload) as $seek) {
            if ($seek['id'] !== self::ID_SEEK) {
                continue;
            }
            $seekId = null;
            $seekPosition = null;
            foreach (EbmlReader::children($seek['data']) as $field) {
                if ($field['id'] === self::ID_SEEK_ID) {
                    $seekId = EbmlReader::unsignedInt($field['data']);
                } elseif ($field['id'] === self::ID_SEEK_POSITION) {
                    $seekPosition = $field['data'];
                }
            }
            if ($seekId === null || $seekPosition === null) {
                continue;
            }
            $offset = EbmlReader::boundedInt($seekPosition, $fileBytes - $this->start);
            yield [$seekId, $offset === null ? false : $this->start + $offset];
        }
    }

    /** The timestamp scale an Info payload names, null when it names none. */
    public static function timestampScale(string $infoPayload): ?int
    {
        foreach (EbmlReader::children($infoPayload) as $field) {
            if ($field['id'] === self::ID_TIMESTAMP_SCALE) {
                return EbmlReader::unsignedInt($field['data']);
            }
        }

        return null;
    }

    /** Reads an element's payload, empty past the in-memory bound and null on a failed or short read. */
    public static function payload(MediaFileWindow $window, int $position, int $size): ?string
    {
        if ($size <= 0 || $size > EbmlReader::MAX_ELEMENT_BYTES) {
            return '';
        }
        $data = $window->read($position, $size);

        return $data === null || strlen($data) !== $size ? null : $data;
    }

    /** @return Result<never> */
    public static function pastTheEnd(string $what, int $position): Result
    {
        return Result::parsingFailure($what . ' at byte ' . CountFormatter::format($position) . ' runs past the end of the file', LogLevel::Warning);
    }

    /** @return Result<never> */
    public static function readFailure(int $position): Result
    {
        return Result::fileSystemFailure('Could not read the file at byte ' . CountFormatter::format($position) . ': '
            . PhpErrorMessage::last('the read came back short'));
    }

    /** @return Result<MatroskaSegment|null> */
    private static function none(): Result
    {
        return Result::successWithNullableObject(null, self::class);
    }
}
