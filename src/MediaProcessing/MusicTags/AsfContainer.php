<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of a WMA file, which are attributes in its ASF header: the Extended Content Description
 * object holds attributes of up to 64 KB, and the Metadata Library object, inside the Header
 * Extension object, holds larger ones, such as a large picture.
 *
 * Every ASF object is a 16-byte GUID, a 64-bit little-endian size, and its content, and the header
 * object holds the others, with their count. An attribute has a UTF-16LE name, a value type, where
 * 0 is UTF-16LE text and 1 is bytes, and the value. A picture is the attribute `WM/Picture`: a
 * picture type, the picture's length, its MIME type and description in UTF-16LE, and its bytes.
 *
 * A write builds the header again with the edit made in both objects, a picture over 64 KB going
 * into the Metadata Library, sets the file size the File Properties object records, and copies the
 * data object and everything after it as they were. The data packets and the index count packets,
 * not bytes from the start of the file, so a larger header moves nothing they name.
 */
final class AsfContainer implements MusicTagContainer
{
    private const string HEADER = "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C";

    private const string EXTENDED_CONTENT = "\x40\xA4\xD0\xD2\x07\xE3\xD2\x11\x97\xF0\x00\xA0\xC9\x5E\xA8\x50";

    private const string FILE_PROPERTIES = "\xA1\xDC\xAB\x8C\x47\xA9\xCF\x11\x8E\xE4\x00\xC0\x0C\x20\x53\x65";

    private const string HEADER_EXTENSION = "\xB5\x03\xBF\x5F\x2E\xA9\xCF\x11\x8E\xE3\x00\xC0\x0C\x20\x53\x65";

    private const string METADATA_LIBRARY = "\x94\x1C\x23\x44\x98\x94\xD1\x49\xA1\x41\x1D\x13\x4E\x45\x70\x54";

    private const string PICTURE = 'WM/Picture';

    private const int TEXT = 0;

    private const int BYTES = 1;

    /** The largest value an Extended Content Description attribute holds. */
    private const int SMALL_VALUE = 0xFFFF;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $header = $this->header($in, $size);
        if (is_string($header)) {
            return $header;
        }
        $fields = [];
        $pictures = [];
        foreach ($this->attributes($header['objects']) as $attribute) {
            if ($attribute['type'] === self::TEXT) {
                $fields[] = [$attribute['name'], self::fromUtf16($attribute['value'])];
            } elseif (strcasecmp($attribute['name'], self::PICTURE) === 0) {
                $picture = self::picture($attribute['value']);
                if ($picture !== null) {
                    $pictures[] = $picture;
                }
            }
        }

        return new MusicTagContents($format, $fields, $pictures);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $header = $this->header($in, $size);
        if (is_string($header)) {
            return $header;
        }
        $cover = $edit->cover === null ? null : self::pictureValue($edit->cover);
        $large = $cover !== null && strlen($cover) > self::SMALL_VALUE;
        $objects = [];
        $hasContent = false;
        $hasLibrary = false;
        foreach ($header['objects'] as $object) {
            if ($object['guid'] === self::EXTENDED_CONTENT) {
                $object['content'] = $this->editedContent($object['content'], $edit, $large ? null : $cover);
                $hasContent = true;
            } elseif ($object['guid'] === self::HEADER_EXTENSION) {
                $extension = $this->editedExtension($object['content'], $edit, $large ? $cover : null);
                if ($extension === null) {
                    return 'its header extension is damaged';
                }
                $object['content'] = $extension['content'];
                $hasLibrary = $extension['library'];
            }
            $objects[] = $object;
        }
        if (!$hasContent) {
            $objects[] = ['guid' => self::EXTENDED_CONTENT, 'content' => $this->editedContent("\x00\x00", $edit, $large ? null : $cover)];
        }
        if ($large && !$hasLibrary) {
            return 'its header has no extension object to hold a cover larger than 64 KB';
        }
        $body = '';
        foreach ($objects as $object) {
            $body .= self::object($object['guid'], $object['content']);
        }
        $newHeader = self::HEADER . pack('P', 30 + strlen($body)) . pack('V', count($objects)) . $header['reserved'] . $body;
        $newSize = $size - $header['size'] + strlen($newHeader);
        $properties = strpos($newHeader, self::FILE_PROPERTIES, 30);
        if ($properties !== false) {
            $newHeader = substr_replace($newHeader, pack('P', $newSize), $properties + 40, 8);
        }
        if (!Streams::write($out, $newHeader)) {
            return 'the new copy could not be written';
        }

        return Streams::copy($in, $out, $header['size'], $size - $header['size']) ? null : 'its audio could not be copied';
    }

    /**
     * The header object's size, its two reserved bytes, and the objects inside it, or why it could
     * not be read.
     *
     * @param resource $in
     * @return array{size: int, reserved: string, objects: list<array{guid: string, content: string}>}|string
     */
    private function header($in, int $size): array|string
    {
        $head = Streams::read($in, 0, 30);
        $headerSize = $head === null ? null : Bytes::u64le($head, 16);
        if ($head === null || !str_starts_with($head, self::HEADER) || $headerSize === null || $headerSize < 30 || $headerSize > $size) {
            return 'its ASF header is damaged';
        }
        $bytes = Streams::read($in, 0, $headerSize);
        if ($bytes === null) {
            return 'its ASF header could not be read';
        }
        $objects = self::objects($bytes, 30, $headerSize);
        if ($objects === null) {
            return 'an object of its ASF header runs past the end of the header';
        }

        return ['size' => $headerSize, 'reserved' => substr($head, 28, 2), 'objects' => $objects];
    }

    /**
     * The objects from `$start` to `$end`, or null when one runs past `$end`.
     *
     * @return list<array{guid: string, content: string}>|null
     */
    private static function objects(string $bytes, int $start, int $end): ?array
    {
        $objects = [];
        $at = $start;
        while ($at + 24 <= $end) {
            $length = Bytes::u64le($bytes, $at + 16);
            if ($length === null || $length < 24 || $at + $length > $end) {
                return null;
            }
            $objects[] = ['guid' => substr($bytes, $at, 16), 'content' => substr($bytes, $at + 24, $length - 24)];
            $at += $length;
        }

        return $objects;
    }

    private static function object(string $guid, string $content): string
    {
        return $guid . pack('P', 24 + strlen($content)) . $content;
    }

    /**
     * Every attribute of both objects, each with its name in UTF-8, its value type, and its value.
     *
     * @param list<array{guid: string, content: string}> $objects
     * @return list<array{name: string, type: int, value: string}>
     */
    private function attributes(array $objects): array
    {
        $attributes = [];
        foreach ($objects as $object) {
            if ($object['guid'] === self::EXTENDED_CONTENT) {
                $attributes = [...$attributes, ...(self::contentAttributes($object['content']) ?? [])];
            }
            if ($object['guid'] === self::HEADER_EXTENSION) {
                foreach (self::objects($object['content'], 22, strlen($object['content'])) ?? [] as $inner) {
                    if ($inner['guid'] === self::METADATA_LIBRARY) {
                        $attributes = [...$attributes, ...(self::libraryAttributes($inner['content']) ?? [])];
                    }
                }
            }
        }

        return $attributes;
    }

    /** @return list<array{name: string, type: int, value: string, raw: string}>|null */
    private static function contentAttributes(string $content): ?array
    {
        $count = Bytes::u16le($content, 0);
        if ($count === null) {
            return null;
        }
        $attributes = [];
        $at = 2;
        for ($i = 0; $i < $count; $i++) {
            $nameLength = Bytes::u16le($content, $at);
            $type = Bytes::u16le($content, $at + 2 + (int) $nameLength);
            $valueLength = Bytes::u16le($content, $at + 4 + (int) $nameLength);
            if ($nameLength === null || $type === null || $valueLength === null || $at + 6 + $nameLength + $valueLength > strlen($content)) {
                return null;
            }
            $length = 6 + $nameLength + $valueLength;
            $attributes[] = [
                'name' => rtrim(self::fromUtf16(substr($content, $at + 2, $nameLength)), "\x00"),
                'type' => $type,
                'value' => substr($content, $at + 6 + $nameLength, $valueLength),
                'raw' => substr($content, $at, $length),
            ];
            $at += $length;
        }

        return $attributes;
    }

    /** @return list<array{name: string, type: int, value: string, raw: string}>|null */
    private static function libraryAttributes(string $content): ?array
    {
        $count = Bytes::u16le($content, 0);
        if ($count === null) {
            return null;
        }
        $attributes = [];
        $at = 2;
        for ($i = 0; $i < $count; $i++) {
            $nameLength = Bytes::u16le($content, $at + 4);
            $type = Bytes::u16le($content, $at + 6);
            $valueLength = Bytes::u32le($content, $at + 8);
            if ($nameLength === null || $type === null || $valueLength === null || $at + 12 + $nameLength + $valueLength > strlen($content)) {
                return null;
            }
            $length = 12 + $nameLength + $valueLength;
            $attributes[] = [
                'name' => rtrim(self::fromUtf16(substr($content, $at + 12, $nameLength)), "\x00"),
                'type' => $type,
                'value' => substr($content, $at + 12 + $nameLength, $valueLength),
                'raw' => substr($content, $at, $length),
            ];
            $at += $length;
        }

        return $attributes;
    }

    /** The Extended Content Description's content with the edit made, and a cover that fits in it. */
    private function editedContent(string $content, MusicTagEdit $edit, ?string $cover): string
    {
        $kept = '';
        $count = 0;
        foreach (self::contentAttributes($content) ?? [] as $attribute) {
            if ($this->drops($attribute, $edit)) {
                continue;
            }
            $kept .= $attribute['raw'];
            $count++;
        }
        foreach ($edit->set as $name => $value) {
            $kept .= self::contentAttribute((string) $name, self::TEXT, self::toUtf16($value));
            $count++;
        }
        if ($cover !== null) {
            $kept .= self::contentAttribute(self::PICTURE, self::BYTES, $cover);
            $count++;
        }

        return pack('v', $count) . $kept;
    }

    /**
     * The Header Extension's content with the edit made in its Metadata Library, a cover too large
     * for the Extended Content Description added there, and whether it has a Metadata Library to add
     * one to, or null when its objects cannot be read.
     *
     * @return array{content: string, library: bool}|null
     */
    private function editedExtension(string $content, MusicTagEdit $edit, ?string $cover): ?array
    {
        $dataSize = Bytes::u32le($content, 18);
        $inner = self::objects($content, 22, strlen($content));
        if ($dataSize === null || $inner === null) {
            return null;
        }
        $objects = '';
        $library = false;
        foreach ($inner as $object) {
            if ($object['guid'] === self::METADATA_LIBRARY) {
                $object['content'] = $this->editedLibrary($object['content'], $edit, $cover);
                $library = true;
            }
            $objects .= self::object($object['guid'], $object['content']);
        }
        if (!$library && $cover !== null) {
            $objects .= self::object(self::METADATA_LIBRARY, $this->editedLibrary("\x00\x00", $edit, $cover));
            $library = true;
        }

        return ['content' => substr($content, 0, 18) . pack('V', strlen($objects)) . $objects, 'library' => $library];
    }

    private function editedLibrary(string $content, MusicTagEdit $edit, ?string $cover): string
    {
        $kept = '';
        $count = 0;
        foreach (self::libraryAttributes($content) ?? [] as $attribute) {
            if ($this->drops($attribute, $edit)) {
                continue;
            }
            $kept .= $attribute['raw'];
            $count++;
        }
        if ($cover !== null) {
            $name = self::toUtf16(self::PICTURE);
            $kept .= pack('vvvvV', 0, 0, strlen($name), self::BYTES, strlen($cover)) . $name . $cover;
            $count++;
        }

        return pack('v', $count) . $kept;
    }

    /** @param array{name: string, type: int, value: string, raw: string} $attribute */
    private function drops(array $attribute, MusicTagEdit $edit): bool
    {
        if ($attribute['type'] === self::TEXT && $edit->drops($attribute['name'])) {
            return true;
        }
        if (strcasecmp($attribute['name'], self::PICTURE) !== 0) {
            return false;
        }
        $picture = self::picture($attribute['value']);

        return $picture !== null && $edit->dropsPicture($picture);
    }

    private static function contentAttribute(string $name, int $type, string $value): string
    {
        $encoded = self::toUtf16($name);

        return pack('v', strlen($encoded)) . $encoded . pack('vv', $type, strlen($value)) . $value;
    }

    /** The picture in a `WM/Picture` value, or null when its lengths run past it. */
    private static function picture(string $value): ?EmbeddedPicture
    {
        $length = Bytes::u32le($value, 1);
        if ($length === null) {
            return null;
        }
        $at = 5;
        $strings = [];
        for ($i = 0; $i < 2; $i++) {
            $end = $at;
            while ($end + 1 < strlen($value) && substr($value, $end, 2) !== "\x00\x00") {
                $end += 2;
            }
            $strings[] = self::fromUtf16(substr($value, $at, $end - $at));
            $at = $end + 2;
        }
        if ($at + $length > strlen($value)) {
            return null;
        }

        return new EmbeddedPicture(ord($value[0]), $strings[0], substr($value, $at, $length), $strings[1]);
    }

    private static function pictureValue(EmbeddedPicture $picture): string
    {
        return chr($picture->type & 0xFF) . pack('V', strlen($picture->bytes)) . self::toUtf16($picture->mime) . self::toUtf16('') . $picture->bytes;
    }

    /** UTF-8 text as UTF-16LE with its terminating zero, as ASF stores names and text. */
    private static function toUtf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16LE', 'UTF-8') . "\x00\x00";
    }

    private static function fromUtf16(string $bytes): string
    {
        return rtrim(mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE'), "\x00");
    }
}
