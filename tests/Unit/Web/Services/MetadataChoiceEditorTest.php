<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Cache\CachePaths;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\TitleArtworkResolver;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\UntranslatedText;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\MetadataChoicesPanel;
use App\Web\Repositories\MetadataChoiceTitleRepository;
use App\Web\Services\EpisodeMatchingPlaces;
use App\Web\Services\EpisodeOrderChoices;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\LibraryScanService;
use App\Web\Services\MetadataChoiceEditor;
use App\Web\Services\MetadataChoiceFields;
use App\Web\Services\MetadataChoiceOrders;
use App\Web\Services\MetadataChoicePanels;
use App\Web\Services\MetadataChoicePlans;
use App\Web\Services\MetadataChoicePreview;
use App\Web\Services\MetadataChoiceRequests;
use App\Web\Services\MetadataChoiceSaved;
use App\Web\Services\OwedProviderFetches;
use App\Web\ValueCatalogs\CountryCatalog;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderEpisodes;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Metadata Choices dialog over a real schema: what it shows, what it says a save changes, and what
 * a save does.
 *
 * Series 1 has three episodes, two of which TMDB names, film 2 is held by Radarr and TMDB, film 3 by
 * Radarr alone, and album 4 by Lidarr.
 */
final class MetadataChoiceEditorTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-24 12:00:00';

    private FakeMetadataProviderTitles $tmdb;

    /** @var list<LibraryPath> */
    private array $paths = [];

    /** @var list<array{folders: mixed, gates: mixed}> Each launched scan. */
    private array $launched = [];

    private string $root = '';

    /** @var list<string> The connected types. */
    private array $types = ['sonarr', 'radarr', 'lidarr', 'themoviedb'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmdb = new FakeMetadataProviderTitles();
        $this->root = $this->createTemporaryDirectory('metadata_choices_');
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        \Tests\Support\OwedProviderFetchesView::create($this->db);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'radarr-2', 'Radarr', 'radarr'), (3, 'themoviedb', 'TMDB', 'themoviedb'), (5, 'lidarr-5', 'Lidarr', 'lidarr')");
        $this->title(1, 'series', 'Show', 2020, '/tv/Show', 1, 'sonarr', 'TV-14');
        $this->title(2, 'movie', 'Film', 2021, '/movies/Film', 2, 'radarr', 'PG-13');
        $this->title(3, 'movie', 'Alone', 2022, '/movies/Alone', 2, 'radarr', 'R');
        $this->title(4, 'album', 'Album', 2023, '/music/Album', 5, 'lidarr', '');
        $this->provider(1, '10', 'Show on TMDB', episodes: true);
        $this->provider(2, '20', 'Film on TMDB');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => true, 2 => true, 3 => false] as $number => $named) {
            $id = 100 + $number;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES ($id, 11, 1, $number, 'Sonarr $number', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) VALUES ($id, 1, 'sonarr', 'Sonarr $number', '" . self::NOW . "', '" . self::NOW . "')");
            if ($named) {
                $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, $number, 'e$number', 'TMDB $number', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
                $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES ($id, 'themoviedb', 'sure', 'e$number', 1, '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertTrue($this->merge()->mergeTitles([1, 2, 3, 4])->isSuccess());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeTemporaryDirectories();
    }

    public function testOneSeriesShowsItsFieldsAndWhereEachDefaultComesFrom(): void
    {
        $dialog = $this->editor(place: EpisodeMatchingPlace::of('', 'Show', 2020, '10', ''))->dialog([1]);
        self::assertTrue($dialog->isSuccess(), $dialog->getMessage());
        $shown = $dialog->getValue();

        self::assertSame('Show (2020)', $shown->caption);
        self::assertSame(['first_source', 'language', 'certification_country', 'original_title'], array_column($shown->fields, 'part'));
        self::assertSame(['Use Original Title', true, 'The title uses the default, which is No.'], [$shown->fields[3]['label'], $shown->fields[3]['segmented'], strip_tags($shown->fields[3]['line'])]);
        self::assertSame('The title uses the name it was released under in its own country, instead of the name in the chosen language.', $shown->fields[3]['description']);
        self::assertSame(['', 'servarr', 'themoviedb'], array_column($shown->fields[0]['options'], 'value'), 'Only the connected sources that hold series.');
        self::assertSame(['Use Default', 'Sonarr', 'TMDB'], array_column($shown->fields[0]['options'], 'label'));
        self::assertSame('The title uses the default, which is <span class="option-name">Sonarr</span>, from <span class="option-name">Metadata Priority</span>.', $shown->fields[0]['line'], 'The default stands out, so a person sees it without reading the sentence.');
        self::assertSame([], array_values(array_filter(array_column($shown->fields, 'line'), static fn(string $line): bool => preg_match('/[\x{2061}\x{2062}]/u', $line) === 1)), 'A line is markup, which holds a name in its span and never a mark character.');
        self::assertSame('The title uses the default, which is <span class="option-name">English (United States)</span>.', $shown->fields[1]['line'], 'Where a default comes from is said once, at the bottom of the dialog.');
        self::assertSame(['Nothing yet.'], $shown->changes->lines);
    }

    public function testAnAlbumHasAFirstSourceAloneAndAnUnknownTitleIsRefused(): void
    {
        $album = $this->editor()->dialog([4])->getValue();
        self::assertSame(['first_source'], array_column($album->fields, 'part'));
        self::assertSame(['Use Default', 'Lidarr', 'File Tags'], array_column($album->fields[0]['options'], 'label'));

        self::assertTrue($this->editor()->dialog([99])->isInvalidArgumentFailure());
        self::assertTrue($this->editor()->dialog(range(1, MetadataChoiceEditor::MAX_TITLES + 1))->isInvalidArgumentFailure());
    }

    public function testAFirstSourceSaysTheTitleTheEpisodeNamesAndWhatItLeaves(): void
    {
        self::assertSame([
            'The title becomes Show on TMDB. Now it is Show.',
            '2 episode titles come from TMDB in place of Sonarr.',
            "TMDB has no title for 1 episode, so Sonarr's stays.",
            NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use the new title from their next run.'),
        ], $this->said([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb'))));
        self::assertSame(['The title stays Alone.', 'TMDB has no match for it, so nothing changes until it has one.'], $this->said([3], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb'))));
        self::assertSame([], $this->tmdb->fetched, 'A first source is said from what is stored.');
    }

    public function testALanguageAsksTheProviderForOneTitleAndCountsTheRequestsASaveMakes(): void
    {
        $this->tmdb->inLanguage['movie:20:es-MX'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'El faro', 'en', 2021, original: 'The Lighthouse');
        $patch = new MetadataChoicePatch([MetadataChoicePart::Language], null, 'es-MX');

        self::assertSame([
            'The title becomes El faro. Now it is Film.',
            'Saving asks TMDB for the movie again, 1 request.',
            NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use the new title from their next run.'),
        ], $this->said([2], $patch));
        self::assertSame(['movie:20'], $this->tmdb->fetched);

        $this->tmdb->failures['series:10'] = MetadataProviderFailure::Unreachable;
        self::assertSame([
            'TMDB did not answer, so the title is known after the save. Now it is Show.',
            'The episode titles and summaries are known after the save.',
            'Saving asks TMDB for the series again, 2 requests.',
            NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use the new title from their next run.'),
        ], $this->said([1], $patch));
        self::assertSame(
            ['The title stays Alone.', 'No metadata provider has a match for it, so the language and the country change nothing until one has.'],
            $this->said([3], $patch),
        );
    }

    public function testACountrySaysTheCertificationIsKnownAfterTheSave(): void
    {
        self::assertSame([
            'The title stays Film.',
            'The certification is known after the save. Now it is PG-13, from Radarr.',
            'Saving asks TMDB for the movie again, 1 request.',
        ], $this->said([2], new MetadataChoicePatch([MetadataChoicePart::CertificationCountry], null, null, 'MX')));
    }

    public function testASelectionOpensAtNoChangeAndCountsWhatATouchedFieldReaches(): void
    {
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (2, 'themoviedb', '" . self::NOW . "')");
        $shown = $this->editor()->dialog([1, 2, 3, 4])->getValue();

        self::assertSame('4 titles', $shown->caption);
        self::assertSame(['keep', 'keep', 'keep', 'keep'], array_column($shown->fields, 'value'));
        self::assertSame([false, '4 titles use the default.'], [$shown->fields[3]['segmented'], $shown->fields[3]['line']]);
        self::assertSame('3 titles use the default and 1 uses TMDB.', $shown->fields[0]['line']);
        self::assertSame(['Nothing yet. A field left at No Change stays as each title has it.'], array_map(strip_tags(...), $shown->changes->lines));

        $patch = new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::Language], MetadataSource::from('themoviedb'), 'ja');
        $changes = $this->editor()->changes([1, 2, 3, 4], $patch)->getValue();
        self::assertSame(['2 titles ask TMDB again, about 3 requests and less than a minute.', '3 titles get TMDB as their first source.'], array_map(strip_tags(...), $changes->lines));
        self::assertSame(['TMDB has nothing for 1 title, so it keeps its values until it does.', NameMark::fromStars('The titles are known after the save. *Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use them from their next run.')], $changes->warnings);
        self::assertSame('Changes 2 titles. 1 already has it. 1 cannot take it.', $changes->fieldLines['first_source']);
        self::assertSame('Changes 3 titles. 1 cannot take it.', $changes->fieldLines['language']);
        self::assertSame([], $this->tmdb->fetched, 'A selection asks no provider before the save.');
    }

    /** NFO Files holds the titles a file speaks for, so only the others are named as left as they are. */
    public function testASelectionCountsTheTitlesNoNfoFileSpeaksFor(): void
    {
        $titles = array_map(RowCast::int(...), array_column($this->rows("SELECT id FROM media_titles WHERE kind = 'series' OR kind = 'movie' ORDER BY id LIMIT 2"), 'id'));
        self::assertCount(2, $titles);
        foreach ($titles as $index => $titleId) {
            $file = 70 + $index;
            $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES ({$file}, '/x/{$file}.nfo', 'movie', {$titleId}, 1, 1, 'n', 'n')");
            $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES ({$file}, {$titleId}, " . ($index === 0 ? 1 : 0) . ", 'n', 'n')");
        }

        $held = new MetadataChoiceTitleRepository($this->main, $this->factory, $this->logger)->countHeldBy(MetadataSource::from(MetadataSource::NFO), $titles);

        self::assertTrue($held->isSuccess());
        self::assertSame(1, $held->getValue());
        self::assertSame('No NFO file speaks for 1 title, so it keeps its values until one does.', MetadataChoicePreview::lacking(MetadataSource::from(MetadataSource::NFO), 1));
    }

    public function testASaveMergesAtOnceForgetsTheImagesAndAsksNobodyForAFirstSource(): void
    {
        $images = new ArtworkCacheStore($this->config(), $this->logger);
        $poster = new CoverImage('x', 'image/jpeg');
        foreach (['v4_1_poster', 'provider_1_poster', 'provider_1_s1_poster', 'v4_11_poster', 'v4_2_poster'] as $key) {
            $images->storeImage($key, $poster);
        }

        $saved = $this->save([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb')));

        self::assertSame([[1], true, 'Metadata choices saved.', false], [$saved->titleIds, $saved->artwork, $saved->message, $saved->warns]);
        self::assertSame([], $this->launched);
        self::assertSame([['title' => 'Show on TMDB', 'first_source' => 'themoviedb', 'metadata_choices_json' => '["first_source"]']], $this->rows('SELECT t.title, d.first_source, d.metadata_choices_json FROM media_titles t JOIN media_title_details d ON d.media_title_id = t.id WHERE t.id = 1'));
        self::assertSame(['TMDB 1', 'TMDB 2', 'Sonarr 3'], array_column($this->rows('SELECT name FROM media_entries ORDER BY id'), 'name'));
        $left = array_map(basename(...), glob(CachePaths::file(CachePaths::directory($this->root, $this->root, 'artwork'), '*.cache')) ?: []);
        sort($left);
        self::assertSame(['v4_11_poster.cache', 'v4_2_poster.cache'], $left);

        self::assertSame([], $this->save([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb')))->titleIds, 'The same choice changes nothing.');
        $this->save([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource]));
        self::assertSame([], $this->rows('SELECT 1 FROM media_title_metadata_choices'), 'A default leaves no row.');
        self::assertSame([['title' => 'Show']], $this->rows('SELECT title FROM media_titles WHERE id = 1'));
    }

    public function testASaveAsksEachProviderThatWasAskedOtherwise(): void
    {
        $saved = $this->save([1, 2, 3], new MetadataChoicePatch([MetadataChoicePart::Language], null, 'es-MX'));

        self::assertSame([['folders' => ['/lib'], 'gates' => 'fetch-owed-themoviedb']], $this->launched, 'The pass fetches what is owed, and TMDB holds nothing of the third.');
        self::assertSame([['connection_id' => 3, 'media_title_id' => 1], ['connection_id' => 3, 'media_title_id' => 2]], $this->rows('SELECT connection_id, media_title_id FROM owed_provider_fetches ORDER BY 2'), 'What is asked is owed until it is answered.');
        self::assertSame('Metadata choices of 3 titles saved. TMDB is asked again in the background.', $saved->message);
        self::assertFalse($saved->artwork, 'A language moves no first source.');
    }

    public function testARefusedScanIsSaidAndTheChoiceStays(): void
    {
        $saved = $this->save([2], new MetadataChoicePatch([MetadataChoicePart::CertificationCountry], null, null, 'MX'), Result::invalidArgumentFailure('No.'));

        self::assertTrue($saved->warns);
        self::assertStringContainsString('TMDB could not be asked again.', $saved->message);
        self::assertSame([['certification_country' => 'MX']], $this->rows('SELECT certification_country FROM media_title_metadata_choices'));
        self::assertSame([['media_title_id' => 2]], $this->rows('SELECT media_title_id FROM owed_provider_fetches'), 'The next pass of any kind asks for it.');
    }

    /** A row from before the app recorded what it was asked in is due, and only a change of what is asked fetches it. */
    public function testASaveOfAnotherFieldAsksForNoTitleThatIsDueAnyway(): void
    {
        $this->exec('UPDATE metadataprovider_titles SET asked_language = NULL, asked_country = NULL, episodes_asked_language = NULL');
        $first = new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb'));

        self::assertStringNotContainsString('Saving asks', implode(' ', $this->said([2], $first)));
        $this->save([1, 2], $first);
        $this->save([2], new MetadataChoicePatch([MetadataChoicePart::OriginalTitle], useOriginalTitle: true));
        self::assertSame([], $this->launched);
        $this->save([2], new MetadataChoicePatch([MetadataChoicePart::Language], null, 'ja'));
        self::assertSame([['media_title_id' => 2]], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    /** With no language of its own the title is Radarr's again, whatever the provider calls it. */
    public function testALanguageTakenBackKeepsTheTitleOfASourceAheadOfTheProvider(): void
    {
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, chosen_at) VALUES (2, 'es-MX', '" . self::NOW . "')");
        $this->exec("UPDATE metadataprovider_titles SET title = 'El faro', asked_language = 'es-MX' WHERE media_title_id = 2");
        self::assertTrue($this->merge()->mergeTitles([2])->isSuccess());
        $this->tmdb->inLanguage['movie:20:en-US'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'The Lighthouse', 'en', 2021);

        self::assertSame([
            'The title becomes Film. Now it is El faro.',
            'Saving asks TMDB for the movie again, 1 request.',
            NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use the new title from their next run.'),
        ], $this->said([2], new MetadataChoicePatch([MetadataChoicePart::Language])));
        self::assertSame([], $this->tmdb->fetched);
    }

    /** Neither the original name nor a name in another language takes the place of Radarr's. */
    public function testATitleNoProviderHasInTheLanguageKeepsItsName(): void
    {
        $this->tmdb->inLanguage['movie:20:fr-CA'] = $this->tmdb->inLanguage['movie:20:ja'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'Le Phare', 'fr', 2021, original: 'Le Phare');

        self::assertSame(['The title stays Film.', 'Saving asks TMDB for the movie again, 1 request.'], $this->said([2], new MetadataChoicePatch([MetadataChoicePart::Language], null, 'ja')));
        self::assertSame('The title becomes Le Phare. Now it is Film.', $this->said([2], new MetadataChoicePatch([MetadataChoicePart::Language], null, 'fr-CA'))[0] ?? '');
    }

    /** A series whose files do not fit Aired is asked for each of its orders with its episodes. */
    public function testTheRequestsOfASeriesThatDoesNotFitCountItsOrders(): void
    {
        $this->offerOrders(1);
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0, 'episodes_at_number' => 1, 'episodes_at_another' => 0, 'episodes_without_match' => 2], 'media_title_id = 1'));

        self::assertContains('Saving asks TMDB for the series again, 5 requests.', $this->said([1], new MetadataChoicePatch([MetadataChoicePart::CertificationCountry], null, null, 'MX')));
    }

    /** The choices are stored by then, so the titles are merged and the save says what it could not do. */
    public function testAnOrderThatCannotBeSavedIsSaidAndTheRestIsDone(): void
    {
        $this->offerOrders(1);
        $this->exec("CREATE TRIGGER refuse_orders BEFORE INSERT ON metadataprovider_title_choices BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $saved = $this->save([1, 3], new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute'));

        self::assertSame([true, 'Metadata choices saved. The episode order of 1 series could not be saved.'], [$saved->warns, $saved->message]);
        self::assertSame([['title' => 'Show on TMDB']], $this->rows('SELECT title FROM media_titles WHERE id = 1'), 'The first source it set is merged.');
        self::assertSame([], $this->launched);
    }

    public function testASelectionsOrderComesFromTheFirstSourceSavedWithIt(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'thetvdb', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at) VALUES (1, 4, 'thetvdb', '90', 'source_id', 'Show', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->types[] = 'thetvdb';
        $this->offerOrders(1);
        $this->offerOrders(1, 4, 'thetvdb');
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");

        $this->save([1, 2], new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder], MetadataSource::from('thetvdb'), null, null, 'absolute'));

        self::assertSame(['thetvdb'], array_column($this->chosenOrders(), 'service'));
    }

    public function testThePanelSaysWhatWasChosenAndWhatTheFirstSourceLeavesEmpty(): void
    {
        self::assertNull($this->panel(2, MediaKind::Movie));

        $this->save([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::Language], MetadataSource::from('themoviedb'), 'es-MX'));
        $panel = $this->panel(1, MediaKind::Series);
        self::assertNotNull($panel);
        self::assertSame('First Source: TMDB, Language: Spanish (Mexico)', $panel->chosen);
        self::assertTrue($panel->holds);
        self::assertSame("TMDB is this title's first source. It has no studio or certification, so those come from Sonarr.", $panel->firstText());

        $this->save([3], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('themoviedb')));
        $panel = $this->panel(3, MediaKind::Movie);
        self::assertNotNull($panel);
        self::assertFalse($panel->holds);
        self::assertSame("TMDB is this title's first source and has no match for it, so Radarr's values show.", $panel->emptyText());
    }

    /**
     * One series' order is changed only on its card on Episode Matching, so its Episode Order is no
     * field: it shows the order Tabularr numbers the series by, with where that came from, beside
     * Open in Episode Matching, and a series no view lists says why in the button's place.
     */
    public function testOneSeriesShowsItsOrderBesideOpenInEpisodeMatching(): void
    {
        $this->offerOrders(1);
        $field = $this->editor()->dialog([1])->getValue()->fields[1];

        self::assertSame('episode_order', $field['part']);
        self::assertSame([], $field['options'], 'One series offers no order to choose.');
        self::assertSame('', $field['line']);
        $shown = $field['shown'] ?? null;
        self::assertNotNull($shown);
        self::assertSame('TMDB Aired', $shown['name']);
        self::assertMatchesRegularExpression('~^(matches [A-Za-z ]+)?$~', $shown['from']);
        self::assertSame(['/metadata-matches/episodes?view=orders&group=needs&q=tmdb-10', ''], [$shown['url'], $shown['why']]);
        self::assertStringStartsWith(NameMark::fromStars('Opens Episode: No Match (No Perfect Match) on the *Metadata Matches* page, with this series found by its TMDB ID'), $shown['tooltip']);

        // OWNER-ORDER-TAG-FROM-SONARR: Sonarr's series type names only the kind of order its files are in.
        $this->exec("UPDATE mediamanager_titles SET episode_order = 'official' WHERE media_title_id = 1");
        $sonarr = $this->editor()->dialog([1])->getValue()->fields[1]['shown'] ?? [];
        self::assertSame(['TMDB Aired', 'matches Sonarr'], [$sonarr['name'] ?? null, $sonarr['from'] ?? null]);
        self::assertNotContains('episode_order', array_column($this->editor()->dialog([2])->getValue()->fields, 'part'), 'A movie has no episodes.');
        $lines = $this->editor()->changes([1], new MetadataChoicePatch([MetadataChoicePart::CertificationCountry], null, null, 'MX'))->getValue()->fieldLines;
        self::assertArrayHasKey('certification_country', $lines);
        self::assertArrayNotHasKey('episode_order', $lines, 'The shown order has no line to draw again.');

        $unlisted = $this->editor(place: EpisodeMatchingPlace::of('uncounted', 'Show', 2020, '10', ''))->dialog([1])->getValue()->fields[1]['shown'] ?? [];
        self::assertSame(['', EpisodeMatchingPlace::NOT_LISTED], [$unlisted['url'] ?? null, $unlisted['why'] ?? null]);
    }

    /**
     * The button that opens a series' card depends on Episode Matching listing the series and on
     * nothing else, so one series that a view lists shows its Episode Order row with Open in
     * Episode Matching although no provider Tabularr can use offers an order of it, and one that no
     * view lists and no provider holds keeps the dialog it had.
     */
    public function testOneSeriesThatAViewListsOpensItsCardThoughNoProviderOffersAnOrder(): void
    {
        $fields = $this->editor()->dialog([1])->getValue()->fields;

        self::assertSame(['first_source', 'episode_order', 'language', 'certification_country', 'original_title'], array_column($fields, 'part'));
        $shown = $fields[1]['shown'] ?? [];
        self::assertSame(['', '/metadata-matches/episodes?view=orders&group=needs&q=tmdb-10', ''], [$shown['name'] ?? null, $shown['url'] ?? null, $shown['why'] ?? null]);

        $unlisted = $this->editor(place: EpisodeMatchingPlace::of('', 'Show', 2020, '10', ''))->dialog([1])->getValue()->fields;
        self::assertSame(['first_source', 'language', 'certification_country', 'original_title'], array_column($unlisted, 'part'));
        self::assertNotContains('episode_order', array_column($this->editor()->dialog([2])->getValue()->fields, 'part'), 'A movie has no episodes.');
    }

    public function testASavedOrderPutsItsProviderFirstAndFetchesTheSeriesAgain(): void
    {
        $this->offerOrders(1);
        $saved = $this->save([1, 3], new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute'));

        self::assertTrue($saved->artwork);
        self::assertSame([['media_title_id' => 1, 'service' => 'themoviedb', 'episode_order_group' => 'a1']], $this->chosenOrders());
        self::assertSame([['first_source' => 'themoviedb']], $this->rows('SELECT first_source FROM media_title_metadata_choices'));
        self::assertSame([['folders' => ['/lib'], 'gates' => 'fetch-owed-themoviedb']], $this->launched);
        self::assertSame('First Source: TMDB, Episode Order: TMDB Absolute', $this->panel(1, MediaKind::Series)?->chosen);
        $field = $this->editor()->dialog([1])->getValue()->fields[1];
        self::assertSame(['TMDB Absolute', 'your choice'], [($field['shown'] ?? [])['name'] ?? null, ($field['shown'] ?? [])['from'] ?? null]);
        self::assertSame('themoviedb|absolute:a1', $field['value'], 'The chosen order is the value Set in Tabularr reads for its Undo.');

        $this->launched = [];
        $same = new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute');
        self::assertSame([1], $this->save([1, 3], $same)->titleIds, 'The first source goes back, and the order stays.');
        self::assertCount(1, $this->chosenOrders());
        self::assertSame([], $this->launched);
        self::assertSame('Episode Order: TMDB Absolute', $this->panel(1, MediaKind::Series)?->chosen, 'An order alone is named too.');

        $this->save([1, 3], new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder]));
        self::assertSame([], $this->chosenOrders());
        self::assertCount(1, $this->launched, 'The series is fetched in the default order again.');
    }

    /** A series may have an order of each provider, and a save of another field takes none back. */
    public function testAnotherFieldLeavesAnOrderOfASecondProvider(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at) VALUES (1, 4, 'thetvdb', '90', 'source_id', 'Show', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->offerOrders(1);
        $this->offerOrders(1, 4, 'thetvdb');
        $this->types[] = 'thetvdb';
        $choices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
        foreach (['themoviedb', 'thetvdb'] as $service) {
            self::assertTrue($choices->chooseOrder(1, $service, new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', 'g1'))->isSuccess());
        }

        $this->save([1], new MetadataChoicePatch([MetadataChoicePart::Language], null, 'ja'));
        self::assertCount(2, $this->chosenOrders());

        $this->save([1, 3], new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute'));
        self::assertSame(['a1'], array_column($this->chosenOrders(), 'episode_order_group'), 'A new order takes the other provider\'s back.');
    }

    public function testASelectionGivesEachSeriesTheProviderThatHasTheOrder(): void
    {
        $this->offerOrders(1);
        $this->title(6, 'series', 'Other', 2020, '/tv/Other', 1, 'sonarr', '');
        $this->title(7, 'series', 'Plain', 2020, '/tv/Plain', 1, 'sonarr', '');
        $this->provider(6, '60', 'Other on TMDB');
        $this->provider(7, '70', 'Plain on TMDB');
        $this->exec("UPDATE metadataprovider_titles SET episode_orders_json = '[{\"order\":\"aired\",\"name\":\"Aired\",\"id\":\"\"}]' WHERE media_title_id = 7");
        $this->offerOrders(6);
        $this->save([6, 3], new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute'));
        $this->launched = [];
        $ids = [1, 2, 6, 7];

        $field = $this->editor()->dialog($ids)->getValue()->fields[1];
        self::assertSame(['keep', '', 'aired', 'dvd', 'absolute'], array_column($field['options'], 'value'));
        self::assertSame('2 series use the default and 1 has an order. 1 title has no episodes.', $field['line']);

        $patch = new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], null, null, null, 'absolute');
        $changes = $this->editor()->changes($ids, $patch)->getValue();
        self::assertSame('Changes 1 series. 1 already uses it. 1 has no such order and keeps its own. 1 title has no episodes.', $changes->fieldLines['episode_order']);
        self::assertSame([
            '1 title asks TMDB again, about 2 requests and less than a minute.',
            '1 series gets the provider that has Absolute as its first source: 1 TMDB.',
            "1 series has files that Absolute does not hold. Those files keep the next source's names.Show SeriesShow (2020)",
        ], array_map(strip_tags(...), $changes->lines));

        self::assertSame([1], $this->save($ids, $patch)->titleIds);
        self::assertSame([1, 6], array_column($this->chosenOrders(), 'media_title_id'));
        self::assertSame([['media_title_id' => 1, 'first_source' => 'themoviedb'], ['media_title_id' => 6, 'first_source' => 'themoviedb']], $this->rows('SELECT media_title_id, first_source FROM media_title_metadata_choices ORDER BY media_title_id'));

        $explicit = new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder], null, null, null, 'aired');
        $this->save([1, 3], $explicit);
        self::assertSame([['media_title_id' => 6]], $this->rows('SELECT media_title_id FROM media_title_metadata_choices'), 'A first source a person set wins over the order.');
    }

    /** The dialog's defaults are the library path's, and a title of the path that chose nothing is not due for it. */
    public function testALibraryPathsChoicesAreTheDefaultsOfItsTitles(): void
    {
        $this->paths = [new LibraryPath('/tv', 'series', 1, null, false, metadataSource: 'themoviedb', providerLanguage: 'ja-JP', useOriginalTitle: true)];
        // No view lists the series, so it shows no Episode Order row beside these fields.
        $shown = $this->editor(place: EpisodeMatchingPlace::of('', 'Show', 2020, '10', ''))->dialog([1])->getValue();

        self::assertSame(
            [
                'The title uses the default, which is TMDB, from the library path.',
                'The title uses the default, which is Japanese (Japan), from the library path.',
                'The title uses the default, which is United States.',
                'The title uses the default, which is Yes, from the library path.',
            ],
            array_map(strip_tags(...), array_column($shown->fields, 'line')),
        );
        $panel = $this->panel(1, MediaKind::Series);
        self::assertSame(['TMDB', '', true], [$panel?->first, $panel?->chosen, $panel?->holds], "The path's first source is named, and no choice of the title is.");
        self::assertNull($this->panel(2, MediaKind::Movie));

        self::assertSame([], $this->rows('SELECT * FROM media_title_metadata_choices'));
    }

    /** The original title is one a source already holds, so it is said and saved with no request. */
    public function testUseOriginalTitleIsSaidAndSavedFromWhatIsStored(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET original_title = 'Le Phare' WHERE media_title_id = 2");
        $this->exec("UPDATE media_title_details SET original_title = 'Le Phare' WHERE media_title_id = 2");
        $yes = new MetadataChoicePatch([MetadataChoicePart::OriginalTitle], useOriginalTitle: true);

        self::assertSame([
            'The title becomes Le Phare. Now it is Film.',
            NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use the new title from their next run.'),
        ], $this->said([2], $yes));
        self::assertSame(['The title stays Alone.', 'No source has an original title for it, so it keeps its usual one.'], $this->said([3], $yes));
        self::assertSame([
            '3 titles are the ones they were released under.',
            'No source has an original title for 2 titles, so those keep their usual one.',
            NameMark::fromStars('The titles are known after the save. *Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use them from their next run.'),
        ], $this->said([1, 2, 3, 4], $yes));
        self::assertSame('Changes 3 titles. 1 cannot take it.', $this->editor()->changes([1, 2, 3, 4], $yes)->getValue()->fieldLines['original_title']);

        self::assertSame([2], $this->save([2], $yes)->titleIds);
        self::assertSame([['title' => 'Le Phare', 'metadata_choices_json' => '["original_title"]']], $this->rows('SELECT t.title, d.metadata_choices_json FROM media_titles t JOIN media_title_details d ON d.media_title_id = t.id WHERE t.id = 2'));
        self::assertSame([[], []], [$this->tmdb->fetched, $this->launched]);
        self::assertSame('Use Original Title: Yes', $this->panel(2, MediaKind::Movie)?->chosen);
        self::assertSame('3 titles use the default and 1 uses the original title.', $this->editor()->dialog([1, 2, 3, 4])->getValue()->fields[3]['line']);

        $language = new MetadataChoicePatch([MetadataChoicePart::Language], null, 'es-MX');
        self::assertSame('The title stays Le Phare.', $this->said([2], $language)[0], 'A language does not change it.');
        self::assertSame([], $this->tmdb->fetched);
    }

    /**
     * Set in Tabularr on an Episode Matching card saves the order through the dialog's own save, so
     * a TheTVDB order takes back TMDB's, puts TheTVDB first, and asks TheTVDB and TMDB again as the
     * dialog does, and the dialog then shows it. Its Undo saves the order and the first source the
     * dialog showed before.
     */
    public function testSetInTabularrSavesATvdbOrderAsTheDialogDoesAndItsUndoPutsTheChoicesBack(): void
    {
        $this->withTvdb();
        $this->save([1], new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder], MetadataSource::from('themoviedb'), null, null, 'themoviedb|absolute:a1'));
        $this->launched = [];
        $card = $this->card();

        self::assertSame('themoviedb|absolute:a1', $card->chosenValue(1)->getValue());
        $chosen = $card->choose(1, 'thetvdb', 'aired:');
        self::assertTrue($chosen->isSuccess(), $chosen->getMessage());
        self::assertSame('Saved. TVDB fetches this series\' episodes again in the background. TVDB is now the series\' first source.', $chosen->getValue()->notice);
        self::assertSame('themoviedb', $chosen->getValue()->undo, 'The Undo carries the first source before.');
        self::assertSame([['media_title_id' => 1, 'service' => 'thetvdb', 'episode_order_group' => null]], $this->chosenOrders(), 'TheTVDB\'s order takes TMDB\'s back.');
        self::assertSame([['first_source' => 'thetvdb']], $this->rows('SELECT first_source FROM media_title_metadata_choices'));
        self::assertSame('thetvdb|aired:', $this->editor()->dialog([1])->getValue()->fields[1]['value'], 'The dialog shows the order the card set.');
        self::assertSame(['fetch-owed-thetvdb', 'fetch-owed-themoviedb'], array_column($this->launched, 'gates'), 'Both providers whose order moved are asked again, as the dialog asks them.');
        self::assertSame([['service' => 'themoviedb'], ['service' => 'thetvdb']], $this->rows('SELECT c.type AS service FROM owed_provider_fetches o JOIN connections c ON c.id = o.connection_id ORDER BY c.type'));

        $undone = $card->undoUse(1, 'thetvdb', 'themoviedb|absolute:a1', 'themoviedb');
        self::assertSame('Undone. Tabularr numbers this series as it did before, and TVDB fetches its episodes again in the background.', $undone->getValue());
        self::assertSame([['media_title_id' => 1, 'service' => 'themoviedb', 'episode_order_group' => 'a1']], $this->chosenOrders());
        self::assertSame([['first_source' => 'themoviedb']], $this->rows('SELECT first_source FROM media_title_metadata_choices'));

        self::assertTrue($card->choose(1, 'thetvdb', 'aired:')->isSuccess());
        self::assertTrue($card->undoUse(1, 'thetvdb', '', '')->isSuccess());
        self::assertSame([], $this->chosenOrders(), 'An Undo to the default takes every order back.');
        self::assertSame([], $this->rows('SELECT first_source FROM media_title_metadata_choices'), 'The first source goes back to the default.');
        self::assertTrue($card->choose(1, 'thetvdb', 'dvd:none')->isFailure(), 'An order TheTVDB does not offer is refused.');
    }

    /** A save whose provider cannot be asked again keeps the order and says why the episodes wait. */
    public function testSetInTabularrWhoseFetchCannotBeQueuedSaysSo(): void
    {
        $chosen = $this->card(Result::invalidArgumentFailure('This server runs no jobs.'));
        $this->offerOrders(1);

        $saved = $chosen->choose(1, 'themoviedb', 'absolute:a1')->getValue();
        self::assertTrue($saved->noticeIsError);
        self::assertSame(NameMark::fromStars('Saved, but TMDB could not be asked again. This server runs no jobs. The next *Get Recent Changes from Metadata Providers* asks it. TMDB is now the series\' first source.'), $saved->notice);
        self::assertSame([['media_title_id' => 1, 'service' => 'themoviedb', 'episode_order_group' => 'a1']], $this->chosenOrders());
    }

    /** TheTVDB holds the series' episodes and offers its orders, beside TMDB. */
    private function withTvdb(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'thetvdb', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at) VALUES (1, 4, 'thetvdb', '90', 'source_id', 'Show', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->offerOrders(1);
        $this->offerOrders(1, 4, 'thetvdb');
        $this->types[] = 'thetvdb';
    }

    /** @param Result<mixed>|null $launch What a launched scan answers. */
    private function card(?Result $launch = null): EpisodeOrderChoices
    {
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $titleChoices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);

        return new EpisodeOrderChoices(
            new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            $titleChoices,
            new EpisodeOrderChain($titleChoices, new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory), self::createStub(LibraryRegistry::class), $this->providers(), new EpisodeOrderRepository($this->main, $this->logger, $this->factory)),
            new MetadataProviderEpisodesRegistry(['themoviedb' => new FakeMetadataProviderEpisodes(), 'thetvdb' => new FakeMetadataProviderEpisodes()]),
            $this->availability(),
            $this->editor($launch),
            $mercure,
            new ResultHandler($this->logger),
        );
    }

    /**
     * @param list<int> $ids
     * @return list<string>
     */
    private function said(array $ids, MetadataChoicePatch $patch): array
    {
        $changes = $this->editor()->changes($ids, $patch);
        self::assertTrue($changes->isSuccess(), $changes->getMessage());

        return array_map(strip_tags(...), [...$changes->getValue()->lines, ...$changes->getValue()->warnings]);
    }

    /**
     * @param list<int> $ids
     * @param Result<mixed>|null $launch
     */
    private function save(array $ids, MetadataChoicePatch $patch, ?Result $launch = null): MetadataChoiceSaved
    {
        $saved = $this->editor($launch)->save($ids, $patch);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    private function panel(int $titleId, MediaKind $kind): ?MetadataChoicesPanel
    {
        return (new MetadataChoicePanels($this->choices(), $this->resolver(), $this->fields(), $this->merge(), $this->orders(), new ResultHandler($this->logger)))->for($titleId, $kind);
    }

    /** @param Result<mixed>|null $launch What a launched scan answers. */
    private function editor(?Result $launch = null, ?EpisodeMatchingPlace $place = null): MetadataChoiceEditor
    {
        $places = self::createStub(EpisodeMatchingPlaces::class);
        $places->method('of')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(array_fill_keys(Cast::toPositiveIntList($ids), $place ?? EpisodeMatchingPlace::of('needs', 'Show', 2020, '10', ''))));
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $payload) use ($launch): Result {
            $this->launched[] = ['folders' => $payload['target_paths'], 'gates' => $payload['scan_gates']];

            return $launch ?? Result::successWithArray(['job_id' => 1]);
        });
        $resolver = (new \ReflectionClass(TitleArtworkResolver::class))->newInstanceWithoutConstructor();
        $handler = new ResultHandler($this->logger);
        $titles = new MetadataChoiceTitleRepository($this->main, $this->factory, $this->logger);
        $plans = new MetadataChoicePlans($this->orders(), $this->resolver());

        return new MetadataChoiceEditor(
            $titles,
            $this->choices(),
            $this->resolver(),
            $this->fields(),
            new MetadataChoicePreview($titles, $this->resolver(), $this->requests(), $this->fields(), $plans, $this->review(), $this->merge(), $this->precedence(), $this->providers(), $this->availability(), new LanguageUtils(), new UntranslatedText(new LanguageUtils()), $handler),
            $plans,
            $this->orders(),
            $this->requests(),
            $this->merge(),
            new CachedTitleArtwork($this->logger, $resolver, new ArtworkCacheStore($this->config(), $this->logger)),
            $this->owedFetches($tasks),
            $places,
            $handler,
        );
    }

    private function owedFetches(TaskHandler $tasks): OwedProviderFetches
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listActivePaths')->willReturn(Result::successWithArray(['/lib']));
        $affinity = self::createStub(LibraryAffinityRefresh::class);
        $affinity->method('recomputeIfPathsMoved')->willReturn(Result::success());
        $scans = new LibraryScanService($libraries, $affinity, $tasks, new ResultHandler($this->logger), $this->logger, new TaskRegistry());
        $connections = new ConnectionRepository($this->main, $this->factory, $this->logger, new MediaServerSweepRepository($this->main, $this->factory, $this->logger), new ConnectionDataClearRepository($this->main, $this->logger, $this->factory));

        return new OwedProviderFetches($this->availability(), $connections, new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)), $scans);
    }

    private function fields(): MetadataChoiceFields
    {
        return new MetadataChoiceFields($this->config(), $this->precedence(), $this->availability(), new ProviderLocaleCatalog(new LanguageCatalog(new LanguageUtils()), new CountryCatalog()), $this->requests(), $this->orders(), $this->resolver(), new ResultHandler($this->logger));
    }

    private function orders(): MetadataChoiceOrders
    {
        $titleChoices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);

        return new MetadataChoiceOrders(
            new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            $titleChoices,
            new EpisodeOrderChain($titleChoices, new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory), self::createStub(LibraryRegistry::class), $this->providers(), new EpisodeOrderRepository($this->main, $this->logger, $this->factory)),
            $this->precedence(),
            $this->requests(),
        );
    }

    /** How the files of the first series fit TMDB's Seasons, and the series whose files an order lacks. */
    private function review(): EpisodeOrderReview
    {
        $review = self::createStub(EpisodeOrderReview::class);
        $review->method('linesFor')->willReturn(Result::successWithArray([
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 3], new EpisodeOrderScore(2, 0, 0, 1, null), false),
        ]));
        $review->method('lacking')->willReturn(Result::successWithArray([1]));

        return $review;
    }

    private function offerOrders(int $titleId, int $connection = 3, string $service = 'themoviedb'): void
    {
        $orders = '[{"order":"aired","name":"Aired","id":""},{"order":"absolute","name":"Absolute","id":"a1"},{"order":"alternate","name":"Seasons","id":"g1"}]';
        $this->exec("UPDATE metadataprovider_titles SET episode_orders_json = '$orders' WHERE media_title_id = $titleId AND connection_id = $connection AND service = '$service'");
    }

    /** @return list<array<string, mixed>> */
    private function chosenOrders(): array
    {
        return $this->rows('SELECT media_title_id, service, episode_order_group FROM metadataprovider_title_choices WHERE episode_order IS NOT NULL ORDER BY media_title_id, service');
    }

    private function requests(): MetadataChoiceRequests
    {
        return new MetadataChoiceRequests($this->availability(), $this->providers());
    }

    private function providers(): MetadataProviderTitlesRegistry
    {
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;

        return new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->tmdb, 'thetvdb' => $tvdb]);
    }

    private function availability(): ProviderAvailability
    {
        return new ProviderAvailability(StubConnectionRegistry::withTypes(...$this->types));
    }

    private function choices(): TitleMetadataChoiceRepository
    {
        return new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory);
    }

    private function resolver(): MetadataChoiceResolver
    {
        return new MetadataChoiceResolver($this->choices(), $this->config(), new LibraryPathChoices(FixedLibraryRegistry::withPaths($this->paths)));
    }

    private function merge(): MetadataMergeService
    {
        $handler = new ResultHandler($this->logger);

        return new MetadataMergeService($this->main, $this->factory, $this->precedence(), $handler, $this->logger, choices: $this->resolver());
    }

    private function precedence(): MetadataSourcePrecedence
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));

        return new MetadataSourcePrecedence($settings, new ResultHandler($this->logger));
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'metadata.certification_country' ? 'US' : 'en-US');
        $config->method('getDataDir')->willReturn($this->root);
        $config->method('getDbDir')->willReturn($this->root);

        return $config;
    }

    private function title(int $id, string $kind, string $name, int $year, string $path, int $connection, string $service, string $certification): void
    {
        $this->exec("INSERT INTO media_titles (id, title, release_year, title_path, kind, created_at, updated_at) VALUES ($id, '$name', $year, '$path', '$kind', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, studio, certification, created_at, updated_at) VALUES ($id, $connection, '$service', '$name', $year, 'Net', '$certification', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function provider(int $titleId, string $providerId, string $name, bool $episodes = false): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, asked_language, asked_country, created_at, updated_at)
            VALUES ($titleId, 3, 'themoviedb', '$providerId', 'source_id', '$name', '" . self::NOW . "', 'en-US', 'US', '" . self::NOW . "', '" . self::NOW . "')");
        if ($episodes) {
            $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '" . self::NOW . "', episodes_asked_language = 'en-US', episode_order = 'aired' WHERE media_title_id = $titleId");
        }
    }
}
