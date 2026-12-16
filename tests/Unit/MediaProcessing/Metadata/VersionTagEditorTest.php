<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagWrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see VersionTagEditor}. Pure filename-string logic, no disk.
 */
final class VersionTagEditorTest extends TestCase
{
    private function editor(): VersionTagEditor
    {
        return new VersionTagEditor();
    }

    /**
     * @param array{
     *     enabled?: bool,
     *     prefix?: string,
     *     wrap?: VersionTagWrap,
     *     placement?: VersionTagPlacement,
     *     episodeLayout?: string,
     *     movieLayout?: string
     * } $overrides
     */
    private function style(array $overrides = []): VersionTagStyle
    {
        return new VersionTagStyle(
            enabled: $overrides['enabled'] ?? true,
            prefix: $overrides['prefix'] ?? 'MB',
            wrap: $overrides['wrap'] ?? VersionTagWrap::Brackets,
            placement: $overrides['placement'] ?? VersionTagPlacement::CustomFormats,
            episodeLayout: $overrides['episodeLayout'] ?? '',
            movieLayout: $overrides['movieLayout'] ?? '',
        );
    }

    public function testReturnsPathUnchangedWhenDisabled(): void
    {
        $path = '/media/Movie [MBv1].mkv';
        self::assertSame(
            $path,
            $this->editor()->getNewVersionPath($path, $this->style(['enabled' => false])),
        );
    }

    public function testBumpsAnExistingTag(): void
    {
        self::assertSame(
            '/media/Movie [MBv2].mkv',
            $this->editor()->getNewVersionPath('/media/Movie [MBv1].mkv', $this->style()),
        );
    }

    public function testBumpsAcrossADigitBoundary(): void
    {
        self::assertSame(
            '/media/Movie [MBv10].mkv',
            $this->editor()->getNewVersionPath('/media/Movie [MBv9].mkv', $this->style()),
        );
    }

    public function testSortsThenBumpsInsideAMergedBracket(): void
    {
        self::assertSame(
            '/media/Show [Bluray-1080p MBv3 x265].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show [Bluray-1080p MBv2 x265].mkv',
                $this->style(),
            ),
        );
    }

    public function testSortsBracketTokensAlphabeticallyWhenBumping(): void
    {
        self::assertSame(
            '/media/Show [Bluray-1080p MBv2 x265].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show [x265 MBv1 Bluray-1080p].mkv',
                $this->style(),
            ),
        );
    }

    public function testPreservesDirectoryAndExtensionWhenBumping(): void
    {
        self::assertSame(
            '/a/b/c/Ep [MBv2].mp4',
            $this->editor()->getNewVersionPath('/a/b/c/Ep [MBv1].mp4', $this->style()),
        );
    }

    public function testWritesConfiguredPrefixCasingOnBump(): void
    {
        self::assertSame(
            '/media/Movie [CMv2].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie [cmv1].mkv',
                $this->style(['prefix' => 'CM']),
            ),
        );
    }

    public function testDoesNotMatchADifferentPrefix(): void
    {
        $path = '/media/Movie [CMv1].mkv';
        self::assertSame(
            '/media/Movie [CMv1][MBv1].mkv',
            $this->editor()->getNewVersionPath(
                $path,
                $this->style(['placement' => VersionTagPlacement::End]),
            ),
        );
    }

    public function testCustomFormatsWithEmptyLayoutInsertsBeforeQualityNotIntoIt(): void
    {
        self::assertSame(
            '/media/Movie [x265][MBv1][Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie [x265][Bluray-1080p].mkv',
                $this->style(),
            ),
        );
    }

    public function testCustomFormatsMergesIntoExistingNonQualityBracket(): void
    {
        $layout = '{Series TitleYear} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]} {Episode CleanTitle}';
        self::assertSame(
            '/media/Show - S01E01 - [Anime MBv1][WEBDL-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show - S01E01 - [Anime][WEBDL-1080p].mkv',
                $this->style(['episodeLayout' => $layout]),
            ),
        );
    }

    public function testCustomFormatsInsertsNewBracketWhenTheSlotIsMissing(): void
    {
        $layout = '{Series TitleYear} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]} {Episode CleanTitle}';
        self::assertSame(
            '/media/Show - S01E01 - [MBv1][WEBDL-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show - S01E01 - [WEBDL-1080p].mkv',
                $this->style(['episodeLayout' => $layout]),
            ),
        );
    }

    public function testCustomFormatsLayoutAfterQualityMergesTheLaterBracket(): void
    {
        $layout = 'S{season:00}E{episode:00} - [{Quality Full}][{Custom Formats}] {Episode CleanTitle}';
        self::assertSame(
            '/media/Show - S01E01 - [WEB-DL][Anime MBv1].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show - S01E01 - [WEB-DL][Anime].mkv',
                $this->style(['episodeLayout' => $layout]),
            ),
        );
    }

    public function testBeforeQualityInsertsAStandaloneTag(): void
    {
        self::assertSame(
            '/media/Movie [MBv1][Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie [Bluray-1080p].mkv',
                $this->style(['placement' => VersionTagPlacement::BeforeQuality]),
            ),
        );
    }

    public function testAfterQualityInsertsAStandaloneTag(): void
    {
        self::assertSame(
            '/media/Movie [Bluray-1080p][MBv1].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie [Bluray-1080p].mkv',
                $this->style(['placement' => VersionTagPlacement::AfterQuality]),
            ),
        );
    }

    public function testBeforeReleaseGroupLeavesTheGroupTokenUntouched(): void
    {
        self::assertSame(
            '/media/Movie (2009) [Bluray-1080p][MBv1]-EMBER.mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p]-EMBER.mkv',
                $this->style(['placement' => VersionTagPlacement::BeforeReleaseGroup]),
            ),
        );
    }

    public function testEndPlacementStampsAFileWithNoBrackets(): void
    {
        self::assertSame(
            '/media/Movie (2009) [MBv1].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009).mkv',
                $this->style(['placement' => VersionTagPlacement::End]),
            ),
        );
    }

    public function testDottedWrapOnASceneName(): void
    {
        self::assertSame(
            '/media/Show.S01E01.MBv1.1080p.WEB-DL-GROUP.mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show.S01E01.1080p.WEB-DL-GROUP.mkv',
                $this->style([
                    'wrap'       => VersionTagWrap::Dotted,
                    'placement'  => VersionTagPlacement::BeforeQuality,
                ]),
            ),
        );
    }

    public function testParensWrapAtEnd(): void
    {
        self::assertSame(
            '/media/Movie (2009) (MBv1).mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009).mkv',
                $this->style([
                    'wrap'      => VersionTagWrap::Parens,
                    'placement' => VersionTagPlacement::End,
                ]),
            ),
        );
    }

    public function testSpaceWrapAtEnd(): void
    {
        self::assertSame(
            '/media/Movie (2009) MBv1.mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009).mkv',
                $this->style([
                    'wrap'      => VersionTagWrap::Space,
                    'placement' => VersionTagPlacement::End,
                ]),
            ),
        );
    }

    public function testBeforeQualityWithNoQualityAndNoBracketsIsANoOp(): void
    {
        $path = '/media/Movie.mkv';
        self::assertSame(
            $path,
            $this->editor()->getNewVersionPath(
                $path,
                $this->style(['placement' => VersionTagPlacement::BeforeQuality]),
            ),
        );
    }

    public function testBeforeReleaseGroupWithNoGroupFallsBackToEnd(): void
    {
        self::assertSame(
            '/media/Movie (2009) [MBv1].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009).mkv',
                $this->style(['placement' => VersionTagPlacement::BeforeReleaseGroup]),
            ),
        );
    }

    public function testEpisodeFilenameUsesTheEpisodeLayoutNotTheMovieOne(): void
    {
        $episode = '{Series Title} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]}';
        $movie = '{Movie Title} {[Quality Full]}{[Custom Formats]}';
        self::assertSame(
            '/media/Show - S01E01 - [MBv1][WEBDL-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show - S01E01 - [WEBDL-1080p].mkv',
                $this->style(['episodeLayout' => $episode, 'movieLayout' => $movie]),
            ),
        );
    }

    public function testMovieFilenameUsesTheMovieLayoutNotTheEpisodeOne(): void
    {
        $episode = '{Series Title} - S{season:00}E{episode:00} - {[Custom Formats]}{[Quality Full]}';
        $movie = '{Movie Title} {[Quality Full]}{[Custom Formats]}';
        self::assertSame(
            '/media/Movie (2009) [Bluray-1080p][MBv1].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p].mkv',
                $this->style(['episodeLayout' => $episode, 'movieLayout' => $movie]),
            ),
        );
    }

    public function testNormalizeSortsWithoutBumping(): void
    {
        self::assertSame(
            '/media/Show [Bluray-1080p MBv1 x265].mkv',
            $this->editor()->normalizeExistingTag(
                '/media/Show [x265 Bluray-1080p MBv1].mkv',
                $this->style(),
            ),
        );
    }

    public function testNormalizeIsANoOpWhenThereIsNoTag(): void
    {
        $path = '/media/Show [Bluray-1080p].mkv';
        self::assertSame(
            $path,
            $this->editor()->normalizeExistingTag($path, $this->style()),
        );
    }

    public function testNormalizeStillRunsWhenTheFeatureIsOff(): void
    {
        self::assertSame(
            '/media/Show [Anime MBv1].mkv',
            $this->editor()->normalizeExistingTag(
                '/media/Show [MBv1 Anime].mkv',
                $this->style(['enabled' => false]),
            ),
        );
    }

    /**
     * @return list<array{0: VersionTagWrap, 1: VersionTagPlacement, 2: string, 3: string}>
     */
    public static function wrapPlacementNoBracketsProvider(): array
    {
        return [
            [VersionTagWrap::Brackets, VersionTagPlacement::End, '/m/Movie (2009).mkv', '/m/Movie (2009) [MBv1].mkv'],
            [VersionTagWrap::Dotted, VersionTagPlacement::End, '/m/Movie (2009).mkv', '/m/Movie (2009).MBv1.mkv'],
            [VersionTagWrap::Parens, VersionTagPlacement::End, '/m/Movie (2009).mkv', '/m/Movie (2009) (MBv1).mkv'],
            [VersionTagWrap::Space, VersionTagPlacement::End, '/m/Movie (2009).mkv', '/m/Movie (2009) MBv1.mkv'],
            [VersionTagWrap::Brackets, VersionTagPlacement::BeforeReleaseGroup, '/m/Movie-EMBER.mkv', '/m/Movie [MBv1]-EMBER.mkv'],
            [VersionTagWrap::Dotted, VersionTagPlacement::BeforeReleaseGroup, '/m/Movie-EMBER.mkv', '/m/Movie.MBv1-EMBER.mkv'],
        ];
    }

    public function testMergesAndSortsOtherVersionTagsAlphabetically(): void
    {
        $layout = '{Movie Title} {[Custom Formats]}{[Quality Full]}';
        self::assertSame(
            '/media/Movie [CMv13 MBv1][HDTV-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie [CMv13][HDTV-1080p].mkv',
                $this->style(['episodeLayout' => $layout, 'movieLayout' => $layout]),
            ),
        );
    }

    public function testSpaceWrapBeforeQualityDoesNotDoubleSpace(): void
    {
        self::assertSame(
            '/media/Movie (2009) MBv1 [Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p].mkv',
                $this->style([
                    'wrap'      => VersionTagWrap::Space,
                    'placement' => VersionTagPlacement::BeforeQuality,
                ]),
            ),
        );
    }

    public function testDottedWrapPutsDotsOnBothSidesBeforeABracket(): void
    {
        self::assertSame(
            '/media/Movie (2009).MBv1.[Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p].mkv',
                $this->style([
                    'wrap'      => VersionTagWrap::Dotted,
                    'placement' => VersionTagPlacement::BeforeQuality,
                ]),
            ),
        );
    }

    public function testBracketsOnASceneNameJoinWithDotsNotSpaces(): void
    {
        self::assertSame(
            '/media/Show.Name.S01E01.[MBv1].1080p.WEB-DL.DDP5.1.H.264-GROUP.mkv',
            $this->editor()->getNewVersionPath(
                '/media/Show.Name.S01E01.1080p.WEB-DL.DDP5.1.H.264-GROUP.mkv',
                $this->style([
                    'wrap'      => VersionTagWrap::Brackets,
                    'placement' => VersionTagPlacement::BeforeQuality,
                ]),
            ),
        );
    }

    public function testAutomaticWrapFollowsBracketedCustomFormatsToken(): void
    {
        $layout = '{Movie Title} {[Custom Formats]}{[Quality Full]}';
        self::assertSame(
            '/media/Movie (2009) [MBv1][Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p].mkv',
                $this->style([
                    'wrap'        => VersionTagWrap::Automatic,
                    'placement'   => VersionTagPlacement::Automatic,
                    'movieLayout' => $layout,
                ]),
            ),
        );
    }

    public function testAutomaticWrapFollowsUnwrappedCustomFormatsToken(): void
    {
        $layout = '{Movie Title} {Custom Formats} {[Quality Full]}';
        self::assertSame(
            '/media/Movie (2009) MBv1 [Bluray-1080p].mkv',
            $this->editor()->getNewVersionPath(
                '/media/Movie (2009) [Bluray-1080p].mkv',
                $this->style([
                    'wrap'        => VersionTagWrap::Automatic,
                    'placement'   => VersionTagPlacement::BeforeQuality,
                    'movieLayout' => $layout,
                ]),
            ),
        );
    }

    #[DataProvider('wrapPlacementNoBracketsProvider')]
    public function testWrapAndPlacementOnNamesWithoutBrackets(
        VersionTagWrap $wrap,
        VersionTagPlacement $placement,
        string $input,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->editor()->getNewVersionPath($input, $this->style([
                'wrap'      => $wrap,
                'placement' => $placement,
            ])),
        );
    }

    // How the tag JOINS the name around it

    // The decisions above never vary the separator, so the joiner
    // choice, the "already separated" checks and the Custom-Formats-vs-Quality slot were
    // all ungraded. The new-version path is the file's identity after a mutation. The
    // installer renames to it and OutputFileReconciler follows that rename into the DB
    // lineage. So a tag welded on without a separator, or one that doubles an existing
    // one, is a filename Sonarr and Radarr both re-import as a different release.

    /**
     * @param array{
     *     enabled?: bool,
     *     prefix?: string,
     *     wrap?: VersionTagWrap,
     *     placement?: VersionTagPlacement,
     *     episodeLayout?: string,
     *     movieLayout?: string
     * } $overrides
     */
    private function tag(string $path, VersionTagPlacement $placement, array $overrides = []): string
    {
        $overrides['placement'] = $placement;

        return $this->editor()->getNewVersionPath($path, $this->style($overrides));
    }

    // preferredSeparator: dots vs spaces, decided by the neighborhood

    public function testADottedSceneNameJoinsTheTagOnADot(): void
    {
        // The neighborhood around the insertion point is all dots, so a space here
        // would break the dot-delimited token run every scene parser reads.
        self::assertSame(
            '/media/Some.Movie.2009.[MBv1].1080p.BluRay.x264-GROUP.mkv',
            $this->tag('/media/Some.Movie.2009.1080p.BluRay.x264-GROUP.mkv', VersionTagPlacement::BeforeQuality),
        );
    }

    public function testASpacedNameJoinsTheTagOnASpace(): void
    {
        // The same append, the opposite neighborhood: this name is space-delimited
        // throughout, so a dot here would read as a filename extension boundary.
        self::assertSame(
            '/media/Some Movie (2009) Bluray-1080p [MBv1].mkv',
            $this->tag('/media/Some Movie (2009) Bluray-1080p.mkv', VersionTagPlacement::End),
        );
    }

    public function testTheSameAppendOnADottedNameJoinsOnADotInstead(): void
    {
        self::assertSame(
            '/media/Some.Movie.2009.1080p.BluRay.[MBv1].mkv',
            $this->tag('/media/Some.Movie.2009.1080p.BluRay.mkv', VersionTagPlacement::End),
        );
    }

    // separators that are already there

    public function testAClosingBracketAlreadySeparatesSoNoJoinerIsAdded(): void
    {
        // `] [MBv1]` would be a second delimiter on top of one that is already there.
        self::assertSame(
            '/media/Some Movie [MBv1][2009] Bluray-1080p.mkv',
            $this->tag('/media/Some Movie [2009] Bluray-1080p.mkv', VersionTagPlacement::BeforeQuality),
        );
    }

    public function testAnExistingDotIsNotDoubled(): void
    {
        $result = $this->tag('/media/Some.Movie.2009.1080p.x264.mkv', VersionTagPlacement::BeforeQuality);

        self::assertSame('/media/Some.Movie.2009.[MBv1].1080p.x264.mkv', $result);
        self::assertStringNotContainsString('..', $result);
    }

    public function testATagBeforeAReleaseGroupDashNeedsNoJoinerAfterIt(): void
    {
        // `-GROUP` is already delimited; a joiner in front of the dash would produce
        // `[MBv1] -GROUP`, which no *arr parser reads as a group name.
        self::assertSame(
            '/media/Some.Movie.2009.1080p.BluRay.x264.[MBv1]-GROUP.mkv',
            $this->tag('/media/Some.Movie.2009.1080p.BluRay.x264-GROUP.mkv', VersionTagPlacement::BeforeReleaseGroup),
        );
    }

    // joiner wraps do not dangle

    public function testADottedWrapNeverDoublesTheDotAlreadyThere(): void
    {
        // `1080p..MBv1..BluRay`. The wrap's own dots plus the ones the name already
        // uses as delimiters.
        $result = $this->tag(
            '/media/1080p.BluRay.x264.mkv',
            VersionTagPlacement::BeforeQuality,
            ['wrap' => VersionTagWrap::Dotted],
        );

        self::assertSame('/media/1080p.MBv1.BluRay.x264.mkv', $result);
        self::assertStringNotContainsString('..', $result);
    }

    public function testADottedWrapBeforeAReleaseGroupDropsItsTrailingDot(): void
    {
        // `.MBv1.-GROUP` would be wrong; the dash is the separator on that side.
        self::assertSame(
            '/media/Some.Movie.2009.1080p.x264.MBv1-GROUP.mkv',
            $this->tag(
                '/media/Some.Movie.2009.1080p.x264-GROUP.mkv',
                VersionTagPlacement::BeforeReleaseGroup,
                ['wrap' => VersionTagWrap::Dotted],
            ),
        );
    }

    public function testADottedWrapDoesNotLeaveASpaceInFrontOfItsDot(): void
    {
        // `Movie (2009) ` + `.MBv1.` would read `Movie (2009) .MBv1.1080p`.
        $result = $this->tag(
            '/media/Some Movie (2009) 1080p BluRay.mkv',
            VersionTagPlacement::AfterQuality,
            ['wrap' => VersionTagWrap::Dotted],
        );

        self::assertStringNotContainsString(' .MBv1', $result);
    }

    // customFormatsSlot: which side of Quality the tag belongs on

    public function testACustomFormatsTokenBeforeQualityInTheLayoutPlacesTheTagBeforeIt(): void
    {
        self::assertSame(
            '/media/Some Movie (2009) [MBv1][Bluray-1080p].mkv',
            $this->tag(
                '/media/Some Movie (2009) [Bluray-1080p].mkv',
                VersionTagPlacement::CustomFormats,
                ['movieLayout' => '{Movie CleanTitle} {(Release Year)} {Custom Formats} [{Quality Full}]'],
            ),
        );
    }

    public function testACustomFormatsTokenAfterQualityInTheLayoutPlacesTheTagAfterIt(): void
    {
        self::assertSame(
            '/media/Some Movie (2009) [Bluray-1080p][MBv1].mkv',
            $this->tag(
                '/media/Some Movie (2009) [Bluray-1080p].mkv',
                VersionTagPlacement::CustomFormats,
                ['movieLayout' => '{Movie CleanTitle} {(Release Year)} [{Quality Full}] {Custom Formats}'],
            ),
        );
    }

    public function testALayoutNamingCustomFormatsButNoQualityStillPlacesBeforeTheQualityFound(): void
    {
        // There is no "after" to be on when the layout names no Quality token.
        self::assertSame(
            '/media/Some Movie (2009) [MBv1][Bluray-1080p].mkv',
            $this->tag(
                '/media/Some Movie (2009) [Bluray-1080p].mkv',
                VersionTagPlacement::CustomFormats,
                ['movieLayout' => '{Movie CleanTitle} {(Release Year)} {Custom Formats}'],
            ),
        );
    }

    public function testTheLayoutTokensAreMatchedWithoutRegardToCase(): void
    {
        // Radarr's naming field is free text and nothing normalizes its case; a
        // case-sensitive lookup would silently fall back to before-quality for every
        // lowercase layout.
        self::assertSame(
            '/media/Some Movie (2009) [Bluray-1080p][MBv1].mkv',
            $this->tag(
                '/media/Some Movie (2009) [Bluray-1080p].mkv',
                VersionTagPlacement::CustomFormats,
                ['movieLayout' => '{movie cleantitle} [{quality full}] {custom formats}'],
            ),
        );
    }

    // the quality range itself

    /**
     * A quality token arrives bracketed (TRaSH) or dot-delimited (scene), and both have
     * to be found. The placement is defined relative to it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function qualityShapes(): iterable
    {
        yield 'bracketed Bluray' => [
            '/media/Some Movie (2009) [Bluray-1080p].mkv',
            '/media/Some Movie (2009) [MBv1][Bluray-1080p].mkv',
        ];
        yield 'bracketed WEBDL' => [
            '/media/Some Movie (2009) [WEBDL-2160p].mkv',
            '/media/Some Movie (2009) [MBv1][WEBDL-2160p].mkv',
        ];
        yield 'dot-delimited 1080p' => [
            '/media/Some.Movie.2009.1080p.x264.mkv',
            '/media/Some.Movie.2009.[MBv1].1080p.x264.mkv',
        ];
        yield 'dot-delimited WEB-DL' => [
            '/media/Some.Movie.2009.WEB-DL.x264.mkv',
            '/media/Some.Movie.2009.[MBv1].WEB-DL.x264.mkv',
        ];
        yield 'dot-delimited Remux' => [
            '/media/Some.Movie.2009.Remux.x264.mkv',
            '/media/Some.Movie.2009.[MBv1].Remux.x264.mkv',
        ];
        yield 'dot-delimited 720p' => [
            '/media/Some.Movie.2009.720p.x264.mkv',
            '/media/Some.Movie.2009.[MBv1].720p.x264.mkv',
        ];
    }

    #[DataProvider('qualityShapes')]
    public function testTheQualityTokenIsFoundInEveryShapeItArrivesIn(string $input, string $expected): void
    {
        self::assertSame($expected, $this->tag($input, VersionTagPlacement::BeforeQuality));
    }

    public function testAFileWithNoRecognizableQualityAndNoBracketsIsLeftAlone(): void
    {
        // Nothing to be before, and no bracket to merge into: stamping it anywhere
        // would be a guess, and a guessed rename is a lost file.
        $path = '/media/Home Video.mkv';

        self::assertSame($path, $this->tag($path, VersionTagPlacement::BeforeQuality));
    }

    public function testASpaceDelimitedQualityIsNotTreatedAsAQualityToken(): void
    {
        // The dotted-quality pattern requires the delimiter; `) Bluray-1080p` is
        // neither bracketed nor dot-delimited, so before-quality has no anchor and the
        // file is left alone rather than tagged in an arbitrary place.
        $path = '/media/Some Movie (2009) Bluray-1080p.mkv';

        self::assertSame($path, $this->tag($path, VersionTagPlacement::BeforeQuality));
    }

    /** Holds standalone tags, custom-format neighbors, and insertion separators. */
    /** @return iterable<string, array{string, string, VersionTagPlacement, VersionTagWrap, string}> */
    public static function insertions(): iterable
    {
        yield 'standalone bump' => ['Movie MBv3.mkv', 'Movie MBv4.mkv', VersionTagPlacement::End, VersionTagWrap::Brackets, ''];
        yield 'unchanged relative path' => ['./Movie.mkv', './Movie.mkv', VersionTagPlacement::BeforeQuality, VersionTagWrap::Brackets, ''];
        yield 'start dotted wrap' => ['[1080p].mkv', 'MBv1.[1080p].mkv', VersionTagPlacement::BeforeQuality, VersionTagWrap::Dotted, ''];
        yield 'start space wrap' => ['[1080p].mkv', 'MBv1 [1080p].mkv', VersionTagPlacement::BeforeQuality, VersionTagWrap::Space, ''];
        yield 'start parens wrap' => ['[1080p].mkv', '(MBv1)[1080p].mkv', VersionTagPlacement::BeforeQuality, VersionTagWrap::Parens, ''];
        yield 'dotted wrap trims following space' => ['Movie [1080p] Next.mkv', 'Movie [1080p].MBv1.Next.mkv', VersionTagPlacement::AfterQuality, VersionTagWrap::Dotted, ''];
        yield 'dotted quality after slot' => ['Movie.1080p.Next.mkv', 'Movie.1080p.[MBv1].Next.mkv', VersionTagPlacement::AfterQuality, VersionTagWrap::Brackets, ''];
        yield 'spaced custom format before quality' => ['Movie [ Anime ] [1080p][x265].mkv', 'Movie [Anime MBv1] [1080p][x265].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Custom Formats}{Quality Full}'];
        yield 'spaced custom format after quality' => ['Movie [1080p] [ Anime ].mkv', 'Movie [1080p] [Anime MBv1].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Quality Full}{Custom Formats}'];
        yield 'empty custom format bracket' => ['Movie [   ][1080p].mkv', 'Movie [   ][MBv1][1080p].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Custom Formats}{Quality Full}'];
        yield 'codec neighbor after quality' => ['Movie [1080p][x265].mkv', 'Movie [1080p][MBv1][x265].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Quality Full}{Custom Formats}'];
        yield 'separated bracket before quality' => ['Movie [Anime] text [1080p].mkv', 'Movie [Anime] text [MBv1][1080p].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Custom Formats}{Quality Full}'];
        yield 'separated bracket after quality' => ['Movie [1080p] text [Anime].mkv', 'Movie [1080p][MBv1] text [Anime].mkv', VersionTagPlacement::CustomFormats, VersionTagWrap::Brackets, '{Quality Full}{Custom Formats}'];
    }

    #[DataProvider('insertions')]
    public function testInsertionPreservesSurroundingFilename(string $input, string $expected, VersionTagPlacement $placement, VersionTagWrap $wrap, string $layout): void
    {
        $style = new VersionTagStyle(true, 'MB', $wrap, $placement, $layout, $layout);
        self::assertSame($expected, (new VersionTagEditor())->getNewVersionPath($input, $style));
    }

    /** @return iterable<string, array{string, string}> */
    public static function normalizations(): iterable
    {
        yield 'standalone lowercase' => ['Movie mbv3.mkv', 'Movie MBv3.mkv'];
        yield 'standalone canonical' => ['Movie MBv3.mkv', 'Movie MBv3.mkv'];
        yield 'relative standalone canonical' => ['./Movie MBv3.mkv', './Movie MBv3.mkv'];
        yield 'standalone case before suffix' => ['Movie mbv3 description.mkv', 'Movie MBv3 description.mkv'];
        yield 'tag after unrelated bracket' => ['Movie [Anime] MBv3.mkv', 'Movie [Anime] MBv3.mkv'];
        yield 'tag immediately after bracket' => ['Movie [Anime]MBv3.mkv', 'Movie [Anime]MBv3.mkv'];
        yield 'tag before unrelated bracket' => ['Movie MBv3 [Anime].mkv', 'Movie MBv3 [Anime].mkv'];
        yield 'second bracket with whitespace' => ['Movie [1080p][ MBv3 Anime ].mkv', 'Movie [1080p][Anime MBv3].mkv'];
    }

    #[DataProvider('normalizations')]
    public function testNormalizationKeepsStandaloneTagsOutsideOtherBrackets(string $input, string $expected): void
    {
        $style = new VersionTagStyle(true, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::End, '', '');
        self::assertSame($expected, (new VersionTagEditor())->normalizeExistingTag($input, $style));
    }

    /**
     * A daily episode named by its air date holds no season and episode, so its name alone reads as
     * a movie's. The format of its series says where the tag goes.
     */
    public function testADailyEpisodesTagGoesWhereItsSeriesFormatPutsIt(): void
    {
        $name = '/tv/Show/Show (2010) - 2024-03-15 - Guest [WEBDL-1080p][x264]-GRP.mkv';
        $style = static fn(?string $fileLayout): VersionTagStyle => new VersionTagStyle(true, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::Automatic, '{[Custom Formats]}{[Quality Full]}', '{[Custom Formats]}{[Quality Full]}', $fileLayout);

        self::assertStringContainsString('Guest [MBv1][WEBDL-1080p]', new VersionTagEditor()->getNewVersionPath($name, $style(null)));
        self::assertStringContainsString('[WEBDL-1080p][MBv1]', new VersionTagEditor()->getNewVersionPath($name, $style('{[Quality Full]}{[Custom Formats]}')));
    }
}
