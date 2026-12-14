<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/**
 * The library band's drawer turns each statistic value into a temporary-filter link.
 *
 * The link is only correct when the displayed value IS the filter's currency, which is not
 * a given: languages display a friendly name ("English") while the filter needs the raw
 * code ("EN"), extensions display uppercase while the data is lowercase, and the 'und'
 * language bucket is really "language IS NULL". Each case below was verified against the
 * live library before being made clickable; these tests pin the resulting contract.
 */
final class LibraryStatsPanelFilterLinksTest extends TestCase
{
    /** The kinds the Movie Matching and Series Matching settings require each provider for by default. */
    private const array DEFAULT_REQUIRED_KINDS = ['themoviedb' => ['movie'], 'thetvdb' => ['series']];

    /**
     * Render the panel partial with the given stats.
     *
     * The `finally` (rather than a catch) keeps the output buffer balanced if the include
     * throws, while letting PHPUnit report the real exception. A catch here would swallow
     * it, which NoCatchWithoutResultTranslationRule rightly forbids.
     *
     * `$providers` is what the controller passes as `enabled_provider_services`. The
     * metadata sources this install can reach. The Sources section's aggregate media manager
     * row is gated on it, so a case that wants that row has to say the provider exists.
     *
     * @param array<string, mixed> $stats
     * @param list<string> $providers
     * @param array<string, list<string>> $requiredKinds the kinds each provider type is required for
     */
    private function renderPanel(array $stats, ?int $libraryId = null, array $providers = ['servarr', 'plex', 'mediainfo'], string $recentHref = '', array $requiredKinds = self::DEFAULT_REQUIRED_KINDS): string
    {
        $provider_required_kinds = $requiredKinds;
        $libraryName = 'Test Library';
        $byteFormatter = new ByteFormatter();
        $isAllLibraries = $libraryId === null;
        $isStale = false;
        $statsRunActive = false;
        $headerBackground = 'banner';
        $enabled_provider_services = $providers;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * Decode the temp_filters JSON out of the first link whose href mentions $needle.
     *
     * @return list<array<string, mixed>>|null
     */
    private function rulesFromLinkContaining(string $html, string $needle): ?array
    {
        if (preg_match_all('/href="([^"]*temp_filters[^"]*)"/', $html, $m) === false) {
            return null;
        }

        foreach ($m[1] as $href) {
            $decoded = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
            $query = parse_url($decoded, PHP_URL_QUERY);
            if (!is_string($query)) {
                continue;
            }
            parse_str($query, $params);
            $raw = Cast::toString($params['temp_filters'] ?? '');
            if ($raw === '' || !str_contains($raw, $needle)) {
                continue;
            }
            $rules = json_decode($raw, true);
            if (!is_array($rules)) {
                return null;
            }

            /** @var list<array<string, mixed>> $rules */
            return $rules;
        }

        return null;
    }

    /**
     * Like {@see rulesFromLinkContaining} but collects the rule lists from EVERY matching
     * link (the health tooltip has one link per row, all sharing the same field name).
     *
     * @return list<list<array<string, mixed>>>
     */
    private function allRulesFromLinksContaining(string $html, string $needle): array
    {
        if (preg_match_all('/href="([^"]*temp_filters[^"]*)"/', $html, $m) === false) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $href) {
            $decoded = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
            $query = parse_url($decoded, PHP_URL_QUERY);
            if (!is_string($query)) {
                continue;
            }
            parse_str($query, $params);
            $raw = Cast::toString($params['temp_filters'] ?? '');
            if ($raw === '' || !str_contains($raw, $needle)) {
                continue;
            }
            $rules = json_decode($raw, true);
            if (is_array($rules)) {
                /** @var list<array<string, mixed>> $rules */
                $out[] = $rules;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $languageRows
     * @return array<string, mixed>
     */
    private function statsWithAudioLanguages(array $languageRows): array
    {
        return [
            'file_count'  => 10,
            'track_stats' => [
                'audio' => [
                    'total'            => 10,
                    'unique_languages' => count($languageRows),
                    'unique_codecs'    => 1,
                    'languages'        => $languageRows,
                ],
            ],
        ];
    }

    public function testLanguageLinkFiltersOnTheRawCodeNotTheDisplayName(): void
    {
        $html = $this->renderPanel($this->statsWithAudioLanguages([
            ['language' => 'English', 'language_code' => 'EN', 'count' => 7],
        ]));

        // The user sees "English"…
        self::assertStringContainsString('English', $html);
        // …but the filter must carry "EN"; "English" matches no row.
        $rules = $this->rulesFromLinkContaining($html, 'language_normalized');
        self::assertNotNull($rules, 'Language row should be a temp-filter link.');
        self::assertSame([[
            'source'   => 'audio',
            'field'    => 'language_normalized',
            'operator' => 'eq',
            'values'   => ['EN'],
        ]], $rules);
    }

    public function testUndLanguageBucketBecomesAnOrGroupCoveringNulls(): void
    {
        // The stats bucket is COALESCE(language_normalized,'und'), so 'und' is really
        // "tagged und OR not tagged at all". A plain eq matched 0 of 374 rows live.
        $html = $this->renderPanel($this->statsWithAudioLanguages([
            ['language' => 'und', 'language_code' => 'und', 'count' => 3],
        ]));

        $rules = $this->rulesFromLinkContaining($html, 'language_normalized');
        self::assertNotNull($rules);
        self::assertSame([
            ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['und'], 'connector' => 'or'],
            ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'is_null', 'values' => []],
        ], $rules);
    }

    public function testLanguageRowWithoutARawCodeRendersUnlinked(): void
    {
        // A stats payload cached before language_code existed must degrade to plain text
        // rather than emit a link that filters on "English" and matches nothing.
        $html = $this->renderPanel($this->statsWithAudioLanguages([
            ['language' => 'English', 'count' => 7],
        ]));

        self::assertStringContainsString('English', $html);
        self::assertNull($this->rulesFromLinkContaining($html, 'language_normalized'));
    }

    public function testServiceKindRowsLinkToTheirExactSourceFields(): void
    {
        $html = $this->renderPanel([
            'file_count'  => 10,
            'track_stats' => [
                'audio' => [
                    'total'            => 10,
                    'unique_languages' => 1,
                    'unique_codecs'    => 1,
                    'service_kinds'    => [
                        ['label' => 'Complete Main', 'value' => 'CM', 'count' => 5],
                        ['label' => 'Default', 'value' => '__default__', 'count' => 3],
                    ],
                ],
            ],
        ]);

        self::assertStringContainsString('Complete Main', $html);
        $serviceKind = $this->rulesFromLinkContaining($html, 'service_kind');
        self::assertNotNull($serviceKind);
        self::assertSame('contains_token', $serviceKind[0]['operator']);
        self::assertSame(['CM'], $serviceKind[0]['values']);

        $default = $this->rulesFromLinkContaining($html, 'default');
        self::assertNotNull($default);
        self::assertSame(['1'], $default[0]['values']);
    }

    public function testExtensionLinkUsesTheRawLowercaseKeyWhileDisplayingUppercase(): void
    {
        $html = $this->renderPanel([
            'file_count'     => 10,
            'category_stats' => ['video' => ['count' => 10, 'top10' => ['mkv' => 9, 'mp4' => 1]]],
        ]);

        $rules = $this->rulesFromLinkContaining($html, 'file_extension');
        self::assertNotNull($rules);
        self::assertSame(['mkv'], $rules[0]['values']);
        // Displayed uppercase for readability, filtered lowercase to match the data.
        self::assertStringContainsString('>MKV</a>', $html);
    }

    public function testLinksResetTheFilterPresetSoCountsMatchTheTooltip(): void
    {
        $html = $this->renderPanel([
            'file_count'     => 10,
            'category_stats' => ['video' => ['count' => 10, 'top10' => ['mkv' => 9]]],
        ]);

        self::assertStringContainsString('filter_preset_id=__none__', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
    }

    public function testLinksCarryTheLibraryScopeWhenThePanelIsScopedToOne(): void
    {
        $scoped = html_entity_decode($this->renderPanel([
            'file_count'     => 10,
            'category_stats' => ['video' => ['count' => 10, 'top10' => ['mkv' => 9]]],
        ], 12), ENT_QUOTES, 'UTF-8');
        self::assertStringContainsString('library_ids=12', $scoped);

        $allLibraries = html_entity_decode($this->renderPanel([
            'file_count'     => 10,
            'category_stats' => ['video' => ['count' => 10, 'top10' => ['mkv' => 9]]],
        ], null), ENT_QUOTES, 'UTF-8');
        self::assertStringNotContainsString('library_ids=', $allLibraries);
    }

    public function testVideoCodecRowLinksToTheVideoFormatField(): void
    {
        $html = $this->renderPanel([
            'file_count'  => 10,
            'track_stats' => ['video' => ['total' => 10, 'codecs' => [['format' => 'AV1', 'count' => 10]]]],
        ]);

        $rules = $this->rulesFromLinkContaining($html, 'video');
        self::assertNotNull($rules);
        self::assertSame([[
            'source'   => 'video',
            'field'    => 'format',
            'operator' => 'eq',
            'values'   => ['AV1'],
        ]], $rules);
    }

    public function testTheFilesCaptionSummarizesFoldersRatherThanAFigure(): void
    {
        $html = $this->renderPanel(['file_count' => 20, 'folder_count' => 4]);

        self::assertStringContainsString('20 files in 4 folders', $html);
        self::assertStringNotContainsString('fa-folder', $html);
    }

    public function testTitleBreakdownLinksUseTheCanonicalMetadataValue(): void
    {
        $html = $this->renderPanel([
            'title_count' => 5,
            'recently_added_title_count_30d' => 2,
            'title_stats' => [
                'original_languages' => [
                    ['label' => 'English', 'value' => 'en', 'count' => 5],
                ],
                'studios' => [
                    ['label' => 'HBO', 'value' => 'HBO', 'count' => 5],
                ],
            ],
        ]);

        self::assertStringContainsString('2 added in the last 30 days', $html);
        self::assertStringContainsString('Studio / Network', $html);
        $rules = $this->rulesFromLinkContaining($html, 'original_language');
        self::assertSame([[
            'source' => 'title',
            'field' => 'original_language',
            'operator' => 'eq',
            'values' => ['en'],
        ]], $rules);
    }

    public function testSizeBucketLinkUsesCleanInclusiveAndExclusiveBounds(): void
    {
        $html = $this->renderPanel([
            'file_count' => 3,
            'total_size_bytes' => 21_474_836_480,
            'size_distribution' => [[
                'key' => '5_10_gb',
                'label' => '5 - 10 GB',
                'min' => 5_368_709_120,
                'max' => 10_737_418_240,
                'file_count' => 3,
                'total_size_bytes' => 21_474_836_480,
            ]],
        ]);

        $rules = $this->rulesFromLinkContaining($html, 'file_size');
        self::assertSame([
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => [5_368_709_120]],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'lt', 'values' => [10_737_418_240]],
        ], $rules);
    }

    public function testSizeBreakdownSortsByFileShareAndShowsStorageBesideTheFileShare(): void
    {
        $html = $this->renderPanel([
            'file_count' => 10,
            'total_size_bytes' => 53_687_091_200,
            'size_distribution' => [
                [
                    'key' => '1_5_gb',
                    'label' => '1 - 5 GB',
                    'min' => 1_073_741_824,
                    'max' => 5_368_709_120,
                    'file_count' => 2,
                    'total_size_bytes' => 10_737_418_240,
                ],
                [
                    'key' => '5_10_gb',
                    'label' => '5 - 10 GB',
                    'min' => 5_368_709_120,
                    'max' => 10_737_418_240,
                    'file_count' => 8,
                    'total_size_bytes' => 42_949_672_960,
                ],
            ],
        ]);

        self::assertLessThan(strpos($html, '1 - 5 GB'), strpos($html, '5 - 10 GB'));
        self::assertStringContainsString('library-stats-bars library-stats-bars--noted', $html);
        self::assertStringContainsString(
            '<span class="library-stats-bars__note">40.00 GB</span><span class="library-stats-bars__count">8</span><span class="library-stats-bars__pct">80%</span>',
            $html,
        );
    }

    public function testEmptySizeBucketsAreHidden(): void
    {
        // querySizeDistribution re-expands every defined bucket with ?? 0, so ranges no
        // file falls into (e.g. "20 GB+" in a music library) would otherwise render as
        // empty 0% rows. Only non-empty buckets should appear.
        $html = $this->renderPanel([
            'file_count' => 5,
            'total_size_bytes' => 5_368_709_120,
            'size_distribution' => [
                [
                    'key' => 'under_100_mb', 'label' => '< 100 MB',
                    'min' => 0, 'max' => 104_857_600,
                    'file_count' => 5, 'total_size_bytes' => 5_368_709_120,
                ],
                [
                    'key' => '20_gb_plus', 'label' => '20 GB+',
                    'min' => 21_474_836_480, 'max' => null,
                    'file_count' => 0, 'total_size_bytes' => 0,
                ],
            ],
        ]);

        self::assertStringContainsString('&lt; 100 MB', $html);
        self::assertStringNotContainsString('20 GB+', $html);
    }

    /** All opens the breakdown modal only when the list leaves values out. */
    public function testAllLinksOnlyWhenTheListIsCapped(): void
    {
        $rows = static fn(int $count): array => array_map(
            static fn(int $index): array => ['label' => 'Studio ' . $index, 'value' => 'Studio ' . $index, 'count' => 20 - $index],
            range(1, $count),
        );
        $capped = $this->renderPanel(['title_count' => 100, 'title_stats' => ['studios' => $rows(11)]], 7);
        $whole = $this->renderPanel(['title_count' => 100, 'title_stats' => ['studios' => $rows(3)]], 7);

        self::assertStringContainsString('/partials/library-stats/breakdown?dimension=title.studios&amp;library_id=7', $capped);
        self::assertStringNotContainsString('Studio 11', $capped);
        self::assertStringNotContainsString('library-stats-set__all', $whole);
    }

    public function testShowInTableAppearsOnlyBesideARecentCount(): void
    {
        $recent = $this->renderPanel(['title_count' => 5, 'recently_added_title_count_30d' => 2], recentHref: '/media?temp_filters=recent');
        $quiet = $this->renderPanel(['title_count' => 5], recentHref: '/media?temp_filters=recent');

        self::assertStringContainsString('2 titles in the last 30 days', strip_tags($recent));
        self::assertStringContainsString('href="/media?temp_filters=recent"', $recent);
        self::assertStringContainsString('Nothing in the last 30 days', $quiet);
        self::assertStringNotContainsString('Show in Table', $quiet);
    }

    public function testTheDrawerOffersEverySectionAndOpensAtOverview(): void
    {
        $html = $this->renderPanel(['title_count' => 5, 'file_count' => 10]);

        self::assertSame(
            ['overview', 'history', 'titles', 'files', 'video', 'audio', 'text', 'sources'],
            self::captured('/data-action="library-band.section" data-section="([a-z]+)"/', $html),
        );
        self::assertSame(
            ['overview', 'history', 'titles', 'files', 'video', 'audio', 'text', 'sources'],
            self::captured('/data-library-section="([a-z]+)"/', $html),
        );
        self::assertMatchesRegularExpression('/data-library-section="overview" aria-label="Overview">/', $html);
        self::assertMatchesRegularExpression('/data-library-section="titles" aria-label="Titles" hidden>/', $html);
        self::assertStringContainsString('id="library-stats-drawer" hidden', $html);
    }

    public function testSubtitleCoverageAndSourcesRenderInTheDrawer(): void
    {
        $html = $this->renderPanel([
            'file_count' => 10,
            'title_count' => 5,
            'titles_with_subs' => 4,
            'subtitle_coverage_pct' => 80,
            'enrichable_file_count' => 10,
            'missing_mediainfo_count' => 1,
            'missing_media_manager_title_count' => 2,
            'media_server_coverage' => ['plex' => ['total' => 5, 'linked' => 4]],
            'track_stats' => [
                'text' => [
                    'total' => 20,
                    'unique_languages' => 1,
                    'unique_codecs' => 1,
                    'codecs' => [['format' => 'UTF-8', 'count' => 20]],
                ],
            ],
        ]);

        self::assertStringContainsString('<span>20 subtitle tracks</span> <span>80% of titles have subtitles</span>', $html);
        self::assertSame(['Files', 'Media Managers', 'Media Servers'], self::captured('/library-stats-sources__group">([^<]+)</', $html));
        self::assertStringContainsString('1 file not analyzed', $html);
        self::assertStringContainsString('2 titles not linked', $html);
        self::assertStringContainsString('1 title not linked', $html);
        self::assertStringContainsString('<span class="library-stats-sources__pct">90%</span>', $html);
        self::assertStringContainsString('Settings', $html);
    }

    /**
     * Sources may not invent a provider.
     *
     * The media manager row has a fallback for a payload with no per-*arr coverage, and it
     * stands only on an install that has a media manager, since no scan ever covers a
     * provider that was never connected. MediaInfo stays, and must: it reads the files
     * themselves, so its coverage is a real number on every install.
     */
    public function testSourcesOmitProvidersTheInstallDoesNotHave(): void
    {
        $html = $this->renderPanel([
            'file_count'                        => 10,
            'title_count'                       => 5,
            'enrichable_file_count'             => 10,
            'missing_mediainfo_count'           => 1,
            'missing_media_manager_title_count' => 5,
        ], null, ['mediainfo']);

        // The Sources section alone, because the shelf's artwork hint names Plex as a source to connect.
        $sources = substr($html, (int) strpos($html, 'data-library-section="sources"'));
        self::assertStringContainsString('MediaInfo', $sources);
        self::assertStringNotContainsString('Media manager', $sources);
        self::assertStringNotContainsString('Plex', $sources);
    }

    /**
     * A payload whose per-app coverage is empty, because the media manager of the library's
     * titles is off, shows no Media Managers row, even while another media manager is on, so a
     * Radarr that is off does not come back as a Media Manager row with every film not linked.
     */
    public function testAnEmptyPerAppCoverageShowsNoMediaManagerRow(): void
    {
        $html = $this->renderPanel([
            'file_count'                        => 10,
            'title_count'                       => 5,
            'missing_media_manager_title_count' => 5,
            'media_manager_coverage'            => [],
            'media_server_coverage'             => ['plex' => ['total' => 5, 'linked' => 4]],
        ]);

        $sources = substr($html, (int) strpos($html, 'data-library-section="sources"'));
        self::assertSame(['Media Servers'], self::captured('/library-stats-sources__group">([^<]+)</', $sources));
        self::assertStringNotContainsString('5 titles not linked', $sources);
    }

    /** A server the library was never synced to adds no row, so no Plex row stands in for one. */
    public function testNoServerRowWithoutItsCoverage(): void
    {
        $html = $this->renderPanel([
            'file_count'  => 10,
            'title_count' => 5,
        ], null, ['jellyfin', 'plex', 'mediainfo']);

        self::assertStringNotContainsString('Plex', $html);
        self::assertStringNotContainsString('Jellyfin', $html);
    }

    /**
     * The MediaInfo row measures the files the enrichment rules cover, so a library of ten
     * files with four enrichable, three of them analyzed, reads 75%, not 90%.
     */
    public function testTheMediaInfoRowIsAShareOfTheEnrichableFiles(): void
    {
        $html = $this->renderPanel([
            'file_count'              => 10,
            'title_count'             => 5,
            'enrichable_file_count'   => 4,
            'missing_mediainfo_count' => 1,
        ], null, ['mediainfo']);

        self::assertStringContainsString('1 file not analyzed', $html);
        self::assertStringContainsString('<span class="library-stats-sources__pct">75%</span>', $html);
    }

    public function testTheMediaInfoGapLinksToFilesWithoutAnAnalysis(): void
    {
        $html = $this->renderPanel([
            'file_count'               => 10,
            'title_count'              => 5,
            'enrichable_file_count'    => 10,
            'missing_mediainfo_count'  => 3,
        ]);

        self::assertSame(
            [[['source' => 'general', 'field' => 'analyzed', 'operator' => 'eq', 'values' => ['missing']]]],
            $this->allRulesFromLinksContaining($html, '"field":"analyzed"'),
        );
    }

    public function testEachSourceGapLinksToItsOwnPresenceSource(): void
    {
        $html = $this->renderPanel([
            'file_count'                        => 10,
            'title_count'                       => 5,
            'missing_media_manager_title_count' => 2,
            'media_server_coverage'             => ['plex' => ['total' => 5, 'linked' => 4]],
        ]);

        self::assertSame(
            [[['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']]]],
            $this->allRulesFromLinksContaining($html, '"mediamanager_title"'),
        );
        self::assertSame(
            [[['source' => 'plex_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']]]],
            $this->allRulesFromLinksContaining($html, '"plex_title"'),
        );
    }

    public function testEveryLinkedMediaServerGetsItsOwnRow(): void
    {
        // `mediaserver_titles` is shared across services, so Sources reports each one
        // separately instead of standing in for all of them with Plex.
        $html = $this->renderPanel([
            'file_count'            => 10,
            'title_count'           => 100,
            'media_server_coverage' => [
                'plex'     => ['total' => 100, 'linked' => 98],
                'jellyfin' => ['total' => 100, 'linked' => 60],
                // Never synced. A row at nothing would be noise in every library.
                'emby'     => ['total' => 100, 'linked' => 0],
            ],
        ]);

        self::assertStringContainsString('2 titles not linked', $html);
        self::assertStringContainsString('40 titles not linked', $html);
        self::assertStringNotContainsString('Emby', $html);
        foreach (['jellyfin_title', 'plex_title'] as $source) {
            $links = $this->allRulesFromLinksContaining($html, '"' . $source . '"');
            self::assertCount(1, $links, $source . ' links its gap once.');
            self::assertCount(1, $links[0], 'A media server holds the whole library, so no kind scope.');
        }
        self::assertSame([], $this->allRulesFromLinksContaining($html, '"emby_title"'));
    }

    public function testServarrCoverageIsBrokenDownPerArrAndScopedToTheKindItOwns(): void
    {
        // An *arr only ever holds titles of one kind, so its coverage is counted over
        // those titles alone. An unscoped "Sonarr missing" would be every movie and
        // album in the library. The link has to carry the same scope as the count.
        $html = $this->renderPanel([
            'file_count'             => 10,
            'title_count'            => 100,
            'media_manager_coverage' => [
                'radarr' => ['kind' => 'movie', 'total' => 60, 'linked' => 60],
                'sonarr' => ['kind' => 'series', 'total' => 40, 'linked' => 30],
            ],
        ]);

        self::assertStringContainsString('Radarr', $html);
        self::assertStringContainsString('Every one linked', $html);
        // Lidarr has no albums in this library, so it contributes no row at all.
        self::assertStringNotContainsString('Lidarr', $html);
        // 30 of 40 series is 75%, against the *arr's own kind total. Not the 100 titles in
        // the library, which would read 30%.
        self::assertStringContainsString('<span class="library-stats-sources__pct">75%</span>', $html);
        self::assertStringContainsString('10 series not linked', $html);
        self::assertSame(
            [[
                ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']],
                ['source' => 'mediamanager_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']],
            ]],
            $this->allRulesFromLinksContaining($html, '"mediamanager_title"'),
        );
    }

    public function testMediaManagerCoverageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $html = $this->renderPanel([
                'file_count' => 10, 'title_count' => 5,
                'media_manager_coverage' => ['fakeserver' => ['kind' => 'series', 'total' => 5, 'linked' => 3]],
            ]);
            self::assertStringContainsString('Fake Server', $html);
            self::assertStringContainsString('2 series not linked', $html);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    /**
     * Each metadata provider gets a row in a group of its own after the media servers, whose
     * share is of the kinds the matching settings require it for and whose link lists those of
     * its titles it has not matched, so with the defaults TheTVDB counts the series and TMDB the
     * movies of every library.
     */
    public function testEachMetadataProviderGetsARowAfterTheMediaServers(): void
    {
        $html = $this->renderPanel([
            'file_count'                 => 10,
            'title_count'                => 100,
            'media_manager_coverage'     => [],
            'media_server_coverage'      => ['plex' => ['total' => 100, 'linked' => 98]],
            'metadata_provider_coverage' => [
                'thetvdb'    => ['movie' => ['total' => 60, 'linked' => 1], 'series' => ['total' => 40, 'linked' => 30]],
                'themoviedb' => ['movie' => ['total' => 60, 'linked' => 58], 'series' => ['total' => 40, 'linked' => 2]],
            ],
        ], null, ['plex', 'mediainfo', 'thetvdb', 'themoviedb']);

        $sources = substr($html, (int) strpos($html, 'data-library-section="sources"'));
        self::assertSame(['Media Servers', 'Metadata Providers'], self::captured('/library-stats-sources__group">([^<]+)</', $sources));
        self::assertSame(['Plex', 'TVDB', 'TMDB'], self::captured('/library-stats-sources__name">\s*<[^>]+><\/[^>]+>\s*([^<]+)</', $sources));
        self::assertStringContainsString('10 series not matched', $sources);
        self::assertStringContainsString('2 movies not matched', $sources);
        self::assertStringContainsString('<span class="library-stats-sources__pct">75%</span>', $sources);
        self::assertStringContainsString('--state-dot-color: var(--tvdb, var(--accent))', $sources);
        self::assertSame(
            [[
                ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']],
                ['source' => 'thetvdb_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']],
            ]],
            $this->allRulesFromLinksContaining($html, '"thetvdb_title"'),
        );
        self::assertSame(
            [[
                ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie']],
                ['source' => 'themoviedb_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']],
            ]],
            $this->allRulesFromLinksContaining($html, '"themoviedb_title"'),
        );
    }

    /**
     * With the default matching settings a Movies library shows a TMDB row and no TVDB row, and a
     * Series library a TVDB row and no TMDB row, because Metadata Matches asks TheTVDB about no
     * movie and TMDB about no series.
     */
    public function testTheDefaultSettingsShowOneProviderForEachKind(): void
    {
        $providers = ['mediainfo', 'thetvdb', 'themoviedb'];
        $movies = $this->renderPanel(['file_count' => 10, 'title_count' => 10, 'metadata_provider_coverage' => [
            'thetvdb'    => ['movie' => ['total' => 10, 'linked' => 7]],
            'themoviedb' => ['movie' => ['total' => 10, 'linked' => 9]],
        ]], 1, $providers);
        $series = $this->renderPanel(['file_count' => 10, 'title_count' => 6, 'metadata_provider_coverage' => [
            'thetvdb'    => ['series' => ['total' => 6, 'linked' => 5]],
            'themoviedb' => ['series' => ['total' => 6, 'linked' => 4]],
        ]], 2, $providers);

        self::assertSame(['TMDB'], $this->providerNames($movies));
        self::assertStringContainsString('1 movie not matched', $movies);
        self::assertSame(['TVDB'], $this->providerNames($series));
        self::assertStringContainsString('1 series not matched', $series);
    }

    /**
     * Both for a kind shows both providers' rows for it, and a provider required for movies and
     * series counts them as titles, its link keeping both kinds.
     */
    public function testBothShowsBothRowsAndAProviderOfSeveralKindsCountsTitles(): void
    {
        $html = $this->renderPanel([
            'file_count'                 => 10,
            'title_count'                => 100,
            'metadata_provider_coverage' => [
                'thetvdb'    => ['movie' => ['total' => 50, 'linked' => 45], 'series' => ['total' => 40, 'linked' => 35]],
                'themoviedb' => ['movie' => ['total' => 50, 'linked' => 48], 'series' => ['total' => 40, 'linked' => 32]],
            ],
        ], null, ['mediainfo', 'thetvdb', 'themoviedb'], '', ['themoviedb' => ['movie', 'series'], 'thetvdb' => ['series']]);

        self::assertSame(['TVDB', 'TMDB'], $this->providerNames($html));
        self::assertStringContainsString('5 series not matched', $html);
        self::assertStringContainsString('10 titles not matched', $html);
        self::assertSame(
            [[
                ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie', 'series']],
                ['source' => 'themoviedb_title', 'field' => 'linked', 'operator' => 'eq', 'values' => ['missing']],
            ]],
            $this->allRulesFromLinksContaining($html, '"themoviedb_title"'),
        );
    }

    /**
     * A provider Tabularr cannot ask, such as one with no API key, gets no row, because the media
     * table says it is not connected and the row's link would list no title.
     */
    public function testAProviderTabularrCannotAskGetsNoRow(): void
    {
        $html = $this->renderPanel([
            'file_count'                 => 10,
            'title_count'                => 100,
            'metadata_provider_coverage' => [
                'thetvdb'    => ['series' => ['total' => 40, 'linked' => 30]],
                'themoviedb' => ['series' => ['total' => 40, 'linked' => 20]],
            ],
        ], null, ['mediainfo', 'themoviedb'], '', ['themoviedb' => ['series'], 'thetvdb' => ['series']]);

        $sources = substr($html, (int) strpos($html, 'data-library-section="sources"'));
        self::assertStringContainsString('20 series not matched', $sources);
        self::assertStringNotContainsString('TVDB', $sources);
        self::assertSame([], $this->allRulesFromLinksContaining($html, '"thetvdb_title"'));
    }

    /**
     * With only MediaInfo and the metadata providers, the note under the rows says nothing of a
     * server or of links to fix in Connections, which no row there has.
     */
    public function testTheNoteSpeaksOfLinksOnlyBesideAManagerOrAServer(): void
    {
        $providersOnly = $this->renderPanel([
            'file_count'                 => 10,
            'title_count'                => 5,
            'enrichable_file_count'      => 10,
            'missing_mediainfo_count'    => 1,
            'metadata_provider_coverage' => ['themoviedb' => ['movie' => ['total' => 5, 'linked' => 4]]],
        ], null, ['mediainfo', 'themoviedb']);
        $note = self::captured('/library-stats-drawer__note">(.*?)<\/p>/s', substr($providersOnly, (int) strpos($providersOnly, 'data-library-section="sources"')));

        self::assertSame(['Click a count to show those titles in the table.'], $note);
        self::assertStringContainsString('1 movie not matched', $providersOnly);

        $withServer = $this->renderPanel([
            'file_count'            => 10,
            'title_count'           => 5,
            'media_server_coverage' => ['plex' => ['total' => 5, 'linked' => 4]],
        ]);
        $sources = substr($withServer, (int) strpos($withServer, 'data-library-section="sources"'));
        self::assertStringContainsString('A title that a server leaves out on purpose counts here too', $sources);
        self::assertStringContainsString('Links are fixed in', $sources);
    }

    /** @return list<string> The names of the Sources section's metadata provider rows. */
    private function providerNames(string $html): array
    {
        $sources = substr($html, (int) strpos($html, 'data-library-section="sources"'));

        return array_values(array_intersect(self::captured('/library-stats-sources__name">\s*<[^>]+><\/[^>]+>\s*([^<]+)</', $sources), ['TMDB', 'TVDB']));
    }

    /** @return list<string> */
    private static function captured(string $pattern, string $html): array
    {
        preg_match_all($pattern, $html, $found);

        return array_map(static fn(string $value): string => trim($value), $found[1]);
    }
}
