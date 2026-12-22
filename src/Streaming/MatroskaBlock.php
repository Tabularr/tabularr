<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The Matroska elements a cluster holds, and the header every block starts with.
 *
 * The keyframe walk of the player and the subtitle reader both read blocks, so both decode a block
 * through this one class.
 */
final class MatroskaBlock
{
    public const int ID_CLUSTER = 0x1F43B675;
    public const int ID_CLUSTER_TIMESTAMP = 0xE7;
    public const int ID_SIMPLE_BLOCK = 0xA3;
    public const int ID_BLOCK_GROUP = 0xA0;
    public const int ID_BLOCK = 0xA1;
    public const int ID_BLOCK_DURATION = 0x9B;
    public const int ID_REFERENCE_BLOCK = 0xFB;

    /** The flag of a SimpleBlock that marks a keyframe. */
    public const int SIMPLE_BLOCK_KEYFRAME = 0x80;

    /** The two bits of a block's flags that name its lacing, which are 0 for a block of one frame. */
    public const int LACING = 0x06;

    /**
     * Decodes a block's track, relative timestamp, flags, and frame size from its first bytes, with
     * the length of that header, null when the bytes are too few or the track number is bad.
     *
     * @param string $head The block's payload, or at least its first bytes.
     * @param int $size The size of the whole payload.
     * @return array{track: int, offset: int, bytes: int, flags: int, headerBytes: int}|null
     */
    public static function header(string $head, int $size): ?array
    {
        $track = EbmlReader::vintAt($head, 0, false);
        if ($track === null || $track['value'] === null || strlen($head) < $track['next'] + 3 || $size < $track['next'] + 3) {
            return null;
        }
        $offset = (ord($head[$track['next']]) << 8) | ord($head[$track['next'] + 1]);
        if ($offset >= 0x8000) {
            $offset -= 0x10000;
        }

        return [
            'track'       => $track['value'],
            'offset'      => $offset,
            'bytes'       => $size - $track['next'] - 3,
            'flags'       => ord($head[$track['next'] + 2]),
            'headerBytes' => $track['next'] + 3,
        ];
    }
}
