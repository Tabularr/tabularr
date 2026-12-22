<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use Tests\Support\Streaming\MatroskaFixture;

/**
 * Assembles a small Matroska file with one SubRip track 1, id 0, whose blocks the Cues name, for the
 * tests of each case where the index read leaves the track to the whole file.
 *
 * Each block is a BlockGroup with a BlockDuration in its own cluster, and the track's statistics tag
 * counts the blocks. Every argument changes one thing a case needs.
 */
final class SubtitleMatroskaFixture
{
    private const int ID_CLUSTER = 0x1F43B675;

    /**
     * @param list<string> $texts each block's text
     * @param int|null $numberOfFrames the count the statistics tag gives, the number of blocks when null
     * @param string|null $contentEncoding the track's ContentEncodings payload, none when null
     * @param list<int> $uncued the blocks the Cues leave out, counted from 0
     * @param int|null $wrongTrackBlock a block that names track 2 rather than 1
     * @param int|null $lacedBlock a block whose flags say it is laced
     * @param bool $withoutRelativePositions whether the Cues give no place in the cluster
     * @param bool $withoutClusterTimestamp whether the clusters hold no timestamp
     */
    public static function bytes(
        array $texts = ["First line\nSecond line", 'Third line'],
        string $codecId = 'S_TEXT/UTF8',
        ?int $numberOfFrames = null,
        bool $withTags = true,
        bool $withCues = true,
        ?string $contentEncoding = null,
        array $uncued = [],
        ?int $wrongTrackBlock = null,
        ?int $lacedBlock = null,
        bool $withoutRelativePositions = false,
        bool $withoutClusterTimestamp = false,
    ): string {
        $header = MatroskaFixture::element(0x1A45DFA3, MatroskaFixture::element(0x4282, 'matroska'));
        $info = MatroskaFixture::element(0x1549A966, MatroskaFixture::unsigned(0x2AD7B1, 1000000));
        $track = MatroskaFixture::unsigned(0xD7, 1) . MatroskaFixture::unsigned(0x73C5, 4242) . MatroskaFixture::unsigned(0x83, 0x11)
            . MatroskaFixture::element(0x86, $codecId) . ($contentEncoding === null ? '' : MatroskaFixture::element(0x6D80, $contentEncoding));
        $tracks = MatroskaFixture::element(0x1654AE6B, MatroskaFixture::element(0xAE, $track));
        $tags = !$withTags ? '' : MatroskaFixture::element(0x1254C367, MatroskaFixture::element(
            0x7373,
            MatroskaFixture::element(0x63C0, MatroskaFixture::unsigned(0x63C5, 4242))
            . MatroskaFixture::element(0x67C8, MatroskaFixture::element(0x45A3, 'NUMBER_OF_FRAMES') . MatroskaFixture::element(0x4487, (string) ($numberOfFrames ?? count($texts)))),
        ));

        // The SeekHead names the Cues with an eight-byte position, so its own length does not move them.
        $seekHeadBytes = strlen(self::seekHead(0));
        $before = $info . $tracks . $tags;
        $clusters = '';
        $cuePoints = '';
        foreach ($texts as $index => $text) {
            $timestamp = $withoutClusterTimestamp ? '' : MatroskaFixture::unsigned(0xE7, 1000 + 2000 * $index);
            $flags = $lacedBlock === $index ? "\x02" : "\x00";
            $number = $wrongTrackBlock === $index ? "\x82" : "\x81";
            $group = MatroskaFixture::element(0xA0, MatroskaFixture::element(0xA1, $number . "\x00\x00" . $flags . $text) . MatroskaFixture::unsigned(0x9B, 1500));
            $clusterPosition = $seekHeadBytes + strlen($before) + strlen($clusters);
            $clusters .= MatroskaFixture::element(self::ID_CLUSTER, $timestamp . $group);
            if (!in_array($index, $uncued, true)) {
                $positions = MatroskaFixture::unsigned(0xF7, 1) . MatroskaFixture::unsigned(0xF1, $clusterPosition)
                    . ($withoutRelativePositions ? '' : MatroskaFixture::unsigned(0xF0, strlen($timestamp)));
                $cuePoints .= MatroskaFixture::element(0xBB, MatroskaFixture::unsigned(0xB3, 1000 + 2000 * $index) . MatroskaFixture::element(0xB7, $positions));
            }
        }
        $cues = $withCues ? MatroskaFixture::element(0x1C53BB6B, $cuePoints) : '';
        $seekHead = self::seekHead($seekHeadBytes + strlen($before) + strlen($clusters));

        return $header . MatroskaFixture::element(0x18538067, $seekHead . $before . $clusters . $cues);
    }

    private static function seekHead(int $cuesPosition): string
    {
        return MatroskaFixture::element(0x114D9B74, MatroskaFixture::element(
            0x4DBB,
            MatroskaFixture::element(0x53AB, pack('N', 0x1C53BB6B)) . MatroskaFixture::element(0x53AC, pack('J', $cuesPosition)),
        ));
    }

    /** A ContentEncodings payload of one encoding of a type, a scope, and a compression algorithm. */
    public static function encoding(int $type = 0, int $scope = 1, int $algorithm = 0, string $settings = ''): string
    {
        $compression = MatroskaFixture::unsigned(0x4254, $algorithm) . ($settings === '' ? '' : MatroskaFixture::element(0x4255, $settings));

        return MatroskaFixture::element(0x6240, MatroskaFixture::unsigned(0x5032, $scope) . MatroskaFixture::unsigned(0x5033, $type)
            . ($type === 0 ? MatroskaFixture::element(0x5034, $compression) : MatroskaFixture::element(0x5035, '')));
    }
}
