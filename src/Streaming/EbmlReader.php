<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Decodes EBML, the element format Matroska files are built from.
 *
 * Every element is an ID and a size, both variable-length integers, followed by its payload.
 * Every method reads a buffer in memory, which {@see MatroskaFileWindow} fills from the file.
 */
final class EbmlReader
{
    /** The largest metadata element read into memory, which bounds a corrupt size field. */
    public const int MAX_ELEMENT_BYTES = 64 * 1024 * 1024;

    /** The most children read of one element that is not an index. A file has at most 126 tracks. */
    private const int MAX_CHILDREN = 10000;

    /**
     * Decodes the element header at an offset of a buffer, null when it is cut off or bad.
     *
     * The length counts the ID and size bytes, and a null size means an unknown size.
     *
     * @return array{id: int, size: int|null, length: int}|null
     */
    public static function elementHeaderAt(string $buffer, int $offset): ?array
    {
        $id = self::vintAt($buffer, $offset, true);
        if ($id === null || $id['value'] === null) {
            return null;
        }
        $size = self::vintAt($buffer, $id['next'], false);
        if ($size === null) {
            return null;
        }

        return ['id' => $id['value'], 'size' => $size['value'], 'length' => $size['next'] - $offset];
    }

    /**
     * Each child element of a payload, one at a time, so a payload of many small elements costs
     * no list of them. It ends after {@see MAX_CHILDREN}.
     *
     * @return \Generator<int, array{id: int, data: string}>
     */
    public static function children(string $payload): \Generator
    {
        $seen = 0;
        foreach (self::childSpans($payload, 0, strlen($payload)) as $span) {
            if (++$seen > self::MAX_CHILDREN) {
                return;
            }
            yield ['id' => $span['id'], 'data' => substr($payload, $span['start'], $span['size'])];
        }
    }

    /**
     * Decodes a variable-length integer inside a buffer.
     *
     * An ID keeps its length marker. A size drops it, and an all-ones size means unknown,
     * which comes back as a null value.
     *
     * @return array{value: int|null, next: int}|null
     */
    public static function vintAt(string $buffer, int $offset, bool $keepMarker): ?array
    {
        if ($offset >= strlen($buffer)) {
            return null;
        }
        $length = self::vintLength(ord($buffer[$offset]));
        if ($length > 8 || ($keepMarker && $length > 4) || $offset + $length > strlen($buffer)) {
            return null;
        }

        return ['value' => self::decodeVint(substr($buffer, $offset, $length), $keepMarker), 'next' => $offset + $length];
    }

    /**
     * Yields each child element inside a buffer range without copying its payload.
     *
     * Each entry is the child's ID, the offset of its payload and its size. The walk stops
     * at a header it cannot decode or a child that runs past the end of the range.
     *
     * @return \Generator<int, array{id: int, start: int, size: int}>
     */
    public static function childSpans(string $buffer, int $start, int $end): \Generator
    {
        $offset = $start;
        while ($offset < $end) {
            $id = self::vintAt($buffer, $offset, true);
            if ($id === null || $id['value'] === null) {
                return;
            }
            $size = self::vintAt($buffer, $id['next'], false);
            if ($size === null || $size['value'] === null || $size['value'] > $end - $size['next']) {
                return;
            }
            yield ['id' => $id['value'], 'start' => $size['next'], 'size' => $size['value']];
            $offset = $size['next'] + $size['value'];
        }
    }

    /**
     * An unsigned payload no larger than the limit, or null.
     *
     * Eight bytes can hold a value past PHP_INT_MAX, which unsignedInt() wraps negative, so
     * a negative value is out of range as well.
     */
    public static function boundedInt(string $data, int $limit): ?int
    {
        if (strlen($data) > 8) {
            return null;
        }
        $value = self::unsignedInt($data);

        return $value >= 0 && $value <= $limit ? $value : null;
    }

    /** A big-endian unsigned integer payload, reading at most eight bytes. */
    public static function unsignedInt(string $data): int
    {
        $value = 0;
        $length = min(strlen($data), 8);
        for ($i = 0; $i < $length; $i++) {
            $value = ($value << 8) | ord($data[$i]);
        }

        return $value;
    }

    /** The byte count a variable-length integer announces in its first byte, 9 for none. */
    private static function vintLength(int $firstByte): int
    {
        $length = 1;
        while ($length <= 8 && ($firstByte & (0x80 >> ($length - 1))) === 0) {
            $length++;
        }

        return $length;
    }

    /** Decodes a complete variable-length integer, null for an unknown size. */
    private static function decodeVint(string $bytes, bool $keepMarker): ?int
    {
        $length = strlen($bytes);
        $value = $keepMarker ? ord($bytes[0]) : ord($bytes[0]) & (0xFF >> $length);
        $allOnes = $value === (0xFF >> $length);
        for ($i = 1; $i < $length; $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
            $allOnes = $allOnes && ord($bytes[$i]) === 0xFF;
        }

        return !$keepMarker && $allOnes ? null : $value;
    }
}
