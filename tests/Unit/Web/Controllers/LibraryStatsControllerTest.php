<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ArtworkFlags;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\RequiredProviders;
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use App\Web\Controllers\LibraryStatsController;
use App\Web\Http\Request;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Web\TitleArtworkUrlsFactory;

/**
 * The library statistics panel, its breakdown modal and the recalculation, served by
 * {@see LibraryStatsController}.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryStatsControllerTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;
    private LibraryStatsController $controller;

    /** @var MockObject&LibraryRepository */
    private LibraryRepository $libraryRepo;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var MockObject&UpdateLibraryStatisticsTaskLauncher */
    private UpdateLibraryStatisticsTaskLauncher $statsTaskLauncher;
    /** @var Stub&LibraryRegistry */
    private LibraryRegistry $libraryRegistry;
    /** @var Stub&LibraryStatisticsService */
    private LibraryStatisticsService $statsService;
    /** @var Stub&AppSettingsRepository */
    private AppSettingsRepository $appSettingsRepo;
    /** @var Stub&Config */
    private Config $config;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->libraryRepo = $this->createMock(LibraryRepository::class);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->statsService = self::createStub(LibraryStatisticsService::class);
        $this->statsTaskLauncher = $this->createMock(UpdateLibraryStatisticsTaskLauncher::class);
        $this->appSettingsRepo = self::createStub(AppSettingsRepository::class);
        $this->config = self::createStub(Config::class);
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $ddl = new SchemaDdlOperations($mainDatabase, $logger);
        (new CurrentSchema($mainDatabase, $ddl))->create();
        $calculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );

        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;
        $this->controller = new LibraryStatsController(
            $this->libraryRepo,
            $this->statsService,
            $calculator,
            $this->viewRenderer,
            self::createStub(ResultHandler::class),
            $this->statsTaskLauncher,
            $this->appSettingsRepo,
            $logger,
            $this->libraryRegistry,
            // Bool settings read false off this stub, so friendly mediainfo labels are off
            // and these cases see the raw breakdown values.
            $this->config,
            new ProviderAvailability($this->createMock(ConnectionRegistry::class)),
            \Tests\Support\Web\TitleArtworkUrlsFactory::over($mainDatabase, self::createStub(ConnectionRegistry::class)),
            new MetadataProviderTitlesRegistry(['themoviedb' => new FakeMetadataProviderTitles(), 'thetvdb' => $tvdb]),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testLibraryPanelPassesMusicMediaTypeToTheView(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(
            static fn(string $key, string $default = ''): string => $key === 'library_ids' ? '5' : $default,
        );

        $this->statsService->method('getStats')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([
            ['id' => 5, 'config_key' => 'music', 'name' => 'Music', 'description' => ''],
        ]));
        $this->libraryRegistry->method('getLibraries')->willReturn([
            new Library('music', 'Music', '', [
                new LibraryPath('/media/Music', 'music', 1, 'lidarr_main', true),
            ]),
        ]);
        $this->viewRenderer->expects(self::once())
            ->method('render')
            ->with(
                'partials/library-stats-panel.php',
                self::callback(static fn(array $payload): bool => ($payload['libraryMediaType'] ?? null) === 'music'),
            )
            ->willReturn('<section data-media-type="music"></section>');

        $response = $this->controller->libraryPanel($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-media-type="music"', $response->getBody());
    }

    /** The panel asks the artwork authority for the images of each recent title, which Plex holds here. */
    public function testLibraryPanelAsksTheAuthorityForEachRecentTitlesImages(): void
    {
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 42, ArtworkFlags::POSTER | ArtworkFlags::FANART);
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturn('');
        $this->statsService->method('getStats')->willReturn(Result::successWithArray([
            'recently_added_titles' => [
                ['id' => 42, 'title' => 'Dune'],
            ],
        ]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));

        $titles = null;
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $payload) use (&$titles): string {
                $stats = $payload['stats'] ?? [];
                $titles = is_array($stats) ? ($stats['recently_added_titles'] ?? null) : null;

                return '';
            },
        );

        $this->controller->libraryPanel($request);

        self::assertSame([[
            'id'         => 42,
            'title'      => 'Dune',
            'poster'     => '/media/42/artwork?type=poster',
            'banner'     => '',
            'fanart'     => '/media/42/artwork?type=fanart',
        ]], $titles);
    }

    /**
     * A library whose backdrop pool has no wide image draws its backdrop from the shelf: from the
     * titles there with a wide image, and otherwise from those with a cover or a poster.
     */
    public function testABackdropPoolWithNoWideImageTakesTheShelfsCovers(): void
    {
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 8, ArtworkFlags::POSTER);
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 9, ArtworkFlags::POSTER);
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 11, ArtworkFlags::POSTER | ArtworkFlags::FANART);
        $poster = ['id' => 8, 'title' => 'Poster Only'];
        $wide = ['id' => 11, 'title' => 'Wide'];
        $shelf = [['id' => 9, 'title' => 'On the Shelf'], ['id' => 10, 'title' => 'No Cover']];
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturn('');
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));
        $this->statsService->method('getStats')->willReturnOnConsecutiveCalls(
            Result::successWithArray(['recently_added_titles' => $shelf, 'backdrop_titles' => [$poster]]),
            Result::successWithArray(['recently_added_titles' => [...$shelf, $wide], 'backdrop_titles' => [$poster]]),
            Result::successWithArray(['recently_added_titles' => $shelf, 'backdrop_titles' => [$poster, $wide]]),
        );
        $pools = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$pools): string {
            $stats = is_array($data['stats'] ?? null) ? $data['stats'] : [];
            $pools[] = array_column(is_array($stats['backdrop_titles'] ?? null) ? $stats['backdrop_titles'] : [], 'title');

            return '';
        });

        foreach (range(1, 3) as $ignored) {
            $this->controller->libraryPanel($request);
        }

        self::assertSame([['On the Shelf'], ['Wide'], ['Wide']], $pools);
    }

    /**
     * The backdrop pool gets the same artwork URLs as the shelf and keeps the candidates with a
     * wide image, and Show in Table gets its filter.
     */
    public function testLibraryPanelLinksTheBackdropPoolAndTheRecentTitles(): void
    {
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 7, ArtworkFlags::POSTER | ArtworkFlags::BANNER);
        TitleArtworkUrlsFactory::seedMediaServer($this->db, 8, ArtworkFlags::POSTER);
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(
            static fn(string $key, string $default = ''): string => $key === 'library_ids' ? '5' : $default,
        );
        $this->statsService->method('getStats')->willReturn(Result::successWithArray([
            'recently_added_since' => 1_790_000_030,
            'backdrop_titles' => [
                ['id' => 7, 'title' => 'Arcane'],
                ['id' => 8, 'title' => 'Poster Only'],
            ],
        ]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));

        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$payload): string {
                $payload = $data;

                return '';
            },
        );

        $this->controller->libraryPanel($request);

        $stats = is_array($payload['stats'] ?? null) ? $payload['stats'] : [];
        self::assertSame([[
            'id'         => 7,
            'title'      => 'Arcane',
            'poster'     => '/media/7/artwork?type=poster',
            'banner'     => '/media/7/artwork?type=banner',
            'fanart'     => '',
        ]], $stats['backdrop_titles'] ?? null);
        $href = Cast::toString($payload['recentHref'] ?? '');
        parse_str(Cast::toString(parse_url($href, PHP_URL_QUERY)), $query);
        self::assertSame('5', $query['library_ids'] ?? null);
        self::assertSame(
            [['source' => 'title', 'field' => 'added_at', 'operator' => 'gte', 'values' => ['2026-09-21 14:13 UTC']]],
            json_decode(Cast::toString($query['temp_filters'] ?? ''), true),
        );
    }

    /** All Libraries names every library, for the drawer's Libraries list and what each one added. */
    public function testAllLibrariesPassesEveryLibrarysName(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(static fn(string $key, string $default = ''): string => $default);
        $this->statsService->method('getStats')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([
            ['id' => 5, 'config_key' => 'music', 'name' => 'Music', 'description' => ''],
            ['id' => 6, 'config_key' => 'movies', 'name' => 'Movies', 'description' => ''],
        ]));

        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$payload): string {
                $payload = $data;

                return '';
            },
        );

        $this->controller->libraryPanel($request);

        self::assertSame([5 => 'Music', 6 => 'Movies'], $payload['libraryNames'] ?? null);
        self::assertSame('All Libraries', $payload['libraryName'] ?? null);
        self::assertTrue($payload['isAllLibraries'] ?? null);
    }

    /**
     * The panel gets the kinds each metadata provider is required for from the Movie Matching and
     * Series Matching settings on every render, so a saved change to either shows in the Sources
     * section without counting the library again.
     */
    public function testThePanelGetsEachProvidersRequiredKindsFromTheSettings(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(static fn(string $key, string $default = ''): string => $default);
        $this->statsService->method('getStats')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));
        $series = 'tvdb';
        $this->config->method('settingString')->willReturnCallback(
            static function (string $key) use (&$series): string {
                return match ($key) {
                    RequiredProviders::KEYS['movie']  => 'tmdb',
                    RequiredProviders::KEYS['series'] => $series,
                    default                           => '',
                };
            },
        );
        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$payload): string {
                $payload = $data;

                return '';
            },
        );

        $this->controller->libraryPanel($request);
        self::assertSame(['thetvdb' => ['series'], 'themoviedb' => ['movie']], $payload['provider_required_kinds'] ?? null);

        $series = RequiredProviders::BOTH;
        $this->controller->libraryPanel($request);
        self::assertSame(['thetvdb' => ['series'], 'themoviedb' => ['movie', 'series']], $payload['provider_required_kinds'] ?? null);
    }

    /** A payload with no window, one cached before the sources dated titles, offers no link. */
    public function testLibraryPanelOffersNoRecentLinkWithoutAWindow(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturn('');
        $this->statsService->method('getStats')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));

        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$payload): string {
                $payload = $data;

                return '';
            },
        );

        $this->controller->libraryPanel($request);

        self::assertSame('', $payload['recentHref'] ?? null);
    }

    public function testLibraryStatsBreakdownRejectsInvalidDimension(): void
    {
        $response = $this->controller->libraryStatsBreakdown(new Request(
            'GET',
            '/partials/library-stats/breakdown',
            ['dimension' => 'video.invalid'],
        ));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('Unknown library statistics dimension', $response->getBody());
    }

    public function testLibraryStatsBreakdownRendersCanonicalModalForValidDimension(): void
    {
        $expectedTitle = 'Audio Languages';
        $this->viewRenderer->expects(self::once())
            ->method('render')
            ->with(
                'partials/library-stats-breakdown-modal.php',
                self::callback(static fn(array $payload): bool => ($payload['dimensionTitle'] ?? null) === 'Audio Languages'),
            )
            ->willReturn('<div class="modal-backdrop">' . $expectedTitle . '</div>');

        $response = $this->controller->libraryStatsBreakdown(new Request(
            'GET',
            '/partials/library-stats/breakdown',
            ['dimension' => 'audio.languages'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('modal-backdrop', $response->getBody());
        self::assertStringContainsString($expectedTitle, $response->getBody());
    }

    public function testLibraryStatsRecalculateLaunchesAllLibrariesAndReturnsStatus(): void
    {
        $this->statsTaskLauncher->expects(self::once())
            ->method('launchIfNotActive')
            ->with(null)
            ->willReturn(true);

        $this->viewRenderer->expects(self::once())
            ->method('render')
            ->with(
                'partials/settings/media-table/library-stats-recalculate-status.php',
                ['message' => 'The recalculation is queued. The statistics refresh when it ends.', 'failed' => false],
            )
            ->willReturn('<span class="dir-status--ok">Recalculation started</span>');

        $response = $this->controller->libraryStatsRecalculate(new Request(
            'POST',
            '/settings/library-stats/recalculate',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Recalculation started', $response->getBody());
    }

    /**
     * The panel's compute is always every library, even when one library is selected
     * and names itself in the request.
     *
     * The spinner it drives says "Analyzing Libraries", and a run that refreshed only the
     * library on screen would leave the rest stale underneath that claim. The launch delay
     * sharpens it: switch library during the wait and the new panel starts its own minute,
     * so a person can be looking at hour-old figures on a panel that appears to have just
     * finished analyzing them.
     *
     * (It reached this behavior by accident once. The view sent `library_ids` and the
     * controller read `library_id`, so the scope silently never applied. It is the wanted
     * behavior, so it is now stated instead of relied upon.)
     */
    public function testThePanelComputeLaunchesEveryLibraryEvenWhenOneIsSelected(): void
    {
        $this->statsTaskLauncher->expects(self::once())
            ->method('launchIfNotActive')
            ->with(null)
            ->willReturn(true);

        $response = $this->controller->libraryPanelCompute(new Request(
            'POST',
            '/partials/library-panel/compute',
            ['library_ids' => '3', 'library_id' => '3'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ok":true', $response->getBody());
    }

    /** @return array<string, array{string, string}> */
    public static function dimensions(): array
    {
        return [
            'kinds' => ['title.kinds', 'Titles by Media Type'],
            'statuses' => ['title.statuses', 'Titles by Status'],
            'certifications' => ['title.certifications', 'Titles by Certification'],
            'original languages' => ['title.original_languages', 'Titles by Original Language'],
            'release years' => ['title.release_years', 'Titles by Release Year'],
            'studios' => ['title.studios', 'Titles by Studio / Network'],
            'genres' => ['title.genres', 'Titles by Genre'],
            'video codecs' => ['video.codecs', 'Video Codecs'],
            'profiles' => ['video.format_profiles', 'Video Format Profile'],
            'levels' => ['video.format_levels', 'Video Format Level'],
            'resolutions' => ['video.resolutions', 'Video Resolution'],
            'aspect ratios' => ['video.display_aspect_ratios', 'Video Aspect Ratio'],
            'frame rates' => ['video.frame_rates', 'Video Frame Rate'],
            'primaries' => ['video.colour_primaries', 'Video Colour Primaries'],
            'audio languages' => ['audio.languages', 'Audio Languages'],
            'audio codecs' => ['audio.codecs', 'Audio Codecs'],
            'commercials' => ['audio.format_commercials', 'Audio Commercial Name'],
            'channels' => ['audio.channels', 'Audio Channels'],
            'layouts' => ['audio.channel_layouts', 'Audio Channel Layout'],
            'bit rate modes' => ['audio.bit_rate_modes', 'Audio Bit Rate Mode'],
            'bit depths' => ['audio.bit_depths', 'Audio Bit Depth'],
            'sampling rates' => ['audio.sampling_rates', 'Audio Sampling Rate'],
            'audio kinds' => ['audio.service_kinds', 'Audio Service Kind'],
            'text languages' => ['text.languages', 'Text Languages'],
            'text codecs' => ['text.codecs', 'Text Codecs'],
            'text kinds' => ['text.service_kinds', 'Text Service Kind'],
            'video extensions' => ['files.extensions.video', 'Video File Extensions'],
            'audio extensions' => ['files.extensions.audio', 'Audio File Extensions'],
            'image extensions' => ['files.extensions.image', 'Image File Extensions'],
            'subtitle extensions' => ['files.extensions.subtitle', 'Subtitle File Extensions'],
        ];
    }

    /** Each accepted dimension keeps its label and selected library in the modal response. */
    #[DataProvider('dimensions')]
    public function testBreakdownDimensionsKeepTheirLabelsScopeAndResponse(string $dimension, string $title): void
    {
        $this->libraryRepo->method('loadNameMap')->willReturn([]);
        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$payload): string {
            $payload = [$view, $data];
            return '<section>breakdown</section>';
        });
        $response = $this->controller->libraryStatsBreakdown(new Request('GET', '/breakdown', ['dimension' => $dimension, 'library_id' => '5']));

        self::assertSame(
            [200, ['Content-Type' => 'text/html; charset=UTF-8'], '<section>breakdown</section>',
                ['partials/library-stats-breakdown-modal.php', ['dimensionTitle' => $title, 'dimension' => $dimension,
                    'libraryId' => 5, 'scopeName' => 'Library 5', 'rows' => [], 'uniqueValues' => 0, 'baseTotal' => 0]]],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody(), $payload],
        );
    }

    /** Unrecognized file categories do not render a breakdown. */
    public function testAnUnknownFileCategoryHasACompleteNotFoundResponse(): void
    {
        $response = $this->controller->libraryStatsBreakdown(new Request('GET', '/breakdown', ['dimension' => 'files.extensions.secret']));

        self::assertSame(
            [404, ['Content-Type' => 'text/plain; charset=UTF-8'], 'Unknown library statistics dimension.'],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }

    /** Recalculation reports an active run and keeps its cooldown bypass. */
    public function testRecalculationAlreadyRunningPinsItsLaunchAndHtml(): void
    {
        $launches = [];
        $this->statsTaskLauncher->method('launchIfNotActive')->willReturnCallback(static function (?int $id, bool $bypassCooldown = false) use (&$launches): bool {
            $launches[] = [$id, $bypassCooldown];
            return false;
        });
        $this->statsTaskLauncher->method('isRunActive')->willReturn(true);
        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$payload): string {
            $payload = [$view, $data];
            return '<span>active</span>';
        });
        $response = $this->controller->libraryStatsRecalculate(new Request('POST', '/recalculate'));

        self::assertSame(
            [200, ['Content-Type' => 'text/html; charset=UTF-8'], '<span>active</span>', [[null, true]],
                ['partials/settings/media-table/library-stats-recalculate-status.php', ['message' => 'A recalculation is already queued or running. The statistics refresh when it ends.', 'failed' => false]]],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody(), $launches, $payload],
        );
    }

    /** A launch that failed, with no run to cover it, is not worded as one that started or runs. */
    public function testARecalculationThatDidNotStartSaysSo(): void
    {
        $this->statsTaskLauncher->method('launchIfNotActive')->willReturn(false);
        $this->statsTaskLauncher->method('isRunActive')->willReturn(false);
        $payload = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$payload): string {
            $payload = $data;
            return '';
        });

        $this->controller->libraryStatsRecalculate(new Request('POST', '/recalculate'));

        self::assertSame(['message' => 'The recalculation could not be queued. The log has the reason.', 'failed' => true], $payload);
    }

    /** Refresh and compute launch every library while the panel reads its stale cache. */
    public function testPanelAndComputePinTheirCompleteResponsesAndLaunchScope(): void
    {
        $launches = [];
        $this->statsTaskLauncher->method('launchIfNotActive')->willReturnCallback(static function (?int $id) use (&$launches): bool {
            $launches[] = $id;
            return true;
        });
        $reads = [];
        $this->statsService->method('getStats')->willReturnCallback(static function (?int $id, bool $allowStale = false, int $ttlSeconds = 0) use (&$reads): Result {
            $reads[] = [$id, $allowStale, $ttlSeconds];
            return Result::databaseFailure('Cache unavailable');
        });
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::databaseFailure('Settings unavailable'));
        $this->libraryRepo->method('listLibraries')->willReturn(Result::successWithArray([]));
        $views = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$views): string {
            $views[] = [$view, $data['stats'], $data['isAllLibraries'], $data['isStale']];
            return '<section>panel</section>';
        });
        $panel = $this->controller->libraryPanel(new Request('GET', '/panel', ['library_ids' => '2,3', 'refresh' => '1']));
        $compute = $this->controller->libraryPanelCompute(new Request('POST', '/compute', ['library_id' => '5']));

        self::assertSame(
            [200, ['Content-Type' => 'text/html; charset=UTF-8'], '<section>panel</section>',
                200, ['Content-Type' => 'application/json; charset=UTF-8'], '{"ok":true}', [null, null], [[null, true, 21600]],
                [['partials/library-stats-panel.php', [], true, false]]],
            [$panel->getStatusCode(), $panel->getHeaders(), $panel->getBody(), $compute->getStatusCode(), $compute->getHeaders(), $compute->getBody(), $launches, $reads, $views],
        );
    }
}
