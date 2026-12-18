<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ArtworkFlags;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\NfoIds\NfoIdConflict;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Web\Http\Request;
use App\Web\Models\GeneralSearchResult;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderGrowthRepository;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleEvaluatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MetadataProvider\FixedNfoIds;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Web\TitleArtworkUrlsFactory;

final class MediaTableServiceTest extends TestCase
{
    /** Friendly format suggestions sort, deduplicate, search displayed names, and honor the exact limit. */
    public function testTranslatedSuggestionsPreserveDisplayedValuesAndLimit(): void
    {
        $repository = $this->createMock(DistinctFilterValueRepository::class);
        $repository->expects(self::exactly(3))->method('fetchDistinctFilterValues')->with('text', 'format', 500, '')
            ->willReturn(Result::successWithArray(['values' => ['UTF-8', 'SubRip', '', 'ASS', 'PGS', 'z10', 'Z2']]));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $service = $this->makeService(self::createStub(MediaTableRepository::class), config: $config, distinctFilterValueRepository: $repository);
        foreach ([[2, '', ['ASS', 'PGS'], true], [1, 'srt', ['SRT'], false], [9, '', ['ASS', 'PGS', 'SRT', 'Z2', 'z10'], false]] as [$limit, $query, $values, $overLimit]) {
            $result = $service->fetchDistinctFilterValues('text', 'format', $limit, $query);
            self::assertTrue($result->isSuccess());
            self::assertSame(['values' => $values, 'over_limit' => $overLimit, 'limit' => $limit], $result->getValue());
        }
    }

    /** Translated suggestion failures preserve the repository Result. */
    public function testTranslatedSuggestionFailureAndMalformedValues(): void
    {
        $failed = Result::databaseFailure('distinct read refused');
        $repository = self::createStub(DistinctFilterValueRepository::class);
        $repository->method('fetchDistinctFilterValues')->willReturnOnConsecutiveCalls($failed, Result::successWithArray(['values' => false]));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $service = $this->makeService(self::createStub(MediaTableRepository::class), config: $config, distinctFilterValueRepository: $repository);
        self::assertSame($failed, $service->fetchDistinctFilterValues('text', 'format'));
        $result = $service->fetchDistinctFilterValues('text', 'format');
        self::assertTrue($result->isSuccess());
        self::assertSame(['values' => [], 'over_limit' => false, 'limit' => 100], $result->getValue());
    }

    /** A dialog's art header reads the title's row with the artwork route's address for each kind Sonarr may hold. */
    public function testTitleArtworkAddsEachKindsUrlToTheTitlesRow(): void
    {
        $details = self::createStub(MediaDetailRepository::class);
        $details->method('fetchTitleById')->willReturn(Result::successWithArray(['id' => 10, 'title' => 'Show', 'release_year' => 2026, 'servarr_title_id' => 5]));

        $service = $this->makeService(self::createStub(MediaTableRepository::class), mediaDetailRepository: $details);
        TitleArtworkUrlsFactory::seedMediaManager(TitleArtworkUrlsFactory::database(), 10, null);
        $result = $service->fetchTitleArtwork(10);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $row = $result->getValue();
        self::assertSame('Show', $row['title'] ?? null);
        self::assertSame(2026, $row['release_year'] ?? null);
        self::assertSame('/media/10/artwork?type=poster', $row['poster'] ?? null);
        self::assertSame('/media/10/artwork?type=fanart', $row['fanart'] ?? null);
        self::assertSame('/media/10/artwork?type=banner', $row['banner'] ?? null);
    }

    public function testTitleArtworkPassesARefusedReadOn(): void
    {
        $failure = Result::fileNotFoundFailure('No title 10.');
        $details = self::createStub(MediaDetailRepository::class);
        $details->method('fetchTitleById')->willReturn($failure);

        $result = $this->makeService(self::createStub(MediaTableRepository::class), mediaDetailRepository: $details)->fetchTitleArtwork(10);

        self::assertSame($failure, $result);
    }

    private function makeService(
        MediaTableRepository        $mediaTableRepository,
        ?FieldPopulationRepository  $fieldPopulationRepository = null,
        ?MediaTableContextResolver  $mediaTableContextResolver = null,
        ?LibraryRepository          $libraryRepository = null,
        ?MediaRowEnricher           $mediaRowEnricher = null,
        ?TaskCatalogRepository      $taskCatalogRepository = null,
        ?GeneralSearchRepository    $generalSearchRepository = null,
        ?FilterVocabularyProvider   $filterVocabularyProvider = null,
        ?Config                     $config = null,
        ?MediaManagerLookupRepository    $mediaManagerLookupRepository = null,
        ?MediaFilterRuleResolver    $mediaFilterRuleResolver = null,
        ?LoggerInterface            $logger = null,
        ?MediaDetailRepository      $mediaDetailRepository = null,
        ?DistinctFilterValueRepository $distinctFilterValueRepository = null,
        ?FixedNfoIds $nfoIds = null,
    ): MediaTableService {
        $logger ??= self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $libraries = $libraryRepository ?? self::createStub(LibraryRepository::class);
        $tableContext = $mediaTableContextResolver ?? self::createStub(MediaTableContextResolver::class);

        $visibility = $this->allServicesConnectedVisibility();
        if ($mediaFilterRuleResolver === null) {
            $mediaFilterRuleResolver = self::createStub(MediaFilterRuleResolver::class);
            $mediaFilterRuleResolver->method('resolveFilterRulesWithErrorsFromContext')
                ->willReturn(['rules' => [], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []]);
        }

        return new MediaTableService(
            $logger,
            $resultHandler,
            $mediaTableRepository,
            $mediaDetailRepository ?? self::createStub(MediaDetailRepository::class),
            self::createStub(FileHistoryRepository::class),
            self::createStub(FolderGrowthRepository::class),
            $distinctFilterValueRepository ?? self::createStub(DistinctFilterValueRepository::class),
            $libraries,
            $taskCatalogRepository ?? self::createStub(TaskCatalogRepository::class),
            $mediaManagerLookupRepository ?? self::createStub(MediaManagerLookupRepository::class),
            self::createStub(TitlePathResolver::class),
            $mediaFilterRuleResolver,
            $mediaRowEnricher ?? self::createStub(MediaRowEnricher::class),
            $tableContext,
            $filterVocabularyProvider ?? new FilterVocabularyProvider($libraries, $tableContext, $resultHandler, $visibility, self::createConfiguredStub(LibraryRegistry::class, ['hasMusicLibraries' => true])),
            $fieldPopulationRepository ?? self::createStub(FieldPopulationRepository::class),
            $generalSearchRepository ?? self::createStub(GeneralSearchRepository::class),
            new StyleEvaluatorFactory($visibility, self::createStub(ExtensionGroupService::class), self::createStub(\App\Library\Libraries\LibraryRepository::class)),
            // A bare mock reports every bool setting as false, so friendly mediainfo labels
            // are off unless a test opts in. These payload cases assert raw values.
            $config ?? self::createStub(Config::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Web\TitleArtworkUrlsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class), self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            $nfoIds ?? FixedNfoIds::none(),
            self::createStub(\App\Web\Services\FolderValues::class),
            self::createStub(\App\Web\Services\TitleCards::class),
            new \App\MetadataProvider\MetadataProviderGoneMatches(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            new \App\MetadataProvider\MetadataProviderDeclines(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
        );
    }

    /**
     * Group visibility over an install that can reach every provider, so these payload
     * tests keep seeing the full group list. The per-service hiding rule itself is
     * covered by MediaServerGroupVisibilityTest.
     */
    private function allServicesConnectedVisibility(): MediaServerGroupVisibility
    {
        return new MediaServerGroupVisibility(
            StubConnectionRegistry::allScanProviders()->providers(),
        );
    }

    public function testSearchSuggestionsPassesSelectedTypesAndMapsPersonFilter(): void
    {
        $searchRepository = $this->createMock(GeneralSearchRepository::class);
        $searchRepository->expects(self::once())
            ->method('search')
            ->with('nolan', ['movie', 'person'], self::greaterThan(0))
            ->willReturn(Result::successWithArray([
                'items' => [new GeneralSearchResult(
                    entityType: 'person',
                    entityId: 7,
                    mediaTitleId: null,
                    title: 'Christopher Nolan',
                    parentTitle: '',
                    artist: '',
                    titlePath: '',
                    releaseYear: null,
                    tvdbId: null,
                    tmdbId: null,
                    imdbId: null,
                    volumeNumber: null,
                    entryNumber: null,
                )],
                'has_more' => false,
                'stopped' => true,
                'close_search' => true,
            ], 'results'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            generalSearchRepository: $searchRepository,
        )->fetchSearchSuggestions(new Request(
            'GET',
            '/media/search',
            ['q' => 'nolan', 'types' => 'person,movie'],
        ));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $first = $items[0] ?? null;
        self::assertIsArray($first);
        self::assertSame('person', $first['entity_type']);
        self::assertSame([[
            'source' => 'people',
            'field' => 'person',
            'operator' => 'eq',
            'values' => ['Christopher Nolan'],
        ]], $first['filter_rules']);
        self::assertSame('', $first['poster']);
    }

    /** The second part asks for the files alone, and leaves out the ids the first part shows. */
    public function testFileSuggestionsPassTheShownFilesAndSayWhenTheSearchStopped(): void
    {
        $searchRepository = $this->createMock(GeneralSearchRepository::class);
        $searchRepository->expects(self::once())
            ->method('searchFiles')
            ->with('flux', ['movie', 'file'], self::greaterThan(0), [7, 9])
            ->willReturn(Result::successWithArray([
                'items' => [new GeneralSearchResult(
                    entityType: 'file',
                    entityId: 900,
                    mediaTitleId: 7,
                    title: 'x flux.mkv',
                    parentTitle: 'Heat',
                    artist: '',
                    titlePath: '/movies/Heat',
                    releaseYear: 1995,
                    tvdbId: null,
                    tmdbId: null,
                    imdbId: null,
                    volumeNumber: null,
                    entryNumber: null,
                    libraryFilePath: '/movies/Heat/x flux.mkv',
                    libraryFileId: 900,
                    titleKind: \App\Config\Model\MediaKind::Movie,
                )],
                'has_more' => true,
                'complete' => false,
            ], 'files'));

        $payload = $this->makeService(self::createStub(MediaTableRepository::class), generalSearchRepository: $searchRepository)
            ->fetchFileSuggestions(new Request('GET', '/media/search', ['q' => ' flux ', 'types' => 'file,movie', 'part' => 'files', 'shown' => '7,x,-2,9']))
            ->getValue();
        self::assertIsArray($payload);

        self::assertSame([true, true, 1], [$payload['stopped'], $payload['has_more'], $payload['shown_count']]);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $item = $items[0] ?? null;
        self::assertIsArray($item);
        self::assertSame(
            ['x flux.mkv', ['Heat (1995)'], '/movies/Heat/x flux.mkv', 900, 'movie', 'Heat'],
            [$item['display_title'], $item['display_meta'], $item['nav_path'], $item['nav_file_id'], $item['title_kind'], $item['title_name']],
        );
    }

    /** The close matches are asked for with the rows on screen, which they leave out. */
    public function testCloseSuggestionsPassTheShownRowsAndMapTheirItems(): void
    {
        $searchRepository = $this->createMock(GeneralSearchRepository::class);
        $searchRepository->expects(self::once())
            ->method('searchClose')
            ->with('frends', ['movie'], self::greaterThan(0), ['movie:7', 'person:3'])
            ->willReturn(Result::successWithArray(['items' => [new GeneralSearchResult('movie', 9, 9, 'Friends', '', '', '/movies/Friends', 1994, null, null, null, null, null)]], 'close'));

        $payload = $this->makeService(self::createStub(MediaTableRepository::class), generalSearchRepository: $searchRepository)
            ->fetchCloseSuggestions(new Request('GET', '/media/search', ['q' => ' frends ', 'types' => 'movie', 'part' => 'close', 'shown' => 'movie:7,person:3']))
            ->getValue();

        self::assertIsArray($payload);
        self::assertSame(['frends', 1], [$payload['query'], $payload['shown_count']]);
        self::assertIsArray($payload['items']);
        self::assertIsArray($payload['items'][0]);
        self::assertSame('Friends (1994)', $payload['items'][0]['display_title']);
    }

    public function testACloseSearchThatFailsIsAFailure(): void
    {
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('searchClose')->willReturn(Result::databaseFailure('broken'));

        self::assertTrue($this->makeService(self::createStub(MediaTableRepository::class), generalSearchRepository: $searchRepository)
            ->fetchCloseSuggestions(new Request('GET', '/media/search', ['q' => 'frends']))->isFailure());
    }

    /**
     * An episode reaches the dropdown as a *place to go*, not as a filter: `nav_path`
     * is its own file, so the click lands in the containing folder with the row
     * selected and the rest of the season still on screen. `filter_rules` staying empty
     * is half the contract. The partial reads a non-empty list as "this row filters
     * instead of navigating", so a stray rule here would silently restore the filtered
     * view this replaced.
     */
    public function testAnEpisodeSuggestionCarriesItsFileAsTheNavigationTarget(): void
    {
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('search')->willReturn(Result::successWithArray([
            'items' => [new GeneralSearchResult(
                entityType: 'episode',
                entityId: 700,
                mediaTitleId: 7,
                title: 'Pilot',
                parentTitle: 'Dark Series',
                artist: '',
                titlePath: '/series/Dark Series',
                releaseYear: 2006,
                tvdbId: null,
                tmdbId: null,
                imdbId: null,
                volumeNumber: 1,
                entryNumber: 1,
                libraryFilePath: '/series/Dark Series/Season 01/S01E01.mkv',
            )],
            'has_more' => false,
            'stopped' => false,
            'close_search' => false,
        ], 'results'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            generalSearchRepository: $searchRepository,
        )->fetchSearchSuggestions(new Request('GET', '/media/search', ['q' => 'pilot', 'types' => 'episode']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $first = $items[0] ?? null;
        self::assertIsArray($first);
        self::assertSame('/series/Dark Series/Season 01/S01E01.mkv', $first['nav_path']);
        self::assertSame('/series/Dark Series', $first['title_path'], 'The title scope stays available.');
        self::assertSame([], $first['filter_rules']);
        self::assertTrue($first['in_library']);
    }

    /** Two hits that read the same each carry where they are, and a hit like no other carries nothing. */
    public function testSuggestionsThatReadTheSameCarryTheirPlace(): void
    {
        $copy = static fn(int $id, string $title, string $path, string $library): GeneralSearchResult => new GeneralSearchResult(
            entityType: 'series',
            entityId: $id,
            mediaTitleId: $id,
            title: $title,
            parentTitle: '',
            artist: '',
            titlePath: $path,
            releaseYear: 2005,
            tvdbId: '73244',
            tmdbId: null,
            imdbId: null,
            volumeNumber: null,
            entryNumber: null,
            libraryName: $library,
        );
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('search')->willReturn(Result::successWithArray([
            'items' => [
                $copy(28426, 'The Office (US)', '/tv/FOREIGN/The Office (US) (2005) (Spanish) {tvdb-73244}', 'FOREIGN'),
                $copy(28427, 'The Office (US)', '/tv/TV-SHOW/The Office (US) (2005) {tvdb-73244}', 'TV-SHOW'),
                $copy(33305, 'The Office (AU)', '/tv/TV-SHOW/The Office (AU) (2005)', 'TV-SHOW'),
            ],
            'has_more' => false,
            'stopped' => false,
            'close_search' => false,
        ], 'results'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            generalSearchRepository: $searchRepository,
        )->fetchSearchSuggestions(new Request('GET', '/media/search', ['q' => 'the office', 'types' => 'series']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame(
            [
                ['label' => 'Library', 'value' => 'FOREIGN', 'path' => false],
                ['label' => 'Library', 'value' => 'TV-SHOW', 'path' => false],
                null,
            ],
            array_map(static fn(mixed $item): mixed => is_array($item) && array_key_exists('place', $item) ? $item['place'] : 'absent', $items),
        );
    }

    /** A hit with nothing behind it says so, and falls back to the title's folder. */
    public function testASuggestionWithNoFilesIsReportedAsNotInTheLibrary(): void
    {
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('search')->willReturn(Result::successWithArray([
            'items' => [new GeneralSearchResult(
                entityType: 'show',
                entityId: 6316,
                mediaTitleId: 6316,
                title: 'Friends',
                parentTitle: '',
                artist: '',
                titlePath: '/series/Friends (2002) {tvdb-99721}',
                releaseYear: 2002,
                tvdbId: '99721',
                tmdbId: null,
                imdbId: null,
                volumeNumber: null,
                entryNumber: null,
                inLibrary: false,
            )],
            'has_more' => false,
            'stopped' => false,
            'close_search' => false,
        ], 'results'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            generalSearchRepository: $searchRepository,
        )->fetchSearchSuggestions(new Request('GET', '/media/search', ['q' => 'friends', 'types' => 'show']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $first = $items[0] ?? null;
        self::assertIsArray($first);
        self::assertFalse($first['in_library']);
        self::assertSame('/series/Friends (2002) {tvdb-99721}', $first['nav_path']);
    }

    public function testSearchSuggestionOmitsPosterKnownAbsentAcrossAllSources(): void
    {
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('search')->willReturn(Result::successWithArray([
            'items' => [new GeneralSearchResult(
                entityType: 'movie',
                entityId: 7,
                mediaTitleId: 7,
                title: 'No Art',
                parentTitle: '',
                artist: '',
                titlePath: '/media/no-art',
                releaseYear: 2026,
                tvdbId: null,
                tmdbId: null,
                imdbId: null,
                volumeNumber: null,
                entryNumber: null,
            )],
            'has_more' => false,
            'stopped' => false,
            'close_search' => false,
        ], 'results'));
        $service = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: self::createStub(MediaRowEnricher::class),
            generalSearchRepository: $searchRepository,
        );
        // No Servarr source at all, and Plex reports no thumb.
        TitleArtworkUrlsFactory::seedMediaServer(TitleArtworkUrlsFactory::database(), 7, 0);
        $result = $service->fetchSearchSuggestions(new Request('GET', '/media/search', ['q' => 'art', 'types' => 'movie']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $item = $items[0] ?? null;
        self::assertIsArray($item);
        self::assertSame('', $item['poster']);
    }

    /**
     * A title linked only to Jellyfin or Emby has no Servarr or Plex source, so those two
     * read as absent. The media server row is the source the artwork proxy serves from,
     * and the suggestion keeps its poster while that row's flags allow one.
     */
    #[DataProvider('jellyfinFamilyServices')]
    public function testSearchSuggestionKeepsPosterForAJellyfinFamilyOnlyTitle(MediaServerService $service): void
    {
        $enricher = self::createStub(MediaRowEnricher::class);

        $item = $this->firstSuggestionForMediaServerOnlyTitle($service->value, ArtworkFlags::POSTER | ArtworkFlags::FANART, $enricher);

        self::assertSame('/media/7/artwork?type=poster', $item['poster']);
    }

    public function testSearchSuggestionOmitsPosterWhenTheJellyfinRowLacksOne(): void
    {
        $item = $this->firstSuggestionForMediaServerOnlyTitle('jellyfin', ArtworkFlags::FANART, self::createStub(MediaRowEnricher::class));

        self::assertSame('', $item['poster']);
    }

    /**
     * Runs the suggestions for one movie hit that has no Servarr or Plex source.
     *
     * @return array<mixed>
     */
    private function firstSuggestionForMediaServerOnlyTitle(string $server, int $flags, MediaRowEnricher $enricher): array
    {
        $searchRepository = self::createStub(GeneralSearchRepository::class);
        $searchRepository->method('search')->willReturn(Result::successWithArray([
            'items' => [new GeneralSearchResult(
                entityType: 'movie',
                entityId: 7,
                mediaTitleId: 7,
                title: 'Server Art',
                parentTitle: '',
                artist: '',
                titlePath: '/media/server-art',
                releaseYear: 2026,
                tvdbId: null,
                tmdbId: null,
                imdbId: null,
                volumeNumber: null,
                entryNumber: null,
            )],
            'has_more' => false,
            'stopped' => false,
            'close_search' => false,
        ], 'results'));

        $service = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            generalSearchRepository: $searchRepository,
        );
        TitleArtworkUrlsFactory::seedMediaServer(TitleArtworkUrlsFactory::database(), 7, $flags, $server);
        $result = $service->fetchSearchSuggestions(new Request('GET', '/media/search', ['q' => 'server', 'types' => 'movie']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        $items = $payload['items'] ?? null;
        self::assertIsArray($items);
        $item = $items[0] ?? null;
        self::assertIsArray($item);

        return $item;
    }

    // -------------------------------------------------------------------------
    // fetchDistinctFilterValues(). Lookup fields are rejected at the boundary
    // -------------------------------------------------------------------------

    public function testDistinctValuesRejectsNameMapFieldWithoutTouchingRepository(): void
    {
        $repo = $this->createMock(DistinctFilterValueRepository::class);
        $repo->expects(self::never())->method('fetchDistinctFilterValues');

        $service = $this->makeService(self::createStub(MediaTableRepository::class), distinctFilterValueRepository: $repo);

        $result = $service->fetchDistinctFilterValues('title', 'mediamanager_tags');

        self::assertTrue($result->isFailure());
    }

    public function testDistinctValuesRejectsIdMapLibraryField(): void
    {
        $repo = $this->createMock(DistinctFilterValueRepository::class);
        $repo->expects(self::never())->method('fetchDistinctFilterValues');

        $service = $this->makeService(self::createStub(MediaTableRepository::class), distinctFilterValueRepository: $repo);

        self::assertTrue($service->fetchDistinctFilterValues('file', 'library_id')->isFailure());
    }

    public function testDistinctValuesAllowsEnumTextArrayField(): void
    {
        // genres is a JSON text array served BY this endpoint. Must still be allowed through.
        $repo = $this->createMock(DistinctFilterValueRepository::class);
        $repo->expects(self::once())
            ->method('fetchDistinctFilterValues')
            ->willReturn(Result::successWithArray(['values' => ['Drama'], 'over_limit' => false, 'limit' => 100], 'ok'));

        $service = $this->makeService(self::createStub(MediaTableRepository::class), distinctFilterValueRepository: $repo);

        self::assertTrue($service->fetchDistinctFilterValues('title', 'genres')->isSuccess());
    }

    public function testFileDetailBuildsALinkForEveryMediaServerFromItsSatellitePayload(): void
    {
        // One `<service>_link` per MediaServerService case, each built from that
        // service's own `<service>_details`. The detail panel renders all of them.
        // The remote id stays a string: Jellyfin's item ids are hex GUIDs.
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray([
            'id' => 12,
            'file_path' => '/media/example/file.mkv',
            'title_path' => '/media/example',
            'media_title_id' => 8,
            'plex_details' => ['connection_id' => 4, 'remote_id' => '1477527'],
            'jellyfin_details' => ['connection_id' => 7, 'remote_id' => '0769d0280f1284aa2b709a34b4ab861f'],
            'emby_details' => ['connection_id' => null, 'remote_id' => ''],
        ], 'detail'));

        $enricher = $this->createMock(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->expects(self::exactly(count(MediaServerService::cases())))
            ->method('buildMediaServerLink')
            ->willReturnCallback(static function (MediaServerService $service, ?int $connectionId, string $remoteId): array {
                $seen = [
                    'plex' => [4, '1477527'],
                    'jellyfin' => [7, '0769d0280f1284aa2b709a34b4ab861f'],
                    'emby' => [null, ''],
                ];
                // A media server the payload has no details for is asked with nothing.
                self::assertSame($seen[$service->value] ?? [null, ''], [$connectionId, $remoteId]);

                return $remoteId === ''
                    ? ['label' => '', 'type' => '', 'url' => '', 'available' => false]
                    : ['label' => $service->label(), 'type' => $service->value, 'url' => 'http://' . $service->value . '/detail', 'available' => true];
            });

        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
        )->fetchDetail(12);

        self::assertTrue($result->isSuccess());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertIsArray($payload['plex_link']);
        self::assertSame('http://plex/detail', $payload['plex_link']['url']);
        self::assertIsArray($payload['jellyfin_link']);
        self::assertSame('http://jellyfin/detail', $payload['jellyfin_link']['url']);
        // A server the title is not indexed by still gets a key, marked unavailable.
        self::assertIsArray($payload['emby_link']);
        self::assertFalse($payload['emby_link']['available']);
    }

    /**
     * Each metadata provider's entry carries its page on the provider's site, and names the
     * source of its match: the title's media manager, else the connection type's label.
     */
    public function testFileDetailListsEachMetadataProviderWithItsPageAndMatchSource(): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray([
            'id' => 12,
            'file_path' => '/media/example/file.mkv',
            'title_path' => '/media/example',
            'media_title_id' => 8,
        ], 'detail'));
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([
            ['service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '78734', 'match_kind' => 'source_id', 'match_source' => 'servarr', 'id_conflict' => 1, 'genres_json' => '["Crime","Drama"]', 'episodes_at_number' => 3, 'episodes_at_another' => 2, 'episodes_to_review' => 1, 'summary' => 'A crime story.', 'tagline' => 'Pay up.', 'collection' => 'Debt Collection', 'asked_language' => 'en-US', 'asked_country' => 'US', 'own_key' => 1],
            ['service' => 'thetvdb', 'title_kind' => 'series', 'provider_id' => '125493', 'episodes_at_number' => 3, 'tvdb_id' => 125493, 'manager_tvdb_id' => 12549, 'match_kind' => 'source_id', 'match_source' => 'plex', 'id_conflict' => 0],
            ['service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '5', 'tmdb_id' => 5, 'manager_tmdb_id' => 5, 'match_kind' => 'source_id', 'match_source' => 'servarr', 'id_conflict' => 0],
            ['service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '7', 'tmdb_id' => 7, 'match_kind' => 'folder_id', 'match_source' => 'folder', 'id_conflict' => 1],
            ['service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '8', 'tmdb_id' => 8, 'match_kind' => 'source_id', 'match_source' => 'nfo', 'id_conflict' => 0],
        ], 'providers'));
        $repo->method('fetchMetadataProviderDetailItems')->willReturn(Result::successWithArray([], 'No Details.'));
        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'http://sonarr/series/amo', 'available' => true]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $payload = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
            nfoIds: FixedNfoIds::conflicting([
                new NfoIdConflict(ExternalIdScheme::Tmdb, '1', 'servarr', '2'),
                new NfoIdConflict(ExternalIdScheme::Tvdb, '3', 'plex', '4'),
                new NfoIdConflict(ExternalIdScheme::Imdb, 'tt5', 'servarr', 'tt6'),
                new NfoIdConflict(ExternalIdScheme::Tmdb, '8', 'folder', '7'),
                new NfoIdConflict(ExternalIdScheme::Imdb, 'tt8', 'folder', 'tt7'),
            ]),
        )->fetchDetail(12)->getValue();

        self::assertIsArray($payload);
        self::assertSame([
            'servarr' => 'The NFO file’s TMDB ID 1 is not used, because Sonarr names 2. The NFO file’s IMDb ID tt5 is not used, because Sonarr names tt6.',
            'plex'    => 'The NFO file’s TVDB ID 3 is not used, because Plex names 4.',
            'folder'  => $folder = 'The folder says TMDB ID 7, the NFO file 8. The folder says IMDb ID tt7, the NFO file tt8.',
        ], $payload['nfo_id_conflicts'] ?? null);
        $providers = $payload['metadata_providers'] ?? null;
        self::assertIsArray($providers);
        self::assertCount(5, $providers);
        foreach ([3, 4] as $i) {
            self::assertIsArray($providers[$i]);
            self::assertIsArray($providers[$i]['details'] ?? null);
            self::assertSame($folder, $providers[$i]['details']['id_conflict_note'] ?? null, 'A row on either id names both.');
        }
        self::assertIsArray($providers[1]);
        self::assertIsArray($providers[1]['details'] ?? null);
        self::assertSame('Sources disagree on the ID. Sonarr names 12549.', $providers[1]['details']['id_conflict_note'] ?? null, 'A row on another id than the manager\'s names the manager\'s.');
        self::assertIsArray($providers[2]);
        self::assertIsArray($providers[2]['details'] ?? null);
        self::assertSame('', $providers[2]['details']['id_conflict_note'] ?? null);
        self::assertIsArray($providers[0]);
        self::assertSame('TMDB', $providers[0]['label'] ?? null);
        self::assertSame('https://www.themoviedb.org/tv/78734', $providers[0]['url'] ?? null);
        $details = $providers[0]['details'] ?? null;
        self::assertIsArray($details);
        self::assertSame('Source ID', $details['match_method'] ?? null);
        self::assertSame('Sonarr', $details['match_source'] ?? null);
        self::assertTrue($details['id_conflict'] ?? null);
        self::assertSame('Sources disagree on the ID', $details['id_conflict_note'] ?? null);
        self::assertSame(['Crime', 'Drama'], $details['genres'] ?? null);
        self::assertSame(
            ['A crime story.', 'Pay up.', 'Debt Collection', 'en-US', 'US', true],
            [$details['summary'] ?? null, $details['tagline'] ?? null, $details['collection'] ?? null, $details['asked_language'] ?? null, $details['asked_country'] ?? null, $details['own_key'] ?? null],
        );
        self::assertNull($providers[1]['details']['episodes_at_number'] ?? null, 'An update left its files uncounted.');
        self::assertNull($providers[1]['details']['own_key'] ?? null, 'A row from before the key was recorded says neither.');
        self::assertSame([3, 2, 0, 1], [$details['episodes_at_number'] ?? null, $details['episodes_at_another'] ?? null, $details['episodes_without_match'] ?? null, $details['episodes_to_review'] ?? null]);
    }

    /**
     * A provider's source carries the facts it keeps for the media table, named as the table
     * names them, and its Details, with its links apart, and leaves out what its provider never
     * answers.
     */
    public function testAProvidersSourceCarriesItsFactsAndItsDetails(): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray(['id' => 12, 'file_path' => '/media/example/file.mkv', 'title_path' => '/media/example', 'media_title_id' => 8], 'detail'));
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([
            ['id' => 40, 'service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '9', 'match_kind' => 'search', 'id_conflict' => 0,
                'networks_json' => '["HBO","BBC One"]', 'vote_count' => 2535, 'wikidata_id' => 'Q123', 'season_count' => 4, 'series_kind' => 4,
                'in_production' => 0, 'last_air_date' => '2019-05-19', 'next_air_date' => '2026-12-05', 'next_season_number' => 5, 'next_episode_number' => 2,
                'production_countries_json' => '["US"]', 'homepage' => 'https://example.com/show', 'budget' => 63000000, 'slug' => 'not-tmdbs'],
            ['id' => 41, 'service' => 'thetvdb', 'title_kind' => 'series', 'provider_id' => '6', 'match_kind' => 'source_id', 'id_conflict' => 0,
                'default_order_kind' => 2, 'order_randomized' => 1, 'airs_days_json' => '["Monday","Friday"]', 'airs_time' => '21:00', 'vote_count' => 7],
        ], 'providers'));
        $repo->method('fetchMetadataProviderDetailItems')->willReturnCallback(static fn(int $row): Result => Result::successWithArray($row === 40
            ? ['keywords' => ['twist', 'insomnia'], 'other_names' => ['Le Club'], 'facebook' => ['https://facebook.com/show'], 'twitter' => ['javascript:alert(1)']]
            : [], 'details'));
        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $payload = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
        )->fetchDetail(12)->getValue();

        self::assertIsArray($payload);
        $providers = $payload['metadata_providers'] ?? null;
        self::assertIsArray($providers);
        self::assertIsArray($providers[0] ?? null);
        self::assertIsArray($providers[1] ?? null);
        $tmdb = $providers[0]['details'] ?? null;
        $tvdb = $providers[1]['details'] ?? null;
        self::assertIsArray($tmdb);
        self::assertIsArray($tvdb);
        self::assertSame([
            ['label' => 'Vote Count', 'value' => '2,535'],
            ['label' => 'Season Count', 'value' => '4'],
            ['label' => 'Series Type', 'value' => 'Miniseries'],
            ['label' => 'In Production', 'value' => 'No'],
            ['label' => 'Last Air Date', 'value' => '2019-05-19'],
            ['label' => 'Next Air Date', 'value' => '2026-12-05'],
            ['label' => 'Next Episode', 'value' => 'S05E02'],
            ['label' => 'Budget', 'value' => '63,000,000'],
        ], $tmdb['facts'] ?? null);
        self::assertSame([['label' => 'Wikidata ID', 'value' => 'Q123']], $tmdb['fact_ids'] ?? null, 'TMDB keeps no slug, so a stray one stays out');
        self::assertSame([['label' => 'Networks', 'values' => ['HBO', 'BBC One']], ['label' => 'Production Countries', 'values' => ['US']]], $tmdb['fact_lists'] ?? null);
        self::assertSame([['label' => 'Keywords', 'values' => ['twist', 'insomnia']], ['label' => 'Other Names', 'values' => ['Le Club']]], $tmdb['detail_lists'] ?? null);
        self::assertSame([['label' => 'Homepage', 'url' => 'https://example.com/show'], ['label' => 'Facebook', 'url' => 'https://facebook.com/show']], $tmdb['links'] ?? null, 'an address that is no web page is no link');
        self::assertSame([
            ['label' => 'Default Episode Order', 'value' => 'DVD Order'],
            ['label' => 'Episode Order Randomized', 'value' => 'Yes'],
            ['label' => 'Air Time', 'value' => '21:00'],
        ], $tvdb['facts'] ?? null, 'TheTVDB answers no vote count');
        self::assertSame([['label' => 'Air Days', 'values' => ['Monday', 'Friday']]], $tvdb['fact_lists'] ?? null);
        self::assertSame([], $tvdb['detail_lists'] ?? null);
    }

    /** A provider's block says when its match, or one a person confirmed, is on another id than the NFO file's. */
    public function testAProvidersBlockNamesTheNfoFilesOtherId(): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray(['id' => 12, 'file_path' => '/media/example/file.mkv', 'title_path' => '/media/example', 'media_title_id' => 8], 'detail'));
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([
            ['service' => 'themoviedb', 'title_kind' => 'series', 'provider_id' => '9', 'tmdb_id' => 9, 'match_kind' => 'user', 'id_conflict' => 0],
            ['service' => 'thetvdb', 'title_kind' => 'series', 'provider_id' => '6', 'tvdb_id' => 6, 'match_kind' => 'converted_id', 'match_source' => 'plex', 'id_conflict' => 1],
        ], 'providers'));
        $repo->method('fetchMetadataProviderDetailItems')->willReturn(Result::successWithArray([], 'No Details.'));
        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $payload = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
            nfoIds: FixedNfoIds::conflicting([
                new NfoIdConflict(ExternalIdScheme::Tmdb, '8', 'themoviedb', '9', true),
                new NfoIdConflict(ExternalIdScheme::Tvdb, '3', 'thetvdb', '6'),
            ]),
        )->fetchDetail(12)->getValue();

        self::assertIsArray($payload);
        $says = ['themoviedb' => 'You confirmed TMDB ID 9, the NFO file says 8.', 'thetvdb' => 'The match is TVDB ID 6, the NFO file says 3.'];
        self::assertSame($says, $payload['nfo_id_conflicts'] ?? null);
        $providers = $payload['metadata_providers'] ?? null;
        self::assertIsArray($providers);
        $notes = array_map(static fn(mixed $provider): mixed => is_array($provider) && is_array($provider['details'] ?? null) ? $provider['details']['id_conflict_note'] ?? null : null, $providers);
        self::assertSame([$says['themoviedb'], 'Sources disagree on the ID. ' . $says['thetvdb']], $notes);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function fileDetailKinds(): iterable
    {
        yield 'the path decides over the title' => ['music', 'series', 'album'];
        yield 'a path with no kind reads the title' => ['', 'movie', 'movie'];
        yield 'a trashed episode reads its series' => ['', 'series', 'series'];
        yield 'no path kind and no title is no kind' => ['', '', ''];
    }

    /** The badge's kind is the path's, and a file in a path with no kind takes its title's. */
    #[DataProvider('fileDetailKinds')]
    public function testFileDetailTakesItsKindFromThePathThenTheTitle(string $pathType, string $titleKind, string $expected): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray([
            'id' => 12,
            'file_path' => '/media/Trash/Sonarr/Show/S01E01.mkv',
            'title_path' => '/media/Trash/Sonarr/Show',
            'media_type' => 'episode',
            'kind' => $titleKind,
        ], 'detail'));
        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn($pathType);
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
        )->fetchDetail(12);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame($expected, $payload['kind']);
    }

    /** @return array<string, array{MediaServerService}> */
    public static function jellyfinFamilyServices(): array
    {
        return [
            'Jellyfin' => [MediaServerService::from('jellyfin')],
            'Emby' => [MediaServerService::from('emby')],
        ];
    }

    /**
     * A file with no title has no Sonarr or Radarr title either, so it shows no cover, and nothing builds
     * the media manager's own `/MediaCover/` address, which named no version, any more.
     */
    public function testFileDetailWithoutATitleShowsNoCoverAndBuildsNoMediaCoverAddress(): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray([
            'id' => 12,
            'file_path' => '/media/example/file.mkv',
            'title_path' => '/media/example',
            'media_title_id' => null,
            'servarr_title_id' => 5,
            'connection_id' => 3,
        ], 'detail'));

        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $result = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
        )->fetchDetail(12);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertSame(['', '', ''], [$payload['poster'] ?? null, $payload['banner'] ?? null, $payload['fanart'] ?? null]);
        self::assertFalse(method_exists(MediaRowEnricher::class, 'buildCoverUrl'), 'The enricher still builds the /MediaCover/ address.');
        // Tabularr's own /MediaCover/ address had a builder and a controller, and both are gone. Servarr's API
        // keeps a path of that name, which ServarrCoverClient still asks for.
        $left = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && in_array($file->getFilename(), ['CoverProxyUrlBuilder.php', 'MediaCoverController.php'], true)) {
                $left[] = $file->getFilename();
            }
        }
        self::assertSame([], $left, 'The builder or the controller of the /MediaCover/ address is still there.');
    }

    #[DataProvider('jellyfinFamilyServices')]
    public function testFileDetailKeepsArtworkForAJellyfinFamilyOnlyTitle(MediaServerService $service): void
    {
        $repo = self::createStub(MediaDetailRepository::class);
        $repo->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repo->method('fetchDetailByMediaFileId')->willReturn(Result::successWithArray([
            'id' => 12,
            'file_path' => '/media/example/file.mkv',
            'title_path' => '/media/example',
            'media_title_id' => 8,
        ], 'detail'));

        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('series');
        $enricher->method('buildMediaManagerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);
        $enricher->method('buildMediaServerLink')->willReturn(['label' => '', 'type' => '', 'url' => '', 'available' => false]);

        $taskCatalog = self::createStub(TaskCatalogRepository::class);
        $taskCatalog->method('listLaunchableTasks')->willReturn(Result::successWithArray([], 'tasks'));

        $detail = $this->makeService(
            self::createStub(MediaTableRepository::class),
            mediaRowEnricher: $enricher,
            taskCatalogRepository: $taskCatalog,
            mediaDetailRepository: $repo,
        );
        TitleArtworkUrlsFactory::seedMediaServer(TitleArtworkUrlsFactory::database(), 8, 7, $service->value);
        $result = $detail->fetchDetail(12);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertSame('/media/8/artwork?type=poster', $payload['poster'] ?? null);
        self::assertSame('/media/8/artwork?type=banner', $payload['banner'] ?? null);
        self::assertSame('/media/8/artwork?type=fanart', $payload['fanart'] ?? null);
    }

    // -------------------------------------------------------------------------
    // Field-population hints
    // -------------------------------------------------------------------------

    public function testFetchGroupFieldPopulationDelegatesToRepository(): void
    {
        $fieldRepo = $this->createMock(FieldPopulationRepository::class);
        $fieldRepo->expects(self::once())
            ->method('groupFieldPopulation')
            ->with('video')
            ->willReturn(Result::successWithArray(['video.format' => true], 'ok'));

        $service = $this->makeService(self::createStub(MediaTableRepository::class), $fieldRepo);

        $result = $service->fetchGroupFieldPopulation('video');
        self::assertTrue($result->isSuccess());
        self::assertSame(['video.format' => true], $result->getValue());
    }

    /**
     * THE FENCE. Field-population hints are decorative and lazily fetched, and no part
     * of rendering `/media` may ask for them.
     *
     * This is the third time the rule has had to be re-established. The page payload used
     * to embed a `groupPresence()` probe. 26 `EXISTS` subselects, "microseconds" when it
     * was written. The V52 media-server unification then turned twelve of them into full
     * scans of a 700k-row shared table without touching this file, and `/media` went to
     * 533 ms. The probe has been deleted; this test is what stops the next one.
     *
     * `never()->method(anything())` rather than a named method on purpose: the failure
     * mode is someone adding a NEW cheap-looking probe, which a name-specific expectation
     * would wave straight through.
     */
    public function testTheRenderPathAsksTheFieldPopulationRepositoryForNothing(): void
    {
        $fieldRepo = $this->createMock(FieldPopulationRepository::class);
        $fieldRepo->expects(self::never())->method(self::anything());

        $tableRepository = self::createStub(MediaTableRepository::class);
        $tableRepository->method('fetchRows')
            ->willReturn(Result::successWithArray(['rows' => [], 'total_rows' => 0], 'ok'));

        $service = $this->makeService(
            $tableRepository,
            $fieldRepo,
            $this->contextResolverReturningEmptyContext(),
            $this->libraryRepositoryReturningNoLibraries(),
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
        );

        // Both payload builders: the deferred shell and the full table render.
        self::assertTrue($service->fetchPageShell($this->makeState())->isSuccess());
        self::assertTrue($service->fetchRows($this->makeState())->isSuccess());
    }

    /** The payload must not carry the hint map either. The client no longer reads one. */
    public function testNeitherPayloadCarriesAFieldPopulationMap(): void
    {
        $tableRepository = self::createStub(MediaTableRepository::class);
        $tableRepository->method('fetchRows')
            ->willReturn(Result::successWithArray(['rows' => [], 'total_rows' => 0], 'ok'));

        $service = $this->makeService(
            $tableRepository,
            null,
            $this->contextResolverReturningEmptyContext(),
            $this->libraryRepositoryReturningNoLibraries(),
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
        );

        foreach (['shell' => $service->fetchPageShell($this->makeState()), 'rows' => $service->fetchRows($this->makeState())] as $label => $result) {
            self::assertTrue($result->isSuccess(), $label . ': ' . $result->getMessage());
            $payload = $result->getValue();
            self::assertIsArray($payload);
            self::assertArrayNotHasKey('group_presence', $payload, $label . ' payload must not carry a presence map');
        }
    }

    /**
     * The breakdown log line times the payload assembly, which builds the builder
     * catalogs once and hands the same array to both payload keys.
     */
    public function testFetchRowsTimesThePayloadAndSharesOneBuilderCatalog(): void
    {
        $tableRepository = self::createStub(MediaTableRepository::class);
        $tableRepository->method('fetchRows')
            ->willReturn(Result::successWithArray(['rows' => [], 'total_rows' => 0], 'ok'));
        $logger = new SpyLogger();

        $result = $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $this->contextResolverReturningEmptyContext(),
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
            logger: $logger,
        )->fetchRows($this->makeState());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertNotEmpty($payload['condition_labels']);
        self::assertArrayNotHasKey('filter_builder_catalog', $payload);
        self::assertArrayNotHasKey('style_builder_catalog', $payload);

        $breakdowns = array_values(array_filter(
            array_column($logger->entries, 'message'),
            static fn(string|array $message): bool => is_string($message) && str_starts_with($message, 'fetchRows breakdown '),
        ));
        self::assertCount(1, $breakdowns);
        self::assertMatchesRegularExpression('/ payload=\d+\.\d{2}ms\)$/', $breakdowns[0]);
    }

    /**
     * A stream reads the list in blocks and fills each block's columns, its task results and
     * styles included. A block's purged files are counted, and the list is closed at the end.
     */
    public function testAStreamHandsOverEveryListedRowInBlocks(): void
    {
        $rows = [];
        foreach ([1, 2, 4] as $id) {
            $rows[$id] = MediaTableRow::fromRow(['id' => $id, 'filename' => $id . '.mkv']);
        }
        $asked = [];
        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::never())->method('fetchRows');
        $tableRepository->expects(self::once())->method('closeRowList');
        $tableRepository->method('openRowList')->willReturn(Result::successWithInt(4));
        $tableRepository->method('rowListIds')->willReturnCallback(static function (int $after, int $limit) use (&$asked): Result {
            $asked[] = [$after, $limit];

            return Result::successWithArray(array_slice([1, 2, 3, 4], $after, $limit));
        });
        $tableRepository->method('fetchListedRows')->willReturnCallback(static fn(MediaQueryState $state, array $ids): Result => Result::successWithArray(array_values(array_filter($rows, static fn(MediaTableRow $row): bool => in_array($row->id, $ids, true)))));
        $enricher = $this->createMock(MediaRowEnricher::class);
        foreach (['resolveMediaManagerLookupColumns', 'resolveFileColumnLookups', 'resolveMultiTrackColumns', 'resolvePlexNotSentColumns', 'resolveEpisodeOrderColumn'] as $step) {
            $enricher->expects(self::exactly(2))->method($step)->willReturnArgument(0);
        }
        $evaluators = [];
        $enricher->method('resolveStyleMatchSets')->willReturnCallback(static function (array $rows, array $keys, ?StyleEvaluator $evaluator) use (&$evaluators): array {
            $evaluators[] = $evaluator;

            return $rows;
        });
        $enricher->expects(self::exactly(2))->method('decorateRowsWithTaskResults')->with(self::anything(), 77);
        $state = $this->makeState();
        $state->taskResultJobId = 77;
        $blocks = [];

        $result = $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $this->contextResolverReturningEmptyContext(),
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaRowEnricher: $enricher,
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
        )->streamRows($state, 2, static function (array $payload, int $total) use (&$blocks): bool {
            $listed = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
            $blocks[] = [$total, array_column($listed, 'id'), $payload['style_evaluator']];

            return true;
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue(), 'file 3 was purged');
        self::assertSame([[0, 2], [2, 2]], $asked);
        self::assertSame([[4, [1, 2]], [4, [4]]], array_map(static fn(array $block): array => [$block[0], $block[1]], $blocks));
        self::assertSame($evaluators, array_column($blocks, 2));
        self::assertNotSame($evaluators[0], $evaluators[1], 'one block\'s matches never pile onto another\'s');
    }

    /** A view with no rows still hands over one block, which heads the file. */
    public function testAStreamOfAnEmptyTableHandsOverOneEmptyBlock(): void
    {
        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::once())->method('closeRowList');
        $tableRepository->method('openRowList')->willReturn(Result::successWithInt(0));
        $tableRepository->method('rowListIds')->willReturn(Result::successWithArray([]));
        $tableRepository->method('fetchListedRows')->willReturn(Result::successWithArray([]));
        $blocks = [];

        $result = $this->streamingService($tableRepository)->streamRows($this->makeState(), 2, static function (array $payload, int $total) use (&$blocks): bool {
            $blocks[] = [$payload['rows'], $total];

            return true;
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[[], 0]], $blocks);
    }

    /** @return iterable<string, array{string, int}> */
    public static function brokenStreams(): iterable
    {
        yield 'the list cannot be read' => ['openRowList', 0];
        yield 'a block of ids cannot be read' => ['rowListIds', 0];
        yield 'a block of rows cannot be read' => ['fetchListedRows', 0];
        yield 'the list is gone' => ['', 0];
        yield 'the caller stops' => ['stop', 1];
    }

    /** However a stream ends early, it closes its list. */
    #[DataProvider('brokenStreams')]
    public function testAStreamThatEndsEarlyClosesItsList(string $broken, int $blocks): void
    {
        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::once())->method('closeRowList');
        $tableRepository->method('openRowList')->willReturn($broken === 'openRowList' ? Result::databaseFailure('database is locked') : Result::successWithInt(4));
        $tableRepository->method('rowListIds')->willReturn(match ($broken) {
            'rowListIds' => Result::databaseFailure('database is locked'),
            '' => Result::successWithArray([]),
            default => Result::successWithArray([1, 2]),
        });
        $tableRepository->method('fetchListedRows')->willReturn($broken === 'fetchListedRows' ? Result::databaseFailure('database is locked') : Result::successWithArray([]));
        $seen = 0;

        $result = $this->streamingService($tableRepository)->streamRows($this->makeState(), 2, static function () use (&$seen): bool {
            $seen++;

            return false;
        });

        self::assertSame($broken === 'stop', $result->isSuccess(), $result->getMessage());
        self::assertSame($blocks, $seen);
    }

    private function streamingService(MediaTableRepository $tableRepository): MediaTableService
    {
        $enricher = self::createStub(MediaRowEnricher::class);
        foreach (['resolveMediaManagerLookupColumns', 'resolveFileColumnLookups', 'resolveMultiTrackColumns', 'resolvePlexNotSentColumns', 'resolveEpisodeOrderColumn', 'resolveStyleMatchSets'] as $step) {
            $enricher->method($step)->willReturnArgument(0);
        }

        return $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $this->contextResolverReturningEmptyContext(),
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaRowEnricher: $enricher,
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
        );
    }

    public function testInvalidComparisonAbortsBeforeTheTableRepositoryIsQueried(): void
    {
        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::never())->method('fetchRows');

        $filterResolver = $this->createMock(MediaFilterRuleResolver::class);
        $filterResolver->expects(self::once())
            ->method('resolveFilterRulesWithErrorsFromContext')
            ->willReturn([
                'rules' => [],
                'errors' => ['Invalid field comparison: Select a comparison field.'],
                'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => [],
            ]);

        $result = $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $this->contextResolverReturningEmptyContext(),
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaFilterRuleResolver: $filterResolver,
        )->fetchRows($this->makeState());

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Filter could not be applied', $result->getMessage());
    }

    public function testPageShellUsesSharedFilterVocabularyProvider(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $libraries = $this->libraryRepositoryReturningNoLibraries();
        $lookupData = [
            'libraries' => [],
            'title_tags' => [['id' => 'stable-key', 'name' => 'Stable tag']],
            'mediamanager_tags' => [],
            'mediamanager_custom_formats' => [],
        ];
        $contextResolver = $this->contextResolverReturningEmptyContext($lookupData);
        $provider = new FilterVocabularyProvider($libraries, $contextResolver, $resultHandler, $this->allServicesConnectedVisibility(), self::createConfiguredStub(LibraryRegistry::class, ['hasMusicLibraries' => true]));
        $service = $this->makeService(
            self::createStub(MediaTableRepository::class),
            null,
            $contextResolver,
            $libraries,
            filterVocabularyProvider: $provider,
        );

        $result = $service->fetchPageShell($this->makeState());
        self::assertTrue($result->isSuccess());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame($provider->conditionLabels(), $payload['condition_labels']);
        self::assertSame($provider->lookupData(), $payload['filter_lookup_data']);
        self::assertSame('stable-key', $payload['filter_lookup_data']['title_tags'][0]['id']);
    }

    /**
     * The media type of a title is a fact about the library configuration, and the
     * service is where that configuration is read.
     *
     * The repository used to resolve this itself through an *optional* LibraryRegistry
     * constructor parameter. Which PHP-DI's reflection autowiring skips, so the real
     * container handed it null and the answer was permanently 'unknown'. Its unit tests
     * never noticed: they never passed a registry either. Asserting it here keeps the
     * resolution somewhere a container cannot silently disarm.
     */
    public function testATitleFetchedByPathTakesItsMediaTypeFromTheLibraryConfiguration(): void
    {
        $enricher = $this->createMock(MediaRowEnricher::class);
        $enricher->expects(self::atLeastOnce())->method('resolveMediaTypeFromPath')
            ->with('', '/media/music/Boards of Canada/Geogaddi')
            ->willReturn('music');

        $repository = self::createStub(MediaDetailRepository::class);
        $repository->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repository->method('fetchTitleByPath')->willReturn(Result::successWithArray([
            // What the repository really returns: the SQL placeholder.
            ['id' => 4, 'title_path' => '/media/music/Boards of Canada/Geogaddi', 'media_type' => 'unknown'],
        ], 'ok'));

        $result = $this->makeService(self::createStub(MediaTableRepository::class), mediaRowEnricher: $enricher, mediaDetailRepository: $repository)
            ->fetchTitleByPath('/media/music/Boards of Canada/Geogaddi');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $items = $result->getValue();
        self::assertIsArray($items);
        self::assertIsArray($items[0]);
        self::assertSame('music', $items[0]['media_type']);
    }

    /**
     * A path outside every configured library keeps the placeholder rather than being
     * assigned a type by elimination. 'unknown' is the honest answer there.
     */
    public function testAPathOutsideEveryLibraryKeepsTheUnknownMediaType(): void
    {
        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaTypeFromPath')->willReturn('');

        $repository = self::createStub(MediaDetailRepository::class);
        $repository->method('fetchMetadataProviderDetails')->willReturn(Result::successWithArray([], 'No metadata providers.'));
        $repository->method('fetchTitleByPath')->willReturn(Result::successWithArray([
            ['id' => 9, 'title_path' => '/somewhere/else', 'media_type' => 'unknown'],
        ], 'ok'));

        $result = $this->makeService(self::createStub(MediaTableRepository::class), mediaRowEnricher: $enricher, mediaDetailRepository: $repository)
            ->fetchTitleByPath('/somewhere/else');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $items = $result->getValue();
        self::assertIsArray($items);
        self::assertIsArray($items[0]);
        self::assertSame('unknown', $items[0]['media_type']);
    }

    private function makeState(): \App\Web\Models\MediaQueryState
    {
        $state = new \App\Web\Models\MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = '';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->mode = 'paged';
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        return $state;
    }

    /**
     * Every path that renders rows must run the JSON style match-set pass, not just the main
     * table fetch.
     *
     * The single-row path is the one that bites: it serves the Mercure `file.updated` swap,
     * so leaving it out means a damaged-file badge renders on page load and then VANISHES the
     * moment anything touches that file. A bug that only shows up in a live session and
     * looks like a styling glitch rather than a missing pipeline step. The folder paths feed
     * tree view, which renders the same cells.
     *
     * A named expectation is right here (unlike the field-population fence above): the pass
     * has one name, and the failure mode is it being dropped from a call site.
     */
    public function testEveryRowPathRunsTheJsonStyleMatchPass(): void
    {
        $row = MediaTableRow::fromRow(['id' => 7, 'filename' => 'movie.mkv']);

        $enricher = $this->createMock(MediaRowEnricher::class);
        $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
        $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
        $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
        $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
        $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
        // Four render paths: flat table, all-descendants, direct children, single row.
        $enricher->expects(self::exactly(4))
            ->method('resolveStyleMatchSets')
            ->willReturnArgument(0);

        $tableRepository = self::createStub(MediaTableRepository::class);
        $tableRepository->method('fetchRows')
            ->willReturn(Result::successWithArray(['rows' => [$row], 'total_rows' => 1], 'ok'));
        $tableRepository->method('fetchRowByMediaFileId')
            ->willReturn(Result::successWithObject($row, 'ok'));

        $service = $this->makeService(
            $tableRepository,
            null,
            $this->contextResolverReturningEmptyContext(),
            $this->libraryRepositoryReturningNoLibraries(),
            $enricher,
            mediaManagerLookupRepository: $this->servarrLookupReturningEmptyMaps(),
        );

        self::assertTrue($service->fetchRows($this->makeState())->isSuccess());
        self::assertTrue($service->fetchAllDescendants('/media/Movies', null, [], [], [], 'file.file_path', 'asc')->isSuccess());
        self::assertTrue($service->fetchDirectChildren('/media/Movies', null, [], [], [], 'created_at', 'desc')->isSuccess());
        self::assertTrue($service->fetchSingleRow(7, new Request('GET', '/ui/media/rows/7'))->isSuccess());
    }

    public function testSingleRowRebuildsComparisonColumnsAndTaskResultDecorations(): void
    {
        $row = MediaTableRow::fromRow(['id' => 7, 'filename' => 'movie.mkv']);
        $rules = [[
            'source' => 'general', 'field' => 'file_size', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_file_size'],
        ]];

        $contextResolver = $this->createMock(MediaTableContextResolver::class);
        $contextResolver->method('resolveTableContext')->willReturn(Result::successWithArray([
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [['key' => 'file.filename']],
        ], 'ok'));
        $contextResolver->expects(self::once())
            ->method('applyComparisonColumns')
            ->with(self::callback('is_array'), $rules, true)
            ->willReturn([
                'visible_column_keys' => ['file.filename', 'general.file_size', 'calc_volume.avg_file_size'],
                'visible_column_configs' => [
                    ['key' => 'file.filename'],
                    ['key' => 'general.file_size'],
                    ['key' => 'calc_volume.avg_file_size'],
                ],
            ]);

        $filterResolver = $this->createStub(MediaFilterRuleResolver::class);
        $filterResolver->method('resolveFilterRulesWithErrorsFromContext')
            ->willReturn(['rules' => $rules, 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []]);

        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::once())
            ->method('fetchRowByMediaFileId')
            ->with(7, ['file.filename', 'general.file_size', 'calc_volume.avg_file_size'], 42)
            ->willReturn(Result::successWithObject($row, 'ok'));

        $enricher = $this->createMock(MediaRowEnricher::class);
        $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
        $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
        $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
        $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
        $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
        $enricher->method('resolveStyleMatchSets')->willReturnArgument(0);
        $enricher->expects(self::once())->method('decorateRowsWithTaskResults')->with(self::callback('is_array'), 42);

        $result = $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $contextResolver,
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaRowEnricher: $enricher,
            mediaFilterRuleResolver: $filterResolver,
        )->fetchSingleRow(7, new Request('GET', '/ui/media/rows/7', [
            'task_result_job_id' => '42',
            'show_comparison_columns' => '1',
        ]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['file.filename', 'general.file_size', 'calc_volume.avg_file_size'],
            $result->getValue()['visible_column_keys'],
        );
    }

    /**
     * An Also Show mode on a results view holds rows outside the run. Their refresh reads the
     * row without the run's restriction, and the Result cell still reads the run.
     */
    public function testAWidenedResultsRowRefreshesWithoutTheRunsRestriction(): void
    {
        $row = MediaTableRow::fromRow(['id' => 7, 'filename' => 'movie.mkv']);

        $tableRepository = $this->createMock(MediaTableRepository::class);
        $tableRepository->expects(self::once())
            ->method('fetchRowByMediaFileId')
            ->with(7, [], null)
            ->willReturn(Result::successWithObject($row, 'ok'));

        $enricher = $this->createMock(MediaRowEnricher::class);
        $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
        $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
        $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
        $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
        $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
        $enricher->method('resolveStyleMatchSets')->willReturnArgument(0);
        $enricher->expects(self::once())->method('decorateRowsWithTaskResults')->with(self::callback('is_array'), 42);

        $result = $this->makeService(
            $tableRepository,
            mediaTableContextResolver: $this->contextResolverReturningEmptyContext(),
            libraryRepository: $this->libraryRepositoryReturningNoLibraries(),
            mediaRowEnricher: $enricher,
        )->fetchSingleRow(7, new Request('GET', '/ui/media/rows/7', [
            'task_result_job_id' => '42',
            'additional_files' => 'folder',
        ]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @param array<string, list<array<string, mixed>>> $lookupData */
    private function contextResolverReturningEmptyContext(array $lookupData = []): MediaTableContextResolver
    {
        $contextResolver = self::createStub(MediaTableContextResolver::class);
        $contextResolver->method('resolveTableContext')
            ->willReturn(Result::successWithArray([], 'ok'));
        $contextResolver->method('buildFilterLookupData')->willReturn($lookupData);
        return $contextResolver;
    }

    /**
     * A Servarr lookup that returns real (empty) Results. `fetchRows()` calls it before
     * it builds a payload, and a bare mock cannot auto-stub those methods. Result is
     * final, so PHPUnit has nothing to return.
     */
    private function servarrLookupReturningEmptyMaps(): MediaManagerLookupRepository
    {
        $servarr = self::createStub(MediaManagerLookupRepository::class);
        $servarr->method('loadTagMapsByType')->willReturn(Result::successWithArray([], 'ok'));
        $servarr->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([], 'ok'));
        return $servarr;
    }

    private function libraryRepositoryReturningNoLibraries(): LibraryRepository
    {
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listLibraries')
            ->willReturn(Result::successWithArray([], 'ok'));
        return $libraryRepository;
    }
}
