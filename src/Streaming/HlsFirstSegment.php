<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Reads whether the first segment of an HLS session holds a picture.
 *
 * A copy of a video whose packets carry no display time ends at its first picture, which leaves
 * a segment of a few packets of sound and a playlist that looks whole. The player cannot read
 * such a segment, and its own error says nothing a person can use, so the probe asks here before
 * it lets the player start. An AVI file that holds B-frames is the known case, and
 * {@see VideoCopyCheck} has it encoded instead.
 */
final readonly class HlsFirstSegment
{
    /** The name the first segment has in every session. */
    public const string FILE = 'seg_00000.ts';

    private const int PACKET_BYTES = 188;

    private const int SYNC_BYTE = 0x47;

    /** The type a program map table gives a stream of AAC, the one codec an HLS session writes sound in. */
    private const int AAC_STREAM = 0x0f;

    /** How much of the segment is read, which is far past the first picture of any video. */
    private const int READ_BYTES = 188 * 8192;

    public function __construct(private HlsProcessSupervisor $supervisor) {}

    /** What the segment in `$hlsDir` says now. */
    public function state(string $hlsDir): HlsFirstSegmentState
    {
        $path = $hlsDir . DIRECTORY_SEPARATOR . self::FILE;
        $next = $hlsDir . DIRECTORY_SEPARATOR . 'seg_00001.ts';
        // Asked before the segment is looked for, so one written between the two is not missed.
        clearstatcache(true, $next);
        $closed = is_file($next) || $this->supervisor->hasEnded($hlsDir . DIRECTORY_SEPARATOR . '.hls.lock');
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return $closed ? HlsFirstSegmentState::NoPicture : HlsFirstSegmentState::Waiting;
        }
        if (self::isPlayableFile($path)) {
            return HlsFirstSegmentState::Ready;
        }

        return $closed ? HlsFirstSegmentState::NoPicture : HlsFirstSegmentState::Waiting;
    }

    /** Whether a segment holds the start of a picture, or sound alone in a file without video. */
    public static function isPlayableFile(string $path): bool
    {
        return self::isPlayable((string) @file_get_contents($path, length: self::READ_BYTES));
    }

    /**
     * Whether these bytes of a transport stream hold the start of a picture, or name sound alone,
     * as the stream of a file with no video does. The stream of a video with no sound names one
     * track too, and that one waits for its picture.
     */
    public static function isPlayable(string $bytes): bool
    {
        for ($at = 0, $end = strlen($bytes); $at + self::PACKET_BYTES <= $end; $at += self::PACKET_BYTES) {
            if (ord($bytes[$at]) !== self::SYNC_BYTE) {
                return false;
            }
            $payload = self::unitStart(substr($bytes, $at, self::PACKET_BYTES));
            if (self::startsPicture($payload) || self::namesSoundAlone($payload)) {
                return true;
            }
        }

        return false;
    }

    /** The payload of a transport packet that starts a unit, or an empty string for any other packet. */
    private static function unitStart(string $packet): string
    {
        $adaptation = (ord($packet[3]) >> 4) & 0x03;
        if ((ord($packet[1]) & 0x40) === 0 || ($adaptation & 0x01) === 0) {
            return '';
        }

        return substr($packet, $adaptation === 0x03 ? 5 + ord($packet[4]) : 4);
    }

    /** Whether a unit starts with the start code of a video PES packet, whose stream ID is 0xE0 to 0xEF. */
    private static function startsPicture(string $payload): bool
    {
        return str_starts_with($payload, "\x00\x00\x01") && strlen($payload) > 3 && (ord($payload[3]) & 0xf0) === 0xe0;
    }

    /** Whether a unit is a program map table that names streams of sound and no other. False for any other unit. */
    private static function namesSoundAlone(string $payload): bool
    {
        // A pointer field stands before the table, and table ID 2 is the program map table.
        if (strlen($payload) < 13 || $payload[0] !== "\x00" || $payload[1] !== "\x02") {
            return false;
        }
        // The length covers what follows it, and the table ends with a checksum of 4 bytes.
        $end = min(strlen($payload), 4 + self::twelveBits($payload, 2)) - 4;
        $streams = 0;
        for ($at = 13 + self::twelveBits($payload, 11); $at + 5 <= $end; $at += 5 + self::twelveBits($payload, $at + 3)) {
            if (ord($payload[$at]) !== self::AAC_STREAM) {
                return false;
            }
            $streams++;
        }

        return $streams > 0;
    }

    private static function twelveBits(string $payload, int $at): int
    {
        return ((ord($payload[$at]) & 0x0f) << 8) | ord($payload[$at + 1]);
    }
}
