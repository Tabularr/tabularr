<?php

declare(strict_types=1);

namespace Tests\Support;

/** Builds the bytes of small Matroska files, as FFmpeg lays them out, for tests of what reads them. */
final class MatroskaBytes
{
    public const string EBML = "\x1A\x45\xDF\xA3";
    public const string SEGMENT = "\x18\x53\x80\x67";
    public const string SEEK_HEAD = "\x11\x4D\x9B\x74";
    public const string INFO = "\x15\x49\xA9\x66";
    public const string TRACKS = "\x16\x54\xAE\x6B";
    public const string TAGS = "\x12\x54\xC3\x67";
    public const string ATTACHMENTS = "\x19\x41\xA4\x69";
    public const string CHAPTERS = "\x10\x43\xA7\x70";
    public const string CLUSTER = "\x1F\x43\xB6\x75";
    public const string CUES = "\x1C\x53\xBB\x6B";
    public const string VOID = "\xEC";
    public const string CRC = "\xBF";

    /** An element with a size of four bytes, as a reader meets it. */
    public static function element(string $id, string $payload): string
    {
        return $id . pack('N', 0x10000000 | strlen($payload)) . $payload;
    }

    /** @param array<string, string> $fields the raw value of each further field, by its ID's bytes */
    public static function track(int $number, int $type, array $fields = []): string
    {
        $payload = self::element("\xD7", pack('C', $number)) . self::element("\x83", pack('C', $type));
        foreach ($fields as $id => $value) {
            $payload .= self::element((string) $id, $value);
        }

        return self::element("\xAE", $payload);
    }

    /** A cluster at a time in milliseconds, with a checksum before it, as FFmpeg writes one. */
    public static function cluster(int $milliseconds, string $blocks): string
    {
        return self::element(self::CLUSTER, self::element(self::CRC, 'abcd') . self::element("\xE7", pack('N', $milliseconds)) . self::element("\xA3", $blocks));
    }

    /**
     * A SeekHead of the same length whatever it names.
     *
     * @param array<string, int> $places the place of each element, counted from the first one of the Segment, by its ID's bytes
     */
    public static function seekHead(array $places, int $bytes = 180): string
    {
        $entries = '';
        foreach ($places as $id => $place) {
            $entries .= self::element("\x4D\xBB", self::element("\x53\xAB", (string) $id) . self::element("\x53\xAC", pack('N', $place)));
        }

        return self::element(self::SEEK_HEAD, $entries) . self::empty($bytes - strlen($entries) - 8);
    }

    /** Empty space of this many bytes, of which it takes five itself. */
    public static function empty(int $bytes): string
    {
        return self::element(self::VOID, str_repeat("\0", $bytes - 5));
    }

    public static function file(string ...$elements): string
    {
        return self::element(self::EBML, self::element("\x42\x82", 'matroska')) . self::element(self::SEGMENT, implode('', $elements));
    }
}
