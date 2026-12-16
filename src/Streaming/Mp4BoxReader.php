<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Walks the boxes of an MP4 file and reads the tables in them, a small piece at a time.
 *
 * A box is a size, a four-letter type and a payload, and its sizes and counts come from a file
 * nobody vouches for. So a box that runs past the box around it, or past the file, ends the walk
 * and is kept as the {@see failure()}, and so does a table with more entries than its box holds.
 * A caller that got nothing asks for the failure to tell a damaged file from one without the box.
 */
final class Mp4BoxReader
{
    /** How many boxes inside one box, or at the top of the file, a walk steps over. */
    private const int MAX_BOXES = 10000;

    /** The longest box header, which is a size and a type with a 64-bit size after them. */
    private const int HEADER_BYTES = 16;

    /** The longest table read, which holds an entry for every frame of a day at 30 frames a second. */
    private const int MAX_TABLE_ENTRIES = 3000000;

    /** How much of a table is in memory at once. It holds whole entries of one, two, and four words. */
    private const int TABLE_CHUNK_BYTES = 65536;

    private const int WORD_BYTES = 4;

    /** The bytes each read from the file brings in, which serves the box headers close after it. */
    private const int READ_AHEAD_BYTES = 4096;

    private readonly MediaFileWindow $window;

    /** @var Result<never>|null */
    private ?Result $failure = null;

    private ?string $cutShort = null;

    /** @param resource $handle */
    public function __construct(
        $handle,
        private readonly int $fileBytes,
    ) {
        $this->window = new MediaFileWindow($handle, self::READ_AHEAD_BYTES);
    }

    /**
     * What stopped a walk or a read, or null when nothing did.
     *
     * @return Result<never>|null
     */
    public function failure(): ?Result
    {
        return $this->failure;
    }

    /** The type of the box whose size ran past the one around it or past the file, or null. */
    public function cutShort(): ?string
    {
        return $this->cutShort;
    }

    /**
     * Yields each box between two positions, as its type, where its payload starts, and its size.
     *
     * @return \Generator<int, array{type: string, start: int, size: int}>
     */
    public function boxes(int $start, int $end): \Generator
    {
        $position = $start;
        for ($seen = 0; $seen < self::MAX_BOXES && $position + 8 <= $end; $seen++) {
            $header = $this->bytes($position, min(self::HEADER_BYTES, $end - $position));
            if ($header === null) {
                return;
            }
            $size = EbmlReader::unsignedInt(substr($header, 0, 4));
            $headerBytes = 8;
            if ($size === 1 && strlen($header) === self::HEADER_BYTES) {
                // The size is in the eight bytes after the type. One past 2^63 comes back negative.
                $size = EbmlReader::unsignedInt(substr($header, 8, 8));
                $headerBytes = self::HEADER_BYTES;
            } elseif ($size === 0) {
                $size = $end - $position;
            }
            if ($size < $headerBytes || $size > $end - $position) {
                $this->cutShort ??= substr($header, 4, 4);
                $this->failure ??= Result::parsingFailure('The box at byte ' . CountFormatter::format($position) . ' has a size that does not fit in the file', LogLevel::Warning);

                return;
            }
            yield ['type' => substr($header, 4, 4), 'start' => $position + $headerBytes, 'size' => $size - $headerBytes];
            $position += $size;
        }
    }

    /** The bytes at a position, or null when the file does not hold them all. */
    public function bytes(int $position, int $length): ?string
    {
        if ($length < 0 || $position > $this->fileBytes - $length) {
            $this->failure ??= Result::parsingFailure('The file ends before byte ' . CountFormatter::format($position) . ' of its index', LogLevel::Warning);

            return null;
        }
        $bytes = $this->window->read($position, $length);
        if ($bytes === null || strlen($bytes) !== $length) {
            $this->failure ??= Result::fileSystemFailure('Could not read the file at byte ' . CountFormatter::format($position) . ': '
                . PhpErrorMessage::last('the read came back short'));

            return null;
        }

        return $bytes;
    }

    /** One 32-bit number of a box, counted in bytes from the start of its payload. */
    public function number(int $position): ?int
    {
        $bytes = $this->bytes($position, self::WORD_BYTES);

        return $bytes === null ? null : EbmlReader::unsignedInt($bytes);
    }

    /**
     * How many entries a table says it has, or null when its box is too small to hold them or they
     * are more than {@see MAX_TABLE_ENTRIES}.
     *
     * @param array{type: string, start: int, size: int} $box
     * @param positive-int $wordsPerEntry
     */
    public function tableEntries(array $box, int $countOffset, int $wordsPerEntry): ?int
    {
        if ($box['size'] < $countOffset + self::WORD_BYTES) {
            $this->failure ??= self::shortTable($box);

            return null;
        }
        $entries = $this->number($box['start'] + $countOffset);
        if ($entries !== null && $entries * $wordsPerEntry * self::WORD_BYTES > $box['size'] - $countOffset - self::WORD_BYTES) {
            $this->failure ??= self::shortTable($box);

            return null;
        }

        return $entries !== null && $entries <= self::MAX_TABLE_ENTRIES ? $entries : null;
    }

    /**
     * Yields the 32-bit numbers of a table in lists, so a long table is never in memory whole.
     * Every list but the last holds the same count, which a table of one, two, or four numbers
     * an entry divides evenly.
     *
     * @return \Generator<int, list<int>>
     */
    public function tableWords(int $position, int $words): \Generator
    {
        $left = $words * self::WORD_BYTES;
        while ($left > 0) {
            $length = min($left, self::TABLE_CHUNK_BYTES);
            $bytes = $this->bytes($position, $length);
            if ($bytes === null) {
                return;
            }
            /** @var array<int, int> $numbers */
            $numbers = unpack('N*', $bytes);
            yield array_values($numbers);
            $position += $length;
            $left -= $length;
        }
    }

    /**
     * Yields the two 32-bit numbers of each entry of a table of pairs.
     *
     * @return \Generator<int, array{int, int}>
     */
    public function tablePairs(int $position, int $entries): \Generator
    {
        foreach ($this->tableWords($position, $entries * 2) as $numbers) {
            for ($at = 0, $count = count($numbers); $at < $count; $at += 2) {
                yield [$numbers[$at], $numbers[$at + 1]];
            }
        }
    }

    /**
     * @param array{type: string, start: int, size: int} $box
     * @return Result<never>
     */
    private static function shortTable(array $box): Result
    {
        return Result::parsingFailure('The ' . $box['type'] . ' table at byte ' . CountFormatter::format($box['start']) . ' says it has more entries than it holds', LogLevel::Warning);
    }
}
