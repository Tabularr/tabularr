<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsPlaylistBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds fractional playlist durations and restart boundaries against exact output. */
final class HlsPlaylistBuilderMutationTest extends TestCase
{
    public function testFractionalTargetRoundsUpAndAShortTailIsRetained(): void
    {
        $builder = new HlsPlaylistBuilder();
        $playlist = $builder->buildClientPlaylist("#EXTM3U\n#EXTINF:4.1,\nseg_00000.ts\n", 8.2, '?sid=x', 4);
        self::assertSame("#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:5\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n#EXTINF:4.100000,\nseg_00000.ts?sid=x\n#EXTINF:4.000000,\nseg_00001.ts?sid=x\n#EXTINF:0.100000,\nseg_00002.ts?sid=x\n", $playlist);
    }

    /** @return iterable<string, array{string, array{idx: int, seek: float}, list<int>, list<float>}> */
    public static function anchors(): iterable
    {
        yield 'one gap after real prefix' => ["#EXTINF:5,\nseg_00000.ts\n#EXTINF:4,\nseg_00002.ts\n", ['idx' => 2, 'seek' => 8.0], [0, 2], [5.0, 3.0, 4.0]];
        yield 'gap reaches index zero' => ["#EXTINF:4,\nseg_00003.ts\n", ['idx' => 3, 'seek' => 9.0], [3], [3.0, 3.0, 3.0, 4.0]];
        yield 'anchor starts at zero' => ["#EXTINF:5,\nseg_00000.ts\n", ['idx' => 0, 'seek' => 0.0], [0], [5.0]];
        yield 'anchor beyond known segments' => ["#EXTINF:5,\nseg_00000.ts\n", ['idx' => 2, 'seek' => 8.0], [0], [5.0]];
        yield 'nonpositive gap does not replace guesses' => ["#EXTINF:5,\nseg_00000.ts\n#EXTINF:4,\nseg_00002.ts\n", ['idx' => 2, 'seek' => 5.0], [0, 2], [5.0, 4.0, 4.0]];
        yield 'real preceding segment stays unchanged' => ["#EXTINF:5,\nseg_00001.ts\n#EXTINF:4,\nseg_00002.ts\n", ['idx' => 2, 'seek' => 20.0], [1, 2], [4.0, 5.0, 4.0]];
    }

    /**
     * @param array{idx: int, seek: float} $anchor
     * @param list<int> $onDisk
     * @param list<float> $expected
     */
    #[DataProvider('anchors')]
    public function testRestartOnlyRedistributesTheAdjacentGuessedGap(string $sidecar, array $anchor, array $onDisk, array $expected): void
    {
        $builder = new HlsPlaylistBuilder();
        $playlist = $builder->buildClientPlaylist($sidecar, array_sum($expected), '?sid=x', 4, null, $anchor, $onDisk);
        preg_match_all('/#EXTINF:([0-9.]+),/', $playlist, $matches);
        self::assertSame($expected, array_map(static fn(string $duration): float => (float) $duration, $matches[1]));
    }

    public function testBlankLinesPreserveAPendingDurationAndBareUrisDoNotCreateSegments(): void
    {
        $builder = new HlsPlaylistBuilder();
        $content = "#EXTM3U\r\nseg_00009.ts\r\n#EXTINF:6,\r\n\r\n#comment\r\nseg_00000.ts\r\n";
        self::assertSame(6.0, $builder->playlistDeclaredStartTime($content, 1));
        self::assertSame(10.0, $builder->playlistDeclaredStartTime($content, 2));
        self::assertSame(0, $builder->playlistIndexForTime($content, -1.0));
    }

    public function testDeletionBoundUsesTheSmallestEligibleUnorderedIndex(): void
    {
        self::assertSame(6, (new HlsPlaylistBuilder())->findStaleSegmentDeletionBound(5, [11, 6, 10, 4, 6]));
    }
}
