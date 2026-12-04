<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * The bytes of small picture subtitles for a test: PGS display sets and VobSub packs, each made by
 * hand the way a Blu-ray or a DVD rip writes them.
 */
final class PictureSubtitles
{
    public const int EPOCH_START = 0x80;

    public const int NORMAL = 0x00;

    /**
     * A PGS display set: a composition with its state and its count of pictures, a window, a
     * palette, a picture when it shows one, and the end, all at one time.
     *
     * @param int<0, 255> $state
     * @param int<0, 255> $objects
     */
    public static function pgsSet(int $ms, int $state, int $objects, int $decodeMs = 0): string
    {
        $composition = pack('nnC', 1920, 1080, 0x10) . pack('n', 7) . chr($state) . "\x00\x00" . chr($objects)
            . ($objects > 0 ? "\x00\x00\x00\x00\x03\x00\x03\x00" : '');
        $set = self::pgsSegment(0x16, $ms, $decodeMs, $composition)
            . self::pgsSegment(0x17, $ms, $decodeMs, "\x01\x00\x00\x00\x00\x00\x07\x80\x00\x40");
        if ($objects > 0) {
            $set .= self::pgsSegment(0x14, $ms, $decodeMs, "\x00\x00\x10\x80\x80\x80\x80")
                . self::pgsSegment(0x15, $ms, $decodeMs, "\x00\x00\x00\xC0\x00\x00\x08\x00\x10\x00\x08\x00\x00\x00\x00");
        }

        return $set . self::pgsSegment(0x80, $ms, $decodeMs, '');
    }

    /**
     * One DVD picture in one 2,048-byte pack: an MPEG-2 pack header, a private stream packet of
     * the given stream with the picture unit, whose second control sequence clears it after the
     * given time, and a padding packet.
     *
     * @param int<0, 255> $stream
     */
    public static function vobSubPicture(int $stream, int $shownForMs): string
    {
        $pixels = "\x11\x22\x33\x44";
        $first = 4 + strlen($pixels);
        $second = $first + 6;
        $stop = intdiv($shownForMs * 90, 1024);
        $control = pack('nn', 0, $second) . "\x01\xFF" . pack('nn', $stop, $second) . "\x02\xFF";
        $unit = pack('nn', 4 + strlen($pixels) + strlen($control), $first) . $pixels . $control;
        $payload = "\x81\x80\x05\x21\x00\x01\x00\x01" . chr($stream) . $unit;
        $pack = "\x00\x00\x01\xBA\x44\x00\x04\x00\x04\x01\x01\x89\xC3\xF8" . "\x00\x00\x01\xBD" . pack('n', strlen($payload)) . $payload;
        $padding = 2048 - strlen($pack) - 6;

        return $pack . "\x00\x00\x01\xBE" . pack('n', $padding) . str_repeat("\xFF", $padding);
    }

    /** @param int<0, 255> $type */
    private static function pgsSegment(int $type, int $ms, int $decodeMs, string $data): string
    {
        return 'PG' . pack('NN', $ms * 90, $decodeMs * 90) . chr($type) . pack('n', strlen($data)) . $data;
    }
}
