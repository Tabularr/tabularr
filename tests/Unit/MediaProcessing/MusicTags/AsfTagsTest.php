<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use Tests\Support\MusicTags\MusicFixtures;

/**
 * A WMA file keeps its attributes in its ASF header: the Extended Content Description for values up
 * to 64 KB, and the Metadata Library inside the Header Extension for larger ones, so a large cover
 * goes there. The File Properties object's file size follows the new header.
 */
final class AsfTagsTest extends MusicTagFilesTestCase
{
    private const string HEADER = "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C";
    private const string FILE_PROPERTIES = "\xA1\xDC\xAB\x8C\x47\xA9\xCF\x11\x8E\xE4\x00\xC0\x0C\x20\x53\x65";
    private const string EXTENDED_CONTENT = "\x40\xA4\xD0\xD2\x07\xE3\xD2\x11\x97\xF0\x00\xA0\xC9\x5E\xA8\x50";
    private const string HEADER_EXTENSION = "\xB5\x03\xBF\x5F\x2E\xA9\xCF\x11\x8E\xE3\x00\xC0\x0C\x20\x53\x65";
    private const string DATA = "\x36\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C";

    public function testASmallCoverAndTheGainsGoInTheExtendedContentDescription(): void
    {
        $path = $this->file('song.wma', self::wma([['WM/AlbumTitle', 0, self::utf16('Album')], ['replaygain_track_gain', 0, self::utf16('+1.00 dB')]]));

        $bytes = $this->write($path, self::gains(self::cover()));
        $contents = $this->read($this->file('song-out.wma', $bytes));

        self::assertSame('Album', $contents->value('WM/AlbumTitle'));
        self::assertSame('-6.20 dB', $contents->value('REPLAYGAIN_TRACK_GAIN'));
        self::assertSame(1, count(array_filter($contents->fields, static fn(array $field): bool => strcasecmp($field[0], 'REPLAYGAIN_TRACK_GAIN') === 0)));
        self::assertSame([self::cover()], array_map(static fn(EmbeddedPicture $picture): string => $picture->bytes, $contents->covers()));
        self::assertStringEndsWith(self::dataObject(), $bytes);
        self::assertSame(strlen($bytes), MusicFixtures::int('P', $bytes, (int) strpos($bytes, self::FILE_PROPERTIES) + 40), 'The File Properties object records the new size.');
    }

    public function testACoverLargerThan64KbGoesInTheMetadataLibrary(): void
    {
        $path = $this->file('big.wma', self::wma([]));
        $big = self::cover() . str_repeat("\x00", 70000);

        $bytes = $this->write($path, new MusicTagEdit([], [], new EmbeddedPicture(3, 'image/jpeg', $big)));
        $contents = $this->read($this->file('big-out.wma', $bytes));

        self::assertSame([$big], array_map(static fn(EmbeddedPicture $picture): string => $picture->bytes, $contents->covers()));
        self::assertStringContainsString("\x94\x1C\x23\x44\x98\x94\xD1\x49", $bytes, 'A Metadata Library object holds it.');
    }

    /**
     * A WMA header with File Properties, an Extended Content Description of these attributes, and a
     * Header Extension, followed by a data object.
     *
     * @param list<array{0: string, 1: int, 2: string}> $attributes
     */
    private static function wma(array $attributes): string
    {
        $content = pack('v', count($attributes));
        foreach ($attributes as [$name, $type, $value]) {
            $encoded = self::utf16($name);
            $content .= pack('v', strlen($encoded)) . $encoded . pack('vv', $type, strlen($value)) . $value;
        }
        $properties = str_repeat("\x07", 16) . pack('P', 0) . str_repeat("\x00", 56);
        $extension = str_repeat("\x11", 16) . pack('v', 6) . pack('V', 0);
        $objects = self::object(self::FILE_PROPERTIES, $properties) . self::object(self::EXTENDED_CONTENT, $content) . self::object(self::HEADER_EXTENSION, $extension);
        $header = self::HEADER . pack('P', 30 + strlen($objects)) . pack('V', 3) . "\x01\x02" . $objects;

        return $header . self::dataObject();
    }

    /** @return non-empty-string */
    private static function dataObject(): string
    {
        $content = str_repeat("\x00", 16) . MusicFixtures::AUDIO;

        return self::DATA . pack('P', 24 + strlen($content)) . $content;
    }

    private static function object(string $guid, string $content): string
    {
        return $guid . pack('P', 24 + strlen($content)) . $content;
    }

    private static function utf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16LE', 'UTF-8') . "\x00\x00";
    }
}
