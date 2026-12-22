<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * Writes the blocks of one VobSub track into the `.sub` and `.idx` files `mkvextract tracks` writes,
 * following mkvextract 92.0's and 104.0's `xtr_vobsub.cpp` and `spu.cpp`, which are the same in both.
 *
 * Each block is a DVD subpicture. Where the block lasts a time and the subpicture's own stop time
 * differs from it by a millisecond or more, mkvextract writes the block's duration into the
 * subpicture, and so does this class. The subpicture is then wrapped in MPEG program stream packs of
 * 2,048 bytes, as the `.sub` file holds them, and the `.idx` file lists where each one starts, after
 * the header the track's CodecPrivate holds and the language mkvextract names
 * ({@see MkvExtractLanguage}).
 *
 * mkvextract reads a subpicture's control sequences without checking where the block ends, so a
 * block whose control sequences point past its end gives bytes no other code can promise. Such a
 * block, and one that starts before 0, answers null from {@see self::frame()}, and the reader leaves
 * the track to mkvextract.
 */
final class MkvExtractVobSub
{
    /** The first line of every `.idx` file, which mkvextract writes when the CodecPrivate does not start with it. */
    private const string HEADER_LINE = "# VobSub index file, v7 (do not modify this line!)\n";

    /** The bytes of one pack, a program stream pack header and one PES packet. */
    private const int PACK_BYTES = 2048;

    /** The pack header mkvextract writes, 14 bytes. */
    private const int PACK_HEADER_BYTES = 14;

    /** The PES header of a pack's first packet, with its time and the substream number, 15 bytes. */
    private const int FIRST_PES_HEADER_BYTES = 15;

    /** The PES header of every later packet, without a time, 10 bytes. */
    private const int NEXT_PES_HEADER_BYTES = 10;

    /** The substream number of the only track of a `.sub` file. */
    private const int SUBSTREAM = 0x20;

    /** The stop display command of a control sequence. */
    private const int STOP_DISPLAY = 0x02;

    /** The bytes each control command takes after its own byte, for the commands mkvextract steps over. */
    private const array COMMAND_BYTES = [0x00 => 0, 0x01 => 0, 0x03 => 2, 0x04 => 2, 0x05 => 6, 0x06 => 4];

    /** The bytes of the `.sub` file written so far, where the next subpicture starts. */
    private int $subBytes = 0;

    /** @var list<string> each subpicture's line of the `.idx` file */
    private array $entries = [];

    /** @param string $language the code {@see MkvExtractLanguage} gives for the track */
    public function __construct(
        private readonly string $codecPrivate,
        private readonly string $language,
        private readonly bool $windowsNewlines,
    ) {}

    /**
     * Whether mkvextract's `.idx` header can be written from this CodecPrivate: no NUL byte before its
     * end, where mkvextract would stop writing, and no byte past ASCII where mkvextract compares it
     * with its first line, which it does without regard to case and by the locale.
     */
    public static function writesHeader(string $codecPrivate): bool
    {
        $header = rtrim($codecPrivate, "\0");

        return !str_contains($header, "\0") && preg_match('/[\x80-\xFF]/', substr(ltrim($header, " \t\r\n\0"), 0, strlen(self::HEADER_LINE))) !== 1;
    }

    /** The bytes the block adds to the `.sub` file, null when they cannot be written as mkvextract writes them. */
    public function frame(MatroskaSubtitleFrame $frame): ?string
    {
        if ($frame->timestampNs < 0) {
            return null;
        }
        $data = $frame->data;
        if ($frame->durationNs > 0) {
            $stop = self::stopDisplayPosition($data);
            if ($stop === false) {
                return null;
            }
            if ($stop !== null && $stop + 2 <= strlen($data)) {
                $current = intdiv(((ord($data[$stop]) << 8) | ord($data[$stop + 1])) * 1024 * 100000, 9);
                if (abs($current - $frame->durationNs) >= 1000000) {
                    $date = intdiv(intdiv($frame->durationNs * 9, 100000), 1024) & 0xFFFF;
                    $data = substr_replace($data, pack('n', $date), $stop, 2);
                }
            }
        }
        if (strlen($data) < 4) {
            return '';
        }
        $ms = intdiv($frame->timestampNs, 1000000);
        $this->entries[] = sprintf(
            "timestamp: %02d:%02d:%02d:%03d, filepos: %x%08x\n",
            intdiv($ms, 3600000) % 60,
            intdiv($ms, 60000) % 60,
            intdiv($ms, 1000) % 60,
            $ms % 1000,
            $this->subBytes >> 32,
            $this->subBytes & 0xFFFFFFFF,
        );
        $packs = self::packs($data, intdiv($frame->timestampNs * 9, 100000));
        $this->subBytes += strlen($packs);

        return $packs;
    }

    /** The whole `.idx` file, once every block is written. */
    public function idx(): string
    {
        $header = rtrim($this->codecPrivate, "\0");
        $header = trim($header, " \t\r\n\0");
        $out = '';
        if (strncasecmp($header, self::HEADER_LINE, strlen(self::HEADER_LINE)) !== 0) {
            $out .= self::HEADER_LINE;
        }
        if ($header !== '') {
            $out .= $header . "\n";
        }
        if (!str_contains($header, 'langidx:')) {
            $out .= "langidx: 0\n";
        }
        $out .= "\nid: " . $this->language . ", index: 0\n" . implode('', $this->entries);

        return MkvExtractFormat::puts($out, $this->windowsNewlines);
    }

    /**
     * Where the subpicture's stop display date is, as mkvtoolnix's `find_stop_display_position()`
     * walks its control sequences: null where it finds none, and false where the walk would read
     * past the end of the block.
     */
    private static function stopDisplayPosition(string $data): int|false|null
    {
        $size = strlen($data);
        if ($size < 4) {
            return null;
        }
        $start = 0;
        $next = (ord($data[2]) << 8) | ord($data[3]);
        while ($start !== $next && $next < $size) {
            $start = $next;
            if ($start + 3 >= $size) {
                return false;
            }
            $next = (ord($data[$start + 2]) << 8) | ord($data[$start + 3]);
            if ($next < $start) {
                return null;
            }
            $offset = $start + 4;
            while (true) {
                if ($offset >= $size) {
                    return false;
                }
                $command = ord($data[$offset++]);
                if ($command === 0xFF) {
                    break;
                }
                if ($command === self::STOP_DISPLAY) {
                    return $start;
                }
                if (!isset(self::COMMAND_BYTES[$command])) {
                    break;
                }
                $offset += self::COMMAND_BYTES[$command];
            }
        }

        return null;
    }

    /**
     * The packs of one subpicture: a first pack with its time, as many more as it needs, and the
     * padding that fills the last pack to 2,048 bytes, as `xtr_vobsub_c::handle_frame()` writes them.
     *
     * @param int $clock the time in 90 kHz ticks
     */
    private static function packs(string $data, int $clock): string
    {
        $packHeader = "\x00\x00\x01\xBA" . chr(0x40 | (($clock >> 27) & 0x38) | 0x04 | (($clock >> 28) & 0x03)) . chr(($clock >> 20) & 0xFF)
            . chr((($clock >> 12) & 0xF8) | 0x04 | (($clock >> 13) & 0x03)) . chr(($clock >> 5) & 0xFF) . chr((($clock << 3) & 0xF8) | 0x04)
            . "\x01\x01\x89\xC3\xF8";
        $pts = chr(0x20 | (($clock >> 29) & 0x0E) | 0x01) . chr(($clock >> 22) & 0xFF) . chr((($clock >> 14) & 0xFE) | 0x01)
            . chr(($clock >> 7) & 0xFF) . chr((($clock << 1) & 0xFF) | 0x01);
        $size = strlen($data);
        $headers = self::PACK_HEADER_BYTES + self::FIRST_PES_HEADER_BYTES;
        $padding = (self::PACK_BYTES - ($size + $headers)) & (self::PACK_BYTES - 1);
        $first = $size + $headers > self::PACK_BYTES ? self::PACK_BYTES - $headers : $size;
        $last = $first === $size;
        $length = $first + 9 + ($padding < 6 && $last ? $padding : 0);
        $out = $packHeader . "\x00\x00\x01\xBD" . pack('n', $length & 0xFFFF) . "\x81\x80" . chr(5 + ($padding < 6 && $last ? $padding : 0)) . $pts
            . ($padding > 0 && $padding < 6 && $last ? str_repeat("\xFF", $padding) : '') . chr(self::SUBSTREAM) . substr($data, 0, $first);
        $written = $first;
        $remaining = $size;
        while ($written < $size) {
            $remaining -= $first;
            $headers = self::NEXT_PES_HEADER_BYTES + self::PACK_HEADER_BYTES;
            $padding = (self::PACK_BYTES - ($remaining + $headers)) & (self::PACK_BYTES - 1);
            $first = $remaining + $headers > self::PACK_BYTES ? self::PACK_BYTES - $headers : $remaining;
            $last = $first === $remaining;
            $length = $first + 4 + ($padding < 6 && $last ? $padding : 0);
            $out .= $packHeader . "\x00\x00\x01\xBD" . pack('n', $length & 0xFFFF) . "\x81\x00" . chr($padding < 6 && $last ? $padding : 0)
                . ($padding > 0 && $padding < 6 && $last ? str_repeat("\xFF", $padding) : '') . chr(self::SUBSTREAM) . substr($data, $written, $first);
            $written += $first;
        }
        if ($padding >= 6) {
            $padding -= 6;
            $out .= "\x00\x00\x01\xBE" . pack('n', $padding) . str_repeat("\xFF", $padding);
        }

        return $out;
    }
}
