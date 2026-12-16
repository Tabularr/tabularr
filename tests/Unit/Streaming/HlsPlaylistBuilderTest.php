<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\HlsPlaylistBuilder;
use App\Streaming\HlsSegmentLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HlsPlaylistBuilderTest extends TestCase
{
    private HlsPlaylistBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new HlsPlaylistBuilder();
    }

    // buildSkeletonPlaylist()

    public function testBuildSkeletonPlaylistCoversTheWholeFileOnAUniformGrid(): void
    {
        // 10.0s over a 4s grid is 3 segments, the last carrying the 2.0s
        // remainder. Every duration is a guess. The player must see the full
        // seekable range immediately.
        self::assertSame(
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00001.ts?sid=abc\n"
            . "#EXTINF:2.000000,\nseg_00002.ts?sid=abc\n",
            $this->builder->buildSkeletonPlaylist(10.0, '?sid=abc'),
        );
    }

    /** Every URI line gains the parameter, with `?` or `&` as its query needs, and tags, blanks and line endings stay. */
    public function testAParameterIsAddedToEveryUriAndNothingElse(): void
    {
        $playlist = "#EXTM3U\r\n#EXTINF:4.000000,\r\nseg_00000.ts?sid=a\r\n#EXTINF:4.000000,\nseg_00001.ts\n\n#EXT-X-ENDLIST\n";

        self::assertSame(
            "#EXTM3U\r\n#EXTINF:4.000000,\r\nseg_00000.ts?sid=a&_csrf=a%2Bb\r\n#EXTINF:4.000000,\nseg_00001.ts?_csrf=a%2Bb\n\n#EXT-X-ENDLIST\n",
            HlsPlaylistBuilder::withParameterOnEveryUri($playlist, '_csrf', 'a+b'),
        );
    }

    public function testBuildSkeletonPlaylistOmitsEndlist(): void
    {
        // The skeleton's durations are guesses, so it never claims to be finished.
        self::assertStringNotContainsString('#EXT-X-ENDLIST', $this->builder->buildSkeletonPlaylist(10.0, '?sid=abc'));
    }

    // buildLayoutPlaylist()

    /**
     * Each EXTINF is the gap to the next keyframe, so the player's cumulative time for a
     * segment is the source time its content starts at. TARGETDURATION covers the longest.
     */
    /**
     * A restart close to the end can write more segments than the guess has names for. The spare
     * ones are named after the last, and too short to change the length a person sees.
     */
    public function testSpareSegmentsFollowTheLastOneAndAddNoLengthAPersonSees(): void
    {
        $builder = new HlsPlaylistBuilder();

        $playlist = $builder->withSpareSegments($builder->buildSkeletonPlaylist(10.0, '?sid=abc'), '?sid=abc');

        $listed = $builder->listedSegments($playlist);
        self::assertSame(range(0, 102), array_keys($listed['durations']));
        self::assertSame([4.0, 4.0, 2.0, 0.001], array_slice($listed['durations'], 0, 4));
        self::assertEqualsWithDelta(10.1, array_sum($listed['durations']), 0.0001);
        self::assertStringEndsWith("seg_00001.ts?sid=abc\n#EXTINF:2.000000,\nseg_00002.ts?sid=abc\n" . substr($playlist, (int) strpos($playlist, '#EXTINF:0.001000,')), $playlist);
        self::assertFalse($listed['isFinished']);
        self::assertTrue($builder->listedSegments("#EXTM3U\n#EXTINF:4,\nseg_00000.ts\n#EXT-X-ENDLIST\n")['isFinished']);
    }

    public function testBuildLayoutPlaylistDeclaresEveryKeyframeIntervalAndEnds(): void
    {
        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632, 17.059, 19.562], 21.0);
        self::assertNotNull($layout);

        self::assertSame(
            "#EXTM3U
#EXT-X-VERSION:3
#EXT-X-TARGETDURATION:11
#EXT-X-PLAYLIST-TYPE:VOD
#EXT-X-MEDIA-SEQUENCE:0
"
            . "#EXTINF:6.632000,
seg_00000.ts?sid=abc
"
            . "#EXTINF:10.427000,
seg_00001.ts?sid=abc
"
            . "#EXTINF:2.503000,
seg_00002.ts?sid=abc
"
            . "#EXTINF:1.438000,
seg_00003.ts?sid=abc
"
            . "#EXT-X-ENDLIST
",
            $this->builder->buildLayoutPlaylist($layout, '?sid=abc'),
        );
    }

    /** Summing the EXTINFs the way the player does lands on each keyframe to the microsecond. */
    public function testTheLayoutPlaylistTimelineMatchesTheKeyframes(): void
    {
        $keyframes = [0.0];
        for ($i = 1; $i < 2000; $i++) {
            $keyframes[] = $keyframes[$i - 1] + (1001 + ($i * 7919) % 9000) / 1000;
        }
        $layout = HlsSegmentLayout::fromKeyframes($keyframes, end($keyframes) + 5.0);
        self::assertNotNull($layout);
        $playlist = $this->builder->buildLayoutPlaylist($layout, '');

        foreach ([1, 500, 1999] as $index) {
            self::assertEqualsWithDelta($keyframes[$index], $this->builder->playlistDeclaredStartTime($playlist, $index), 1e-6);
        }
    }

    // buildClientPlaylist() as exact output

    /**
     * Pins the generated playlist whole.
     *
     * Substring tests cannot see a dropped, duplicated or reordered entry. This
     * text is a contract with the player. A live manifest that renumbers or
     * reorders itself mid-playback is the discontinuity the header/merge logic
     * exists to prevent.
     */
    #[DataProvider('clientPlaylistCases')]
    public function testBuildClientPlaylistExactly(string $sidecar, float $totalDuration, string $expected): void
    {
        self::assertSame($expected, $this->builder->buildClientPlaylist($sidecar, $totalDuration, '?sid=abc', 4));
    }

    /** @return iterable<string, array{string, float, string}> */
    public static function clientPlaylistCases(): iterable
    {
        $sidecarHeader = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n";

        // TARGETDURATION becomes 5, not the sidecar's 4. It must cover the
        // largest EXTINF actually emitted (a real 5.0s keyframe-aligned
        // segment), and the tail padding covers 20.0 - 9.8 = 10.2s as
        // 4 + 4 + 2.2.
        yield 'incomplete encode pads the remainder with grid guesses' => [
            $sidecarHeader . "#EXTINF:5.000000,\nseg_00000.ts\n#EXTINF:4.800000,\nseg_00001.ts\n",
            20.0,
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:5\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:5.000000,\nseg_00000.ts?sid=abc\n"
            . "#EXTINF:4.800000,\nseg_00001.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00002.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00003.ts?sid=abc\n"
            . "#EXTINF:2.200000,\nseg_00004.ts?sid=abc\n",
        ];

        yield 'completed encode emits ENDLIST and no padding' => [
            $sidecarHeader . "#EXTINF:5.000000,\nseg_00000.ts\n#EXT-X-ENDLIST\n",
            5.0,
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:5\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:5.000000,\nseg_00000.ts?sid=abc\n"
            . "#EXT-X-ENDLIST\n",
        ];

        // No segments and no duration: header only, still no ENDLIST, so the
        // player keeps re-requesting as the encode starts.
        yield 'empty sidecar yields a bare canonical header' => [
            $sidecarHeader,
            0.0,
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n",
        ];
    }

    public function testBuildClientPlaylistExactlyAcrossARestartGap(): void
    {
        // A seek-restart at index 10 whose true media start is 50.0s, merged
        // over an accurate 0-1 prefix. Frozen as the complete duration sequence.
        $prior = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n#EXTINF:4.000000,\nseg_00001.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:10\n#EXTINF:6.000000,\nseg_00010.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 100.0, '?sid=abc', 4, $prior, ['idx' => 10, 'seek' => 50.0]);

        $expected = array_merge(
            [4.0, 4.0],                    // real prefix, not rewritten
            array_fill(0, 8, 5.25),        // gap fillers absorbing 42.0s over idx 2-9
            [6.0],                         // the restart's own real segment
            array_fill(0, 11, 4.0),        // naive tail padding to 100.0s
        );

        self::assertSame($expected, self::extractDurations($result));
        self::assertSame(
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:6\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0",
            implode("\n", array_slice(explode("\n", $result), 0, 5)),
        );
        // Every segment URI is present once, in order, with the suffix.
        self::assertSame(
            array_map(static fn(int $i): string => sprintf('seg_%05d.ts?sid=abc', $i), range(0, 21)),
            self::extractUris($result),
        );
    }

    /** @return list<float> */
    private static function extractDurations(string $playlist): array
    {
        preg_match_all('/^#EXTINF:([0-9.]+),$/m', $playlist, $m);
        return array_map(static fn(string $d): float => (float) $d, $m[1]);
    }

    /** @return list<string> */
    private static function extractUris(string $playlist): array
    {
        preg_match_all('/^(seg_\d+\.ts.*)$/m', $playlist, $m);
        return $m[1];
    }

    // buildClientPlaylist()

    public function testBuildClientPlaylistAppendsSidParamAndPadsRemainderWhenIncomplete(): void
    {
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:5.000000,\nseg_00000.ts\n#EXTINF:4.800000,\nseg_00001.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 20.0, '?sid=abc', 4);

        self::assertStringContainsString("#EXTINF:5.000000,\nseg_00000.ts?sid=abc", $result);
        self::assertStringContainsString("#EXTINF:4.800000,\nseg_00001.ts?sid=abc", $result);
        self::assertStringNotContainsString('#EXT-X-ENDLIST', $result);
        // remaining = 20.0 - 9.8 = 10.2s, padded with naive segSeconds guesses.
        self::assertStringContainsString('seg_00002.ts?sid=abc', $result);
        self::assertStringContainsString('seg_00003.ts?sid=abc', $result);
    }

    public function testBuildClientPlaylistOmitsPaddingWhenComplete(): void
    {
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:5.000000,\nseg_00000.ts\n#EXT-X-ENDLIST\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 5.0, '?sid=abc', 4);

        self::assertStringContainsString('#EXT-X-ENDLIST', $result);
        self::assertStringNotContainsString('seg_00001.ts', $result);
    }

    public function testBuildClientPlaylistHandlesEmptySidecar(): void
    {
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 0.0, '?sid=abc', 4);

        self::assertStringNotContainsString('#EXTINF', $result);
        self::assertStringNotContainsString('#EXT-X-ENDLIST', $result);
        self::assertStringContainsString('#EXTM3U', $result);
    }

    public function testBuildClientPlaylistPreservesPriorPrefixAcrossRestartWithGap(): void
    {
        // Prior playlist already has segments 0-1 accurately encoded from
        // before a seek-restart. The restarted ffmpeg's sidecar only covers
        // segments from its own restart point onward (e.g. index 10). A real
        // gap between the retained prefix and the new segments is the expected
        // case, not an edge case.
        $prior = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n#EXTINF:4.000000,\nseg_00001.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:10\n"
            . "#EXTINF:4.000000,\nseg_00010.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 100.0, '?sid=abc', 4, $prior);

        self::assertStringContainsString('seg_00000.ts?sid=abc', $result);
        self::assertStringContainsString('seg_00001.ts?sid=abc', $result);
        self::assertStringContainsString('seg_00010.ts?sid=abc', $result);
        // The gap (indexes 2-9) is filled with naive guesses, not skipped.
        self::assertStringContainsString('seg_00002.ts?sid=abc', $result);
        self::assertStringContainsString('seg_00009.ts?sid=abc', $result);
    }

    public function testBuildClientPlaylistOmitsEndlistWhenGapPrecedesCompletedRestart(): void
    {
        // The restarted encode reaches the real end of the file (its own
        // sidecar is complete), but a gap still precedes it from a
        // never-encoded stretch. The merged playlist must not claim ENDLIST
        // since that earlier stretch is still just a guess.
        $prior = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-MEDIA-SEQUENCE:5\n"
            . "#EXTINF:4.000000,\nseg_00005.ts\n#EXT-X-ENDLIST\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 24.0, '?sid=abc', 4, $prior);

        self::assertStringNotContainsString('#EXT-X-ENDLIST', $result);
    }

    public function testBuildClientPlaylistAbsorbsGapSoAnchorStartsAtItsTrueTime(): void
    {
        // Prefix 0-1 is real (8.0s total). A seek-restart begins at index 10
        // whose true media start is 50.0s. The 8 gap fillers (idx 2-9) must
        // sum to 42.0s so the declared timeline places seg 10 at 50.0,
        // matching the -copyts PTS inside its media. Otherwise the appended
        // segment does not cover its declared window and the player's fetch
        // bookkeeping wedges.
        $prior = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n#EXTINF:4.000000,\nseg_00001.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:10\n#EXTINF:6.000000,\nseg_00010.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 100.0, '?sid=abc', 4, $prior, ['idx' => 10, 'seek' => 50.0]);

        self::assertEqualsWithDelta(50.0, $this->builder->playlistDeclaredStartTime($result, 10), 0.001);
        // Each of the 8 gap fillers carries 42/8 = 5.25s.
        self::assertStringContainsString("#EXTINF:5.250000,\nseg_00002.ts?sid=abc", $result);
        // TARGETDURATION covers the real 6.0s segment.
        self::assertStringContainsString('#EXT-X-TARGETDURATION:6', $result);
    }

    public function testBuildClientPlaylistAbsorbsGapUsingOnDiskTruthWhenPriorIsFullyBaked(): void
    {
        // The served playlist enumerates every index (skeleton plus previously
        // baked fillers), so nothing is missing from the prior. A baked 4.0
        // guess is indistinguishable from a real duration. The on-disk index
        // list is the ground truth: only indices 0-1 and 10 were ever encoded,
        // so 2-9 are rewritable guesses and must absorb the anchor offset
        // (idx 10 truly starts at 50.0).
        $prior = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.000000,\nseg_00000.ts?sid=abc\n#EXTINF:4.000000,\nseg_00001.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00002.ts?sid=abc\n#EXTINF:4.000000,\nseg_00003.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00004.ts?sid=abc\n#EXTINF:4.000000,\nseg_00005.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00006.ts?sid=abc\n#EXTINF:4.000000,\nseg_00007.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00008.ts?sid=abc\n#EXTINF:4.000000,\nseg_00009.ts?sid=abc\n"
            . "#EXTINF:4.000000,\nseg_00010.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:10\n#EXTINF:6.000000,\nseg_00010.ts\n";

        $result = $this->builder->buildClientPlaylist(
            $sidecar,
            100.0,
            '?sid=abc',
            4,
            $prior,
            ['idx' => 10, 'seek' => 50.0],
            [0, 1, 10],
        );

        self::assertEqualsWithDelta(50.0, $this->builder->playlistDeclaredStartTime($result, 10), 0.001);
        // Gap fillers 2-9 each carry (50 - 8) / 8 = 5.25s.
        self::assertStringContainsString("#EXTINF:5.250000,\nseg_00002.ts?sid=abc", $result);
        // The real prefix durations are untouched.
        self::assertStringContainsString("#EXTINF:4.000000,\nseg_00000.ts?sid=abc", $result);
        self::assertStringContainsString("#EXTINF:6.000000,\nseg_00010.ts?sid=abc", $result);
    }

    public function testBuildClientPlaylistIgnoresAnchorInsideCoveredPrefix(): void
    {
        // If the anchor's true start lies before the end of the already-real
        // prefix, no positive gap distribution exists. Fall back to naive
        // fillers instead of emitting nonsense durations.
        $prior = "#EXTM3U\n"
            . "#EXTINF:30.000000,\nseg_00000.ts?sid=abc\n#EXTINF:30.000000,\nseg_00001.ts?sid=abc\n";
        $sidecar = "#EXTM3U\n#EXTINF:4.000000,\nseg_00005.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 100.0, '?sid=abc', 4, $prior, ['idx' => 5, 'seek' => 20.0]);

        self::assertStringContainsString("#EXTINF:4.000000,\nseg_00002.ts?sid=abc", $result);
    }

    public function testBuildClientPlaylistForcesCanonicalHeaderOverSidecarHeader(): void
    {
        // A seek-restart's sidecar carries its own numbering and playlist
        // type (MEDIA-SEQUENCE:328, EVENT). Reusing that header in front of
        // a merged list that still begins at seg_00000 renumbers the whole
        // timeline out from under the player mid-playback.
        $sidecar = "#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-TARGETDURATION:10\n#EXT-X-MEDIA-SEQUENCE:328\n#EXT-X-PLAYLIST-TYPE:EVENT\n"
            . "#EXTINF:9.760000,\nseg_00328.ts\n";

        $result = $this->builder->buildClientPlaylist($sidecar, 1400.0, '?sid=abc', 4);

        self::assertStringContainsString('#EXT-X-MEDIA-SEQUENCE:0', $result);
        self::assertStringNotContainsString('MEDIA-SEQUENCE:328', $result);
        self::assertStringNotContainsString('EVENT', $result);
        // TARGETDURATION must cover the largest real segment duration.
        self::assertStringContainsString('#EXT-X-TARGETDURATION:10', $result);
    }

    // The two timeline functions, at their boundaries

    /**
     * `playlistIndexForTime()` is a half-open window search. Segment i covers
     * `[start, start+duration)`, so a time landing on a boundary belongs to the
     * segment that starts there, not the one that ends there. Off by one here and
     * every seek to a segment boundary (where a player seeks after a pause) restarts
     * the encode one segment early and the picture jumps backwards.
     *
     * This walks every boundary plus both ends, over durations that are not the grid.
     */
    #[DataProvider('timesAndTheirSegments')]
    public function testTheSegmentForATimeIsTheOneWhoseHalfOpenWindowContainsIt(float $time, int $expected): void
    {
        // Cumulative: seg0 [0, 6), seg1 [6, 14), seg2 [14, 24), then the 4s guess grid.
        $playlist = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:6.000000,\nseg_00000.ts\n"
            . "#EXTINF:8.000000,\nseg_00001.ts\n"
            . "#EXTINF:10.000000,\nseg_00002.ts\n";

        self::assertSame($expected, $this->builder->playlistIndexForTime($playlist, $time));
    }

    /** @return array<string, array{float, int}> */
    public static function timesAndTheirSegments(): array
    {
        return [
            'the very start'                  => [0.0, 0],
            'a negative time clamps to zero'  => [-5.0, 0],
            'inside the first'                => [3.0, 0],
            'the last instant of the first'   => [5.999, 0],
            'exactly the first boundary'      => [6.0, 1],
            'inside the second'               => [10.0, 1],
            'the last instant of the second'  => [13.999, 1],
            'exactly the second boundary'     => [14.0, 2],
            'the last instant of the covered range' => [23.999, 2],
            'exactly past the covered range'  => [24.0, 3],
            'inside the first guessed segment' => [27.999, 3],
            'exactly the first guessed boundary' => [28.0, 4],
        ];
    }

    /**
     * `playlistDeclaredStartTime()` is the same timeline read forwards, and the two must
     * agree. A seek resolves a time to an index through one and reports the index's own
     * start through the other, so a disagreement puts the restart at a position the player
     * did not ask for.
     */
    #[DataProvider('segmentsAndTheirStarts')]
    public function testTheDeclaredStartTimeSumsEveryDurationBeforeTheSegment(int $segIdx, float $expected): void
    {
        $playlist = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:6.000000,\nseg_00000.ts\n"
            . "#EXTINF:8.000000,\nseg_00001.ts\n"
            . "#EXTINF:10.000000,\nseg_00002.ts\n";

        self::assertSame($expected, $this->builder->playlistDeclaredStartTime($playlist, $segIdx));
    }

    /** @return array<string, array{int, float}> */
    public static function segmentsAndTheirStarts(): array
    {
        return [
            'the first starts at zero'        => [0, 0.0],
            'the second starts after the first' => [1, 6.0],
            'the third'                       => [2, 14.0],
            'the first uncovered index'       => [3, 24.0],
            'the second uncovered index adds a guess' => [4, 28.0],
            'a negative index is before the start' => [-1, 0.0],
        ];
    }

    /**
     * The two are inverses at every boundary the playlist declares, asserted as a
     * round trip so a change to either has to keep the pair consistent.
     */
    public function testEveryDeclaredBoundaryRoundTripsBetweenTheTwoTimelineFunctions(): void
    {
        $playlist = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:4.250000,\nseg_00000.ts\n"
            . "#EXTINF:7.083000,\nseg_00001.ts\n"
            . "#EXTINF:4.584000,\nseg_00002.ts\n";

        for ($idx = 0; $idx < 3; $idx++) {
            $start = $this->builder->playlistDeclaredStartTime($playlist, $idx);
            self::assertSame(
                $idx,
                $this->builder->playlistIndexForTime($playlist, $start),
                'segment ' . $idx . ' must own the instant it starts at',
            );
        }
    }

    // The skeleton grid

    /**
     * The skeleton covers the whole file: `ceil` segments, and the last one carries
     * whatever is left rather than a full grid slot. `floor` there loses the tail. The
     * player's seek bar then stops short of the end of the film.
     *
     * @param list<string> $expectedDurations
     */
    #[DataProvider('skeletonGrids')]
    public function testTheSkeletonGridCoversTheWholeFileWithItsRemainderOnTheLastSegment(
        float $totalDuration,
        int   $segSeconds,
        array $expectedDurations,
    ): void {
        $playlist = $this->builder->buildSkeletonPlaylist($totalDuration, '?sid=abc', $segSeconds);

        $durations = [];
        foreach (explode("\n", $playlist) as $line) {
            if (str_starts_with($line, '#EXTINF:')) {
                $durations[] = substr($line, strlen('#EXTINF:'), -1);
            }
        }

        self::assertSame($expectedDurations, $durations);
        self::assertStringContainsString('#EXT-X-TARGETDURATION:' . $segSeconds, $playlist);
    }

    /** @return array<string, array{float, int, list<string>}> */
    public static function skeletonGrids(): array
    {
        return [
            'an exact multiple has no short tail' => [
                8.0,
                4,
                ['4.000000', '4.000000'],
            ],
            'a remainder lands on the last segment' => [
                10.0,
                4,
                ['4.000000', '4.000000', '2.000000'],
            ],
            'a file shorter than one segment is one short segment' => [
                1.5,
                4,
                ['1.500000'],
            ],
            'a fractional remainder is carried whole' => [
                9.125,
                4,
                ['4.000000', '4.000000', '1.125000'],
            ],
            'a different grid size' => [
                15.0,
                6,
                ['6.000000', '6.000000', '3.000000'],
            ],
        ];
    }

    /** Every skeleton segment is numbered from zero and carries the session's query suffix. */
    public function testEverySkeletonSegmentIsNumberedFromZeroAndCarriesTheSessionSuffix(): void
    {
        $playlist = $this->builder->buildSkeletonPlaylist(10.0, '?sid=abc&sub=1', 4);

        $uris = [];
        foreach (explode("\n", $playlist) as $line) {
            if (str_starts_with($line, 'seg_')) {
                $uris[] = $line;
            }
        }

        self::assertSame([
            'seg_00000.ts?sid=abc&sub=1',
            'seg_00001.ts?sid=abc&sub=1',
            'seg_00002.ts?sid=abc&sub=1',
        ], $uris);
    }

    // shouldRestartForMissingSegment, at its edges

    /**
     * Close enough to wait for is a half-open band of three segments ahead of the last
     * one on disk. One segment either side of that band is the difference between waiting
     * for a process that will arrive and waiting for one that never will.
     */
    #[DataProvider('missingSegmentDistances')]
    public function testTheWaitBandIsExactlyThreeSegmentsAheadOfWhatExists(int $requested, int $lastExisting, bool $restart): void
    {
        self::assertSame($restart, $this->builder->shouldRestartForMissingSegment($requested, $lastExisting));
    }

    /** @return array<string, array{int, int, bool}> */
    public static function missingSegmentDistances(): array
    {
        return [
            'the same index is not ahead at all' => [10, 10, true],
            'one behind'                         => [9, 10, true],
            'far behind'                         => [0, 10, true],
            'one ahead is within the band'       => [11, 10, false],
            'two ahead is within the band'       => [12, 10, false],
            'three ahead is the last of the band' => [13, 10, false],
            'four ahead is past the band'        => [14, 10, true],
            'far ahead'                          => [100, 10, true],
        ];
    }

    // playlistIndexForTime()

    public function testPlaylistIndexForTimeUsesRealDurationsNotTheGrid(): void
    {
        // Real keyframe-aligned durations drift from the naive 4s grid.
        // Seg 2 here covers [14.0, 24.0), which the grid would call idx 3-5.
        $playlist = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n"
            . "#EXTINF:6.000000,\nseg_00000.ts?sid=abc\n"
            . "#EXTINF:8.000000,\nseg_00001.ts?sid=abc\n"
            . "#EXTINF:10.000000,\nseg_00002.ts?sid=abc\n";

        self::assertSame(0, $this->builder->playlistIndexForTime($playlist, 0.0));
        self::assertSame(0, $this->builder->playlistIndexForTime($playlist, 5.9));
        self::assertSame(1, $this->builder->playlistIndexForTime($playlist, 6.0));
        self::assertSame(2, $this->builder->playlistIndexForTime($playlist, 23.9));
        // Beyond the covered range, missing indices fall back to 4s guesses:
        // idx 3 starts at 24.0, idx 4 at 28.0.
        self::assertSame(4, $this->builder->playlistIndexForTime($playlist, 29.0));
    }

    public function testPlaylistIndexForTimeRoundTripsWithDeclaredStartTime(): void
    {
        $playlist = "#EXTM3U\n"
            . "#EXTINF:4.250000,\nseg_00000.ts\n"
            . "#EXTINF:7.083000,\nseg_00001.ts\n"
            . "#EXTINF:4.584000,\nseg_00002.ts\n";

        // seg1 covers [4.25, 11.333) on the cumulative timeline.
        $idx = $this->builder->playlistIndexForTime($playlist, 11.0);
        $start = $this->builder->playlistDeclaredStartTime($playlist, $idx);

        self::assertSame(1, $idx);
        self::assertLessThanOrEqual(11.0, $start);
    }

    // shouldRestartForMissingSegment()

    public function testShouldRestartForMissingSegmentWaitsWhenCloseToActiveEncode(): void
    {
        // Just beyond the last segment on disk means the actively-running
        // encode will reach it very soon by itself. No restart needed.
        self::assertFalse($this->builder->shouldRestartForMissingSegment(5, 4));
        self::assertFalse($this->builder->shouldRestartForMissingSegment(7, 4));
    }

    public function testShouldRestartForMissingSegmentTriggersWhenFarBeyondActiveEncode(): void
    {
        self::assertTrue($this->builder->shouldRestartForMissingSegment(8, 4));
    }

    public function testShouldRestartForMissingSegmentTriggersWhenBeforeEarliestExisting(): void
    {
        self::assertTrue($this->builder->shouldRestartForMissingSegment(0, 10));
    }

    public function testShouldRestartForMissingSegmentTriggersWhenInsideGapBetweenRanges(): void
    {
        // A restart's own segments can start well past where an older,
        // now-superseded encode had reached. Requesting an index that sits
        // inside the gap between two disjoint existing ranges still needs a
        // fresh restart, since nothing currently running will ever produce it.
        self::assertTrue($this->builder->shouldRestartForMissingSegment(5, 10));
    }

    // findStaleSegmentDeletionBound()

    public function testFindStaleSegmentDeletionBoundReturnsNullWhenNothingAfterRestartPoint(): void
    {
        self::assertNull($this->builder->findStaleSegmentDeletionBound(10, [1, 2, 3]));
    }

    public function testFindStaleSegmentDeletionBoundStopsAtNextIntactRange(): void
    {
        // A gap-restart landing before an unrelated later range must not
        // sweep past it. Only clear up to the next already-existing segment.
        self::assertSame(10, $this->builder->findStaleSegmentDeletionBound(5, [3, 4, 10, 11]));
    }

    public function testFindStaleSegmentDeletionBoundIncludesExactRestartIndex(): void
    {
        self::assertSame(5, $this->builder->findStaleSegmentDeletionBound(5, [5, 6, 7]));
    }
}
