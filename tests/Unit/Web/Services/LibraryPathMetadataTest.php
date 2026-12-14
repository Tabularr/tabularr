<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\TitleArtworkResolver;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Repositories\MetadataChoiceTitleRepository;
use App\Web\Services\LibraryPathMetadata;
use App\Web\Services\LibraryPathMetadataFields;
use App\Web\Services\LibraryPathMetadataPlans;
use App\Web\Services\LibraryPathMetadataSaved;
use App\Web\Services\LibraryScanService;
use App\Web\Services\MetadataChoiceFields;
use App\Web\Services\MetadataChoiceOrders;
use App\Web\Services\MetadataChoiceRequests;
use App\Web\Services\OwedProviderFetches;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\ValueCatalogs\CountryCatalog;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Metadata fields of the path dialog over a real schema: what they show, what they say a save
 * changes, and what a save asks the providers.
 *
 * Under /anime, series 1 and 2 are held by TMDB and series 3 is not. Series 2 has a language of its own,
 * and Sonarr names series 1's order. Film 4 is under /movies, and series 5 under a library path inside
 * /anime.
 */
final class LibraryPathMetadataTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-24 12:00:00';

    /** @var list<array<mixed>> Each launched task. */
    private array $launched = [];

    /** @var list<string> The connected types. */
    private array $types = ['sonarr', 'radarr', 'lidarr', 'themoviedb'];

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('path_metadata_');
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->exec('CREATE TABLE runtime.metadataprovider_owed_fetches (connection_id INTEGER, media_title_id INTEGER, owed_at TEXT, credits INTEGER, failures INTEGER DEFAULT 0, next_try_at TEXT, PRIMARY KEY (connection_id, media_title_id))');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr'), (3, 'themoviedb', 'TMDB', 'themoviedb')");
        foreach ([1 => ['series', '/anime/One'], 2 => ['series', '/anime/Two'], 3 => ['series', '/anime/Three'], 4 => ['movie', '/movies/Film'], 5 => ['series', '/anime/Inside/Five']] as $id => [$kind, $path]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, 'T$id', '$path', '$kind', '" . self::NOW . "', '" . self::NOW . "')");
            if ($id !== 3) {
                $episodes = $kind === 'series' ? "'" . self::NOW . "'" : 'NULL';
                $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, asked_language, asked_country, episodes_asked_language, episodes_fetched_at, created_at, updated_at)
                    VALUES ($id, 3, 'themoviedb', '1$id', 'source_id', 'T$id', '" . self::NOW . "', 'en-US', 'US', 'en-US', $episodes, '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, chosen_at) VALUES (2, 'en-US', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, created_at, updated_at) VALUES (1, 1, 'sonarr', 'official', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeTemporaryDirectories();
    }

    public function testASeriesPathShowsItsFieldsAndTheDefaultEachOneHas(): void
    {
        $panel = $this->metadata()->panel(self::path(), self::path(language: 'ja-JP'))->getValue();

        self::assertSame(['first_source', 'episode_order', 'language', 'certification_country', 'original_title'], array_column($panel->fields, 'part'));
        self::assertSame(['Use Original Title', true, ['', 'yes', 'no']], [$panel->fields[4]['label'], $panel->fields[4]['segmented'], array_column($panel->fields[4]['options'], 'value')]);
        self::assertSame(['Use Default', 'Sonarr', 'TMDB'], array_column($panel->fields[0]['options'], 'label'));
        self::assertSame(['Use Default', 'Aired', 'DVD', 'Absolute'], array_column($panel->fields[1]['options'], 'label'));
        self::assertSame('Applies where neither Sonarr nor a media server names an order.', $panel->fields[1]['description']);
        self::assertSame(
            [
                'This path uses the default, which is Sonarr, from Metadata Priority.',
                'This path uses the default, which is Aired.',
                'The default is English (United States).',
                'This path uses the default, which is United States.',
                'This path uses the default, which is No.',
            ],
            array_map(strip_tags(...), array_column($panel->fields, 'line')),
        );
        self::assertFalse($panel->readsNfo);
    }

    public function testEachMediaTypeHasItsOwnFields(): void
    {
        $parts = fn(string $type): array => array_column($this->metadata()->panel(self::path(type: $type), self::path(type: $type))->getValue()->fields, 'part');

        self::assertSame(['first_source'], $parts('music'));
        self::assertSame(['first_source', 'language', 'certification_country', 'original_title'], $parts('movie'));
        self::assertSame(['first_source', 'episode_order', 'language', 'certification_country', 'original_title'], $parts('unknown'));
        self::assertFalse($this->metadata()->panel(self::path(type: 'music'), self::path(type: 'music'))->getValue()->readsNfo);
        self::assertNull($this->metadata()->panel(self::path(type: 'unknown'), self::path(type: 'unknown'))->getValue()->readsNfo);

        $this->types = ['sonarr'];
        self::assertSame(['first_source', 'original_title'], $parts('series'), 'With no provider the language and the country change nothing.');
        self::assertSame(['first_source', 'language', 'original_title'], array_column($this->metadata()->panel(self::path(), self::path(language: 'ja-JP'))->getValue()->fields, 'part'), 'A choice can be taken back.');
    }

    public function testTheRowSaysWhatThePathHas(): void
    {
        self::assertSame('Follows the defaults', $this->metadata()->summary(self::path()));
        self::assertSame(
            'First Source: TMDB, Episode Order: Absolute, Language: Japanese (Japan), Certification Country: Mexico, Use Original Title: No, and Reads NFO files',
            $this->metadata()->summary(self::path('themoviedb', 'absolute', 'ja-JP', 'MX', readNfo: true, original: false)),
        );
        self::assertSame('Reads NFO files', $this->metadata()->summary(self::path('themoviedb', 'absolute', 'ja-JP', 'MX', 'music', true)), 'What a path of music cannot have is not said.');
    }

    /**
     * Several paths show a field's value where they share it, and Differs by path where they do not. The
     * line under a differing field says that each path keeps its own until a value is chosen.
     */
    public function testSeveralPathsShowWhatTheyShareAndSayWhatDiffersByPath(): void
    {
        $panel = $this->metadata()->severalPanel([
            self::path('themoviedb', language: 'ja-JP', readNfo: true),
            self::path(language: 'ja-JP'),
        ], [])->getValue();

        self::assertSame(['first_source', 'episode_order', 'language', 'certification_country', 'original_title'], array_column($panel->fields, 'part'));
        self::assertSame(LibraryPathMetadataFields::DIFFERS, $panel->fields[0]['value']);
        self::assertSame(['Differs by Path', 'Use Default', 'Sonarr', 'TMDB'], array_column($panel->fields[0]['options'], 'label'));
        self::assertSame('Each selected path keeps its own first source until you choose one here.', strip_tags($panel->fields[0]['line']));
        self::assertSame('ja-JP', $panel->fields[2]['value'], 'A value every path shares is shown as it is.');
        self::assertNotContains(LibraryPathMetadataFields::DIFFERS, array_column($panel->fields[2]['options'], 'value'));
        self::assertSame('This source goes first for titles under the selected paths. The others fill what it leaves empty.', $panel->fields[0]['description']);
        self::assertTrue($panel->several);
        self::assertFalse($panel->readsNfo);
        self::assertSame('Differs by path: 1 of the 2 selected paths reads its NFO files. Checking or clearing the box sets every selected path the same.', $panel->nfoDiffers);
    }

    /** A value the person chose replaces Differs by path, in the field and in the row's summary. */
    public function testAChosenValueReplacesDiffersByPath(): void
    {
        $paths = [self::path('themoviedb'), self::path(readNfo: true)];
        $panel = $this->metadata()->severalPanel($paths, ['metadata_source' => 'servarr', 'read_nfo' => '1'])->getValue();

        self::assertSame('servarr', $panel->fields[0]['value']);
        self::assertNotContains(LibraryPathMetadataFields::DIFFERS, array_column($panel->fields[0]['options'], 'value'));
        self::assertTrue($panel->readsNfo);
        self::assertNull($panel->nfoDiffers);

        self::assertSame('Differs by path', $this->metadata()->severalSummary($paths, []));
        self::assertSame('First Source: Sonarr and Reads NFO files', $this->metadata()->severalSummary($paths, ['metadata_source' => 'servarr', 'read_nfo' => '1']));
    }

    /**
     * Paths of different media types show only the fields every one of them has, with the values every one
     * of them offers, and NFO Files only when each has a media type.
     */
    public function testPathsOfDifferentMediaTypesShowOnlyWhatEveryOneHas(): void
    {
        $panel = $this->metadata()->severalPanel([self::path(type: 'movie'), self::path(type: 'series')], [])->getValue();
        self::assertSame(['first_source', 'language', 'certification_country', 'original_title'], array_column($panel->fields, 'part'));
        self::assertSame(['Use Default', 'Radarr and Sonarr', 'TMDB'], array_column($panel->fields[0]['options'], 'label'), 'The media manager is named for each media type.');
        self::assertFalse($panel->readsNfo);

        $unknown = $this->metadata()->severalPanel([self::path(type: 'unknown'), self::path(type: 'series')], [])->getValue();
        self::assertNull($unknown->readsNfo, 'A path with no media type has no NFO files to read.');
    }

    /**
     * The dialog of several paths warns that titles change in the background only once a value is chosen
     * that changes a selected path, as the dialog of one path warns only once a field changes.
     */
    public function testSeveralPathsWarnOfTheBackgroundOnlyOnceAChosenValueChangesAPath(): void
    {
        $paths = [self::path('themoviedb', language: 'ja-JP'), self::path(language: 'ja-JP')];
        $warning = 'Titles under each changed path change in the background after the save, as they do when one path is saved.';

        self::assertSame([], $this->metadata()->severalPanel($paths, [])->getValue()->changes->warnings, 'Nothing is chosen when the dialog opens.');
        self::assertSame([], $this->metadata()->severalLines($paths, [])->getValue()->warnings);
        self::assertSame([], $this->metadata()->severalLines($paths, ['provider_language' => 'ja-JP'])->getValue()->warnings, 'A value every path already has changes none.');
        self::assertSame([], $this->metadata()->severalLines($paths, ['read_only' => '1'])->getValue()->warnings, 'Access is no metadata field.');
        self::assertSame([$warning], $this->metadata()->severalLines($paths, ['provider_language' => 'fr-FR'])->getValue()->warnings);
        self::assertSame([$warning], $this->metadata()->severalLines($paths, ['metadata_source' => 'themoviedb'])->getValue()->warnings, 'A value one path lacks changes that path.');
        self::assertSame([$warning], $this->metadata()->severalPanel($paths, ['episode_order' => 'absolute'])->getValue()->changes->warnings);
    }

    /** A title with a language of its own, one no provider holds, and one of a path inside are not asked. */
    public function testALanguageAsksOnlyForTheTitlesItChanges(): void
    {
        self::assertSame([
            '1 title asks TMDB again, about 2 requests and less than a minute.',
            '1 title has a language of its own and keeps it.',
            'Titles change as the answers arrive. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path(), self::path(language: 'ja-JP')));
        self::assertSame([], $this->said(self::path(language: 'ja-JP'), self::path(language: 'ja-JP')));
    }

    /** No provider is asked, because the sources' original titles are stored. */
    public function testUseOriginalTitleCountsTheTitlesThatHaveOne(): void
    {
        $this->exec("INSERT INTO media_title_details (media_title_id, original_title) VALUES (1, 'Ichi'), (2, '')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, use_original_title, chosen_at) VALUES (3, 0, '" . self::NOW . "')");

        self::assertSame([
            '2 titles are the ones they were released under.',
            'No source has an original title for 1 title, so it keeps its usual one.',
            '1 title has a choice of the original title of its own and keeps it.',
            'Titles change in the background after the save. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path(), self::path(original: true)));
        self::assertSame(1, count($this->said(self::path(), self::path(original: false))) - 1, 'A No says only what is kept and when titles follow.');
    }

    public function testAFirstSourceCountsTheTitlesItGoesFirstForAndThoseItHasNothingFor(): void
    {
        self::assertSame([
            '3 titles get TMDB as their first source.',
            'TMDB has nothing for 1 title, so it keeps its values until it does.',
            'Titles change in the background after the save. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path(), self::path('themoviedb')));
        self::assertSame([
            '3 titles follow Metadata Priority again.',
            'Titles change in the background after the save. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path('themoviedb'), self::path()));
    }

    /** Sonarr's order beats the path's, so its series keeps it and no provider is asked for it. */
    public function testAnEpisodeOrderMovesOnlyTheSeriesNothingElseNamesOneFor(): void
    {
        self::assertSame([
            '1 title asks TMDB again, about 2 requests and less than a minute.',
            '2 series are numbered in Absolute.',
            '1 series has an order from a person, Sonarr, a media server, or an NFO file and keeps it.',
            'Titles change as the answers arrive. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path(), self::path(order: 'absolute')));
        self::assertSame(['1 series has an order from a person, Sonarr, a media server, or an NFO file and keeps it.'], $this->said(self::path(), self::path(order: 'aired')), 'Aired is what the rest has.');
    }

    public function testASaveOwesTheDueTitlesAndQueuesThePassThatFetchesThem(): void
    {
        $plan = $this->metadata()->plan(self::path(), self::path('themoviedb', language: 'ja-JP'));
        self::assertNotNull($plan);
        $cache = new ArtworkCacheStore($this->config(), $this->logger);
        $cache->storeImage('v4_1_poster', new CoverImage('x', 'image/jpeg'));
        $cache->storeImage('v4_4_poster', new CoverImage('x', 'image/jpeg'));

        self::assertEquals(new LibraryPathMetadataSaved(['TMDB is asked again in the background.']), $this->metadata()->saved($plan));

        self::assertSame([['media_title_id' => 1, 'connection_id' => 3]], $this->rows('SELECT media_title_id, connection_id FROM "runtime"."metadataprovider_owed_fetches"'));
        self::assertSame([null, 'fetch-owed-themoviedb'], array_map(static fn(array $task): mixed => $task['scan_gates'] ?? null, $this->launched), 'The merge of every title, then the pass.');
        self::assertNull($cache->read('v4_1_poster'));
        self::assertNotNull($cache->read('v4_4_poster'));
    }

    public function testASaveThatChangesNothingQueuesNothing(): void
    {
        $plan = $this->metadata()->plan(self::path(order: 'aired'), self::path());
        self::assertNotNull($plan);

        self::assertEquals(new LibraryPathMetadataSaved(), $this->metadata()->saved($plan));
        self::assertSame([], $this->launched);
    }

    /** A source with nothing for the new media type stops counting, and no title gets it. */
    public function testAMediaTypeTheFirstSourceHasNothingForLeavesItOut(): void
    {
        self::assertSame([
            '3 titles follow Metadata Priority again.',
            'Titles change in the background after the save. Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        ], $this->said(self::path('themoviedb'), self::path('themoviedb', type: 'music')));
    }

    /** The save stands and owes its merge, so it says that the titles follow later. */
    public function testASaveWhoseTitlesCannotBeReadSaysSo(): void
    {
        self::assertEquals(new LibraryPathMetadataSaved(['The titles under the path could not be read, so they change after the next scan.'], true), $this->metadata()->saved(null));
        self::assertSame([], $this->launched);
    }

    public function testARefusedTaskIsSaid(): void
    {
        $plan = $this->metadata()->plan(self::path(), self::path(language: 'ja-JP'));
        self::assertNotNull($plan);

        self::assertEquals(new LibraryPathMetadataSaved([
            'The titles could not be merged now, so their values follow after the next scan.',
            'TMDB could not be asked again. Busy. The next Get Recent Changes from Metadata Providers asks it.',
        ], true), $this->metadata(Result::runtimeFailure('Busy.'))->saved($plan));
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM "runtime"."metadataprovider_owed_fetches"'), 'What is owed stays owed.');
    }

    public function testAValueThatNamesNothingIsRefused(): void
    {
        foreach ([['metadata_source' => 'nowhere'], ['episode_order' => 'sideways'], ['provider_language' => 'Klingon'], ['certification_country' => 'ZZ'], ['use_original_title' => 'maybe']] as $body) {
            self::assertTrue($this->metadata()->posted($body)->isInvalidArgumentFailure());
        }
        self::assertSame(['provider_language' => ''], $this->metadata()->posted(['provider_language' => ' ', 'path' => '/x'])->getValue(), 'A key that is not posted is absent.');
        $described = $this->metadata()->described(['path' => '/anime/', 'media_type' => 'series', 'metadata_source' => 'themoviedb', 'read_nfo' => '1'])->getValue();
        self::assertSame(['/anime', 'themoviedb', true, null], [$described->path, $described->metadataSource, $described->readNfo, $described->useOriginalTitle]);
        self::assertSame([null, true, false], array_map(fn(string $posted): mixed => $this->metadata()->posted(['use_original_title' => $posted])->getValue()['use_original_title'], ['', 'yes', 'no']));
        self::assertFalse($this->metadata()->described(['path' => '/anime', 'use_original_title' => 'no'])->getValue()->useOriginalTitle);
    }

    public function testTheStoredPathIsFoundByItsOwnFolderAlone(): void
    {
        self::assertSame('/anime', $this->metadata()->stored('/anime/')?->path);
        self::assertNull($this->metadata()->stored('/anime/One'));
        self::assertNull($this->metadata()->stored(''));
    }

    private static function path(string $source = '', string $order = '', string $language = '', string $country = '', string $type = 'series', bool $readNfo = false, ?bool $original = null): LibraryPath
    {
        return new LibraryPath('/anime', $type, 1, null, false, episodeOrder: $order, readNfo: $readNfo, metadataSource: $source, providerLanguage: $language, certificationCountry: $country, useOriginalTitle: $original);
    }

    /** @return list<string> */
    private function said(LibraryPath $before, LibraryPath $after): array
    {
        $changes = $this->metadata()->changes($before, $after);
        self::assertTrue($changes->isSuccess(), $changes->getMessage());

        return array_map(strip_tags(...), [...$changes->getValue()->lines, ...$changes->getValue()->warnings]);
    }

    /** @param Result<mixed>|null $launch What a launched task answers. */
    private function metadata(?Result $launch = null): LibraryPathMetadata
    {
        $libraries = FixedLibraryRegistry::withPaths([self::path(), new LibraryPath('/movies', 'movie', 1, null, false), new LibraryPath('/anime/Inside', 'series', 1, null, false)]);
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $payload) use ($launch): Result {
            $this->launched[] = $payload;

            return $launch ?? Result::successWithArray(['job_id' => 1]);
        });
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray(['/anime']));
        $affinity = self::createStub(LibraryAffinityRefresh::class);
        $affinity->method('recomputeIfPathsMoved')->willReturn(Result::success());
        $handler = new ResultHandler($this->logger);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $precedence = new MetadataSourcePrecedence($settings, $handler);
        $providers = new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]);
        $availability = new ProviderAvailability(StubConnectionRegistry::withTypes(...$this->types));
        $requests = new MetadataChoiceRequests($availability, $providers);
        $choices = new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory);
        $resolver = new MetadataChoiceResolver($choices, $this->config(), new LibraryPathChoices($libraries));
        $titleChoices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
        $chain = new EpisodeOrderChain($titleChoices, new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory), $libraries, $providers, new EpisodeOrderRepository($this->main, $this->logger, $this->factory));
        $locales = new ProviderLocaleCatalog(new LanguageCatalog(new LanguageUtils()), new CountryCatalog());
        $orders = new MetadataChoiceOrders(
            new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory)),
            $titleChoices,
            $chain,
            $precedence,
            $requests,
        );
        $rows = new MetadataChoiceTitleRepository($this->main, $this->factory, $this->logger);
        $registry = new TaskRegistry();

        return new LibraryPathMetadata(
            $libraries,
            new LibraryPathMetadataFields(
                new MetadataChoiceFields($this->config(), $precedence, $availability, $locales, $requests, $orders, $resolver, $handler),
                $requests,
                $precedence,
                $locales,
            ),
            new LibraryPathMetadataPlans($libraries, $choices, $rows, $resolver, $requests, $chain),
            $rows,
            $locales,
            new OwedProviderFetches(
                $availability,
                new ConnectionRepository($this->main, $this->factory, $this->logger, new MediaServerSweepRepository($this->main, $this->factory, $this->logger), new ConnectionDataClearRepository($this->main, $this->logger, $this->factory)),
                new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory),
                new LibraryScanService($repository, $affinity, $tasks, $handler, $this->logger, $registry),
            ),
            new CachedTitleArtwork($this->logger, (new \ReflectionClass(TitleArtworkResolver::class))->newInstanceWithoutConstructor(), new ArtworkCacheStore($this->config(), $this->logger)),
            new RebuildTitleMetadataTaskLauncher($tasks, $registry, self::createStub(MediaTitleOwedMergeRepository::class), self::createStub(ShownEpisodeRepository::class), self::createConfiguredStub(\App\Library\Statistics\FileAddedDatesOwed::class, ['anyOwed' => \App\Core\Models\Result::successWithBool(false), 'repay' => \App\Core\Models\Result::successWithInt(0)])),
            $handler,
        );
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'metadata.certification_country' ? 'US' : 'en-US');
        $config->method('getDataDir')->willReturn($this->root);
        $config->method('getDbDir')->willReturn($this->root);

        return $config;
    }
}
