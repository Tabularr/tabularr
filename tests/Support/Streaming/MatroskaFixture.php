<?php

declare(strict_types=1);

namespace Tests\Support\Streaming;

/**
 * Assembles small Matroska files byte by byte for the keyframe index tests.
 *
 * Each file has an audio track 1 and a video track 2, a cluster of filler, and Cues that
 * name video keyframes at 0, 6632 and 17059 ticks among audio-only and duplicate entries.
 * A caller that passes $videoCueTicks gets Cues naming only those video keyframes, and one
 * that passes $seekPositionBytes gets a SeekHead whose Cues position holds those bytes.
 */
final class MatroskaFixture
{
    private const int ID_CUES = 0x1C53BB6B;

    /** @param list<int>|null $videoCueTicks */
    public static function bytes(
        bool $withSeekHead,
        int $timestampScale = 1000000,
        bool $withVideoTrack = true,
        bool $withCues = true,
        bool $unknownSizeSegment = false,
        bool $unknownSizeCluster = false,
        bool $seekHeadNamesTheSegmentStart = false,
        ?array $videoCueTicks = null,
        ?string $seekPositionBytes = null,
    ): string {
        $header = self::element(0x1A45DFA3, self::element(0x4282, 'matroska'));
        $info = self::element(0x1549A966, self::unsigned(0x2AD7B1, $timestampScale));
        $tracks = self::element(0x1654AE6B, self::track(1, 2) . ($withVideoTrack ? self::track(2, 1) : ''));
        $cluster = $unknownSizeCluster
            ? self::id(0x1F43B675) . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . str_repeat("\xA3", 64)
            : self::element(0x1F43B675, str_repeat("\xA3", 5000));
        // The cues list keyframes out of order and once more for a second track, and one
        // cue names only the audio track.
        $cuePoints = $videoCueTicks === null ? [
            self::cuePoint(17059, [2]),
            self::cuePoint(0, [1, 2]),
            self::cuePoint(1001, [1]),
            self::cuePoint(6632, [2]),
            self::cuePoint(6632, [2]),
        ] : array_map(static fn(int $ticks): string => self::cuePoint($ticks, [2]), $videoCueTicks);
        $cues = !$withCues ? '' : self::element(self::ID_CUES, implode('', $cuePoints));

        $afterSeekHead = $info . $tracks . $cluster;
        $seekHead = '';
        if ($withSeekHead) {
            // The SeekHead's own length moves the Cues, so it is sized with a placeholder
            // position of the same byte width first.
            $placeholder = self::seekHead(0x7FFFFFFF);
            $seekHead = self::seekHead($seekHeadNamesTheSegmentStart ? 0 : strlen($placeholder) + strlen($afterSeekHead), $seekPositionBytes);
        }
        $segmentPayload = $seekHead . $afterSeekHead . $cues;
        $segment = $unknownSizeSegment
            ? self::id(0x18538067) . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . $segmentPayload
            : self::element(0x18538067, $segmentPayload);

        return $header . $segment;
    }

    private static function seekHead(int $cuesPosition, ?string $positionBytes = null): string
    {
        return self::element(0x114D9B74, self::element(
            0x4DBB,
            self::element(0x53AB, pack('N', self::ID_CUES)) . self::element(0x53AC, $positionBytes ?? pack('N', $cuesPosition)),
        ));
    }

    private static function track(int $number, int $type): string
    {
        return self::element(0xAE, self::unsigned(0xD7, $number) . self::unsigned(0x83, $type));
    }

    /** @param list<int> $tracks */
    private static function cuePoint(int $time, array $tracks): string
    {
        $positions = '';
        foreach ($tracks as $track) {
            $positions .= self::element(0xB7, self::unsigned(0xF7, $track) . self::unsigned(0xF1, 1234));
        }

        return self::element(0xBB, self::unsigned(0xB3, $time) . $positions);
    }

    public static function unsigned(int $id, int $value): string
    {
        $bytes = '';
        do {
            $bytes = chr($value & 0xFF) . $bytes;
            $value >>= 8;
        } while ($value > 0);

        return self::element($id, $bytes);
    }

    /** A sized element, with a one-byte size when it fits and an eight-byte one otherwise. */
    public static function element(int $id, string $payload): string
    {
        $length = strlen($payload);
        $size = $length < 0x7F
            ? chr(0x80 | $length)
            : "\x01" . substr(pack('J', $length), 1);

        return self::id($id) . $size . $payload;
    }

    public static function id(int $id): string
    {
        $bytes = '';
        do {
            $bytes = chr($id & 0xFF) . $bytes;
            $id >>= 8;
        } while ($id > 0);

        return $bytes;
    }
}
