<?php

declare(strict_types=1);

namespace Tests\Support\Streaming;

/**
 * Assembles Matroska files with clusters of blocks for the keyframe frame tests.
 *
 * Track 1 is audio and track 2 is video. By default every video keyframe gets a cue with its
 * cluster position and, unless turned off, its position inside the cluster. A block's `cue`
 * entry overrides that, and $cueEveryFrame cues every video block as mkvmerge's
 * `--cues 0:all` does. Frame payloads are zero bytes of the requested length.
 */
final class MatroskaClusterFixture
{
    public const int VIDEO = 2;
    public const int AUDIO = 1;

    /**
     * Clusters holding one keyframe each at the given ticks.
     *
     * Frames follow each keyframe every 500 ticks until the next one, and for 2000 ticks after
     * the last, so a cue on every frame leaves no gap longer than 500 ticks. The keyframes at
     * the $uncued positions get no cue.
     *
     * @param list<int> $keyframeTicks
     * @param list<int> $uncued
     * @return list<array{ticks: int, blocks: list<array{track: int, offset: int, bytes: int, key?: bool, cue?: bool}>}>
     */
    public static function keyframesAt(array $keyframeTicks, array $uncued = []): array
    {
        $clusters = [];
        foreach ($keyframeTicks as $position => $ticks) {
            $blocks = [
                ['track' => self::VIDEO, 'offset' => 0, 'bytes' => 300, 'key' => true, 'cue' => !in_array($position, $uncued, true)],
                ['track' => self::AUDIO, 'offset' => 0, 'bytes' => 20],
            ];
            $span = ($keyframeTicks[$position + 1] ?? $ticks + 2001) - $ticks;
            for ($offset = 500; $offset < $span; $offset += 500) {
                $blocks[] = ['track' => self::VIDEO, 'offset' => $offset, 'bytes' => 80];
            }
            $clusters[] = ['ticks' => $ticks, 'blocks' => $blocks];
        }

        return $clusters;
    }

    /**
     * @param list<array{ticks: int, blocks: list<array{track: int, offset: int, bytes: int, key?: bool, group?: bool, laced?: bool, cue?: bool}>}> $clusters
     * @param list<int>|null $color matrix, transfer and primaries for a Color element
     */
    public static function bytes(
        array $clusters,
        string $codecId = 'V_MPEGH/ISO/HEVC',
        int $codecPrivateBytes = 40,
        ?int $defaultDurationNs = 41708333,
        bool $relativePositions = true,
        bool $contentEncoded = false,
        ?array $color = null,
        bool $cueEveryFrame = false,
    ): string {
        $video = MatroskaFixture::unsigned(0xD7, self::VIDEO) . MatroskaFixture::unsigned(0x83, 1)
            . MatroskaFixture::element(0x86, $codecId)
            . MatroskaFixture::element(0x63A2, str_repeat("\x01", $codecPrivateBytes))
            . ($defaultDurationNs === null ? '' : MatroskaFixture::unsigned(0x23E383, $defaultDurationNs))
            . ($contentEncoded ? MatroskaFixture::element(0x6D80, MatroskaFixture::element(0x6240, MatroskaFixture::unsigned(0x5031, 0))) : '')
            . ($color === null ? '' : MatroskaFixture::element(0xE0, MatroskaFixture::unsigned(0xB0, 1920) . MatroskaFixture::element(0x55B0, MatroskaFixture::unsigned(0x55B9, 1)
                . MatroskaFixture::unsigned(0x55B1, $color[0]) . MatroskaFixture::unsigned(0x55BA, $color[1]) . MatroskaFixture::unsigned(0x55BB, $color[2]))));
        $audio = MatroskaFixture::unsigned(0xD7, self::AUDIO) . MatroskaFixture::unsigned(0x83, 2) . MatroskaFixture::element(0x86, 'A_AC3');
        $head = MatroskaFixture::element(0x1549A966, MatroskaFixture::unsigned(0x2AD7B1, 1000000))
            . MatroskaFixture::element(0x1654AE6B, MatroskaFixture::element(0xAE, $audio) . MatroskaFixture::element(0xAE, $video));

        $body = '';
        $cuePoints = '';
        foreach ($clusters as $cluster) {
            $clusterPosition = strlen($head) + strlen($body);
            $payload = MatroskaFixture::unsigned(0xE7, $cluster['ticks']);
            foreach ($cluster['blocks'] as $block) {
                $cued = $block['cue'] ?? ($cueEveryFrame || ($block['key'] ?? false));
                if ($block['track'] === self::VIDEO && $cued) {
                    $positions = MatroskaFixture::unsigned(0xF7, self::VIDEO) . MatroskaFixture::unsigned(0xF1, $clusterPosition)
                        . ($relativePositions ? MatroskaFixture::unsigned(0xF0, strlen($payload)) : '');
                    $cuePoints .= MatroskaFixture::element(0xBB, MatroskaFixture::unsigned(0xB3, $cluster['ticks'] + $block['offset'])
                        . MatroskaFixture::element(0xB7, $positions));
                }
                $payload .= self::block($block);
            }
            $body .= MatroskaFixture::element(0x1F43B675, $payload);
        }
        $segment = MatroskaFixture::element(0x18538067, $head . $body . MatroskaFixture::element(0x1C53BB6B, $cuePoints));

        return MatroskaFixture::element(0x1A45DFA3, MatroskaFixture::element(0x4282, 'matroska')) . $segment;
    }

    /**
     * A SimpleBlock, or a BlockGroup when asked, which marks a frame that is not a keyframe
     * with a ReferenceBlock as Matroska does.
     *
     * @param array{track: int, offset: int, bytes: int, key?: bool, group?: bool, laced?: bool, cue?: bool} $block
     */
    private static function block(array $block): string
    {
        $flags = (($block['key'] ?? false) && !($block['group'] ?? false) ? 0x80 : 0) | (($block['laced'] ?? false) ? 0x02 : 0);
        $data = pack('CnC', 0x80 | $block['track'], $block['offset'] & 0xFFFF, $flags) . str_repeat("\0", $block['bytes']);
        if (!($block['group'] ?? false)) {
            return MatroskaFixture::element(0xA3, $data);
        }

        // A BlockDuration ahead of the Block makes the reader step over a sibling first.
        return MatroskaFixture::element(0xA0, MatroskaFixture::unsigned(0x9B, 42) . MatroskaFixture::element(0xA1, $data)
            . (($block['key'] ?? false) ? '' : MatroskaFixture::unsigned(0xFB, 1)));
    }
}
