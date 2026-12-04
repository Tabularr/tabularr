<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** What a merge picks for a title a person made metadata choices for. */
final class MetadataMergeChoicesTest extends LibraryMutationDatabaseTest
{
    /** @var list<LibraryPath> */
    private array $paths = [];

    private bool $useOriginalTitle = false;

    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-1', 'Plex', 'plex'), (4, 'tmdb-1', 'TMDB', 'themoviedb')");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, title, kind, tmdb_id, created_at, updated_at) VALUES ($id, '/lib/Show $id', 'Show', 'series', 7, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, studio, certification, genres_json, original_language, tmdb_id, created_at, updated_at)
                VALUES ($id, 1, 'sonarr', 'Show', 2020, 'Net', 'TV-14', '[\"Drama\"]', 'Japanese', 7, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, studio, certification, genres_json, original_language, tagline, tmdb_id, fetched_at, created_at, updated_at)
                VALUES ($id, 4, 'themoviedb', '8', 'source_id', 'Serie', 2021, 'Cadena', 'B15', '[\"Drama MX\"]', 'English', 'Una noche.', 8, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testAFirstSourceGivesEveryFieldItHoldsButTheIds(): void
    {
        $this->choose("first_source", "'themoviedb'");

        $this->merge();

        self::assertSame([
            ['id' => 1, 'title' => 'Serie', 'release_year' => 2021, 'tmdb_id' => 7, 'studio' => 'Cadena', 'certification' => 'B15', 'genres_json' => '["Drama MX"]', 'original_language' => 'English', 'tagline' => 'Una noche.'],
            ['id' => 2, 'title' => 'Show', 'release_year' => 2020, 'tmdb_id' => 7, 'studio' => 'Net', 'certification' => 'TV-14', 'genres_json' => '["Drama"]', 'original_language' => 'Japanese', 'tagline' => 'Una noche.'],
        ], $this->titles(), 'A title with no choice beside it keeps its order.');
        self::assertSame(0, $this->merge(), 'A second merge writes nothing.');

        $this->exec('DELETE FROM media_title_metadata_choices');
        $this->merge();
        self::assertSame('Show', $this->titles()[0]['title'], 'A choice taken back goes back.');
    }

    /** A library path ranks its titles' sources as a title's own choice does, and is no choice of the title. */
    public function testALibraryPathsFirstSourceGoesFirstForItsTitles(): void
    {
        $this->paths = [new LibraryPath('/lib/Show 1', 'series', 1, null, false, metadataSource: 'themoviedb')];

        $this->merge();

        self::assertSame(['Serie', 7, 'Cadena'], [$this->titles()[0]['title'], $this->titles()[0]['tmdb_id'], $this->titles()[0]['studio']]);
        self::assertSame(['Show', 7, 'Net'], [$this->titles()[1]['title'], $this->titles()[1]['tmdb_id'], $this->titles()[1]['studio']], 'A title under another path keeps its order.');
        self::assertSame(
            [['first_source' => 'themoviedb', 'metadata_choices_json' => null], ['first_source' => 'servarr', 'metadata_choices_json' => null]],
            $this->rows('SELECT first_source, metadata_choices_json FROM media_title_details ORDER BY media_title_id'),
        );
        self::assertSame(0, $this->merge(), 'A second merge writes nothing.');

        $this->choose('first_source', "'servarr'");
        $this->merge();
        self::assertSame('Show', $this->titles()[0]['title'], "The title's own choice wins.");

        $this->paths = [];
        $this->exec('DELETE FROM media_title_metadata_choices');
        $this->merge();
        self::assertSame('Show', $this->titles()[0]['title'], 'A choice taken back goes back.');
    }

    public function testAFirstSourceThatHoldsNothingFallsThrough(): void
    {
        $this->choose("first_source", "'plex'");

        $this->merge();

        self::assertSame(['Show', 'Net', 'Japanese'], [$this->titles()[0]['title'], $this->titles()[0]['studio'], $this->titles()[0]['original_language']]);
    }

    public function testALanguageTakesTheTextFromTheProvidersAndNothingElse(): void
    {
        $this->choose('provider_language', "'es-MX'");

        $this->merge();

        self::assertSame(
            ['id' => 1, 'title' => 'Serie', 'release_year' => 2020, 'tmdb_id' => 7, 'studio' => 'Net', 'certification' => 'TV-14', 'genres_json' => '["Drama MX"]', 'original_language' => 'Japanese', 'tagline' => 'Una noche.'],
            $this->titles()[0],
        );
    }

    public function testACountryTakesTheCertificationFromTheProvidersAndNothingElse(): void
    {
        $this->choose('certification_country', "'MX'");

        $this->merge();

        self::assertSame(['Show', 'B15', 'Net'], [$this->titles()[0]['title'], $this->titles()[0]['certification'], $this->titles()[0]['studio']]);
    }

    /** A search match nobody confirmed gives no title, year, or id, whatever was chosen. */
    public function testAnUnconfirmedMatchGivesNoTitleUnderAChoice(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'search'");
        $this->choose('first_source, provider_language', "'themoviedb', 'es-MX'");

        $this->merge();

        self::assertSame(['Show', 2020, 7, 'Cadena'], [$this->titles()[0]['title'], $this->titles()[0]['release_year'], $this->titles()[0]['tmdb_id'], $this->titles()[0]['studio']]);
    }

    public function testASeasonAndAnEpisodeFollowTheTitlesChoice(): void
    {
        foreach ([4 => 'La trama.', 5 => 'The plot.'] as $id => $text) {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ($id, " . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash($text) . ", '$text')");
        }
        foreach ([1, 2] as $id) {
            $volume = $id * 10;
            $entry = $id * 100;
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ($volume, $id, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($entry, $volume, $id, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, duration, created_at, updated_at) VALUES ($entry, 1, 'sonarr', 'One', '2020-01-01', 1500, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, summary_id, created_at, updated_at) VALUES ($volume, 2, 'plex', 'v$id', 'Season 1', 5, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '" . self::NOW . "', episode_order = 'aired' WHERE media_title_id = $id");
            $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, summary_id, joined, fetched_at, created_at, updated_at) VALUES ($id, 4, 'themoviedb', 1, 'Temporada 1', 4, 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, duration, fetched_at, created_at, updated_at) VALUES ($id, 4, 'themoviedb', 1, 1, 'e', 'Uno', '2020-02-02', 1600, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, proofs_json, joined, created_at, updated_at) VALUES ($entry, 'themoviedb', 'sure', 'e', '[]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }

        $this->choose('provider_language', "'es-MX'");
        $this->merge();
        self::assertSame([['name' => 'Temporada 1', 'summary_id' => 4]], $this->rows('SELECT name, summary_id FROM media_volumes WHERE media_title_id = 1'));
        self::assertSame(['name' => 'Uno', 'release_date' => '2020-01-01', 'duration' => 1500.0], $this->episode(1), 'A language moves the name alone.');
        self::assertSame(['name' => 'One', 'release_date' => '2020-01-01', 'duration' => 1500.0], $this->episode(2));
        self::assertSame([['name' => 'Season 1', 'summary_id' => 5]], $this->rows('SELECT name, summary_id FROM media_volumes WHERE media_title_id = 2'));

        $this->exec('DELETE FROM media_title_metadata_choices');
        $this->choose('first_source', "'themoviedb'");
        $this->merge();
        self::assertSame(['name' => 'Uno', 'release_date' => '2020-02-02', 'duration' => 1600.0], $this->episode(1));
    }

    /**
     * A provider with no translation answers a title's original name, and numbers its seasons and episodes.
     * Neither takes the place of what another source calls them, and each stands where nothing else does.
     */
    public function testTextAProviderDoesNotHaveInTheChosenLanguageGoesLast(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET title = 'Seri', original_title = 'Seri', original_language = 'Japanese', episodes_fetched_at = '" . self::NOW . "'");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (10, 2, 'plex', 'v1', 'Book One', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, joined, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, 'Staffel 1', 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => 'One', 2 => null] as $number => $name) {
            $id = 100 + $number;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($id, 10, 1, $number, '" . self::NOW . "', '" . self::NOW . "')");
            if ($name !== null) {
                $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) VALUES ($id, 1, 'sonarr', '$name', '" . self::NOW . "', '" . self::NOW . "')");
            }
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at) VALUES (1, 4, 'themoviedb', 1, $number, 'e$number', 'Folge $number', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, proofs_json, joined, created_at, updated_at) VALUES ($id, 'themoviedb', 'sure', 'e$number', '[]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $read = fn(): array => [$this->titles()[0]['title'], array_column($this->rows('SELECT name FROM media_volumes'), 'name'), array_column($this->rows('SELECT name FROM media_entries ORDER BY id'), 'name')];

        $this->choose('provider_language', "'de'");
        $this->merge();
        self::assertSame(['Show', ['Book One'], ['One', 'Folge 2']], $read());
        self::assertSame(0, $this->merge());
        self::assertSame('Show', $this->service()->explain(1)->getValue()?->text('title'), 'The dialog says what the merge does.');

        $this->exec("UPDATE media_title_metadata_choices SET provider_language = 'ja'");
        $this->merge();
        self::assertSame('Seri', $this->titles()[0]['title'], 'The original name is the one in its own language.');

        $this->exec("UPDATE media_title_metadata_choices SET provider_language = 'de'");
        $this->exec('DELETE FROM mediamanager_titles WHERE media_title_id = 1');
        $this->exec("UPDATE metadataprovider_entries SET summary_id = (SELECT id FROM shared_strings LIMIT 1)");
        $this->merge();
        self::assertSame('Seri', $this->titles()[0]['title'], 'Nothing else names it.');
    }

    /** Each title says which source goes first for it, chosen or not, and which parts a person chose. */
    public function testATitleShowsItsFirstSourceAndWhatWasChosen(): void
    {
        $this->choose('first_source, certification_country', "'themoviedb', 'MX'");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order) VALUES (1, 'thetvdb', 'dvd'), (2, 'thetvdb', 'dvd')");
        $shown = 'SELECT first_source, metadata_choices_json FROM media_title_details ORDER BY media_title_id';

        $this->merge();
        self::assertSame([
            ['first_source' => 'themoviedb', 'metadata_choices_json' => '["first_source","episode_order","certification_country"]'],
            ['first_source' => 'servarr', 'metadata_choices_json' => '["episode_order"]'],
        ], $this->rows($shown));

        $this->exec('DELETE FROM media_title_metadata_choices');
        $this->exec('UPDATE metadataprovider_title_choices SET episode_order = NULL');
        $this->merge();
        self::assertSame([['first_source' => 'servarr', 'metadata_choices_json' => null], ['first_source' => 'servarr', 'metadata_choices_json' => null]], $this->rows($shown));
    }

    /** A title no source has a row for shows its choices, and keeps its name and details. */
    public function testATitleNoSourceKnowsShowsItsChoices(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->exec('DELETE FROM metadataprovider_titles');
        $this->exec("INSERT INTO media_title_details (media_title_id, studio) VALUES (1, 'Kept')");
        $this->choose('first_source', "'plex'");
        $shown = 'SELECT t.title, d.studio, d.first_source, d.metadata_choices_json FROM media_title_details d JOIN media_titles t ON t.id = d.media_title_id';

        self::assertSame(1, $this->merge());
        self::assertSame([['title' => 'Show', 'studio' => 'Kept', 'first_source' => 'plex', 'metadata_choices_json' => '["first_source"]']], $this->rows($shown));
        self::assertSame(0, $this->merge());

        $this->exec('DELETE FROM media_title_metadata_choices');
        self::assertSame(1, $this->merge());
        self::assertSame([['title' => 'Show', 'studio' => 'Kept', 'first_source' => 'servarr', 'metadata_choices_json' => null]], $this->rows($shown));
        self::assertSame(0, $this->merge());
    }

    /** The title is the first original title in the order, and a title no source gives one keeps its usual one. */
    public function testATitleThatUsesItsOriginalTitleTakesTheFirstOneInTheOrder(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET original_title = 'Kaze no Uta' WHERE media_title_id = 1");
        $this->useOriginalTitle = true;

        $this->merge();

        self::assertSame([['title' => 'Kaze no Uta', 'title_normalized' => 'kaze no uta'], ['title' => 'Show', 'title_normalized' => 'show']], $this->rows('SELECT title, title_normalized FROM media_titles ORDER BY id'));
        self::assertSame(['Kaze no Uta', 7, 'Net'], [$this->titles()[0]['title'], $this->titles()[0]['tmdb_id'], $this->titles()[0]['studio']], 'Nothing but the title follows it.');
        self::assertSame(0, $this->merge(), 'A second merge writes nothing.');
        $explained = $this->service()->explain(1)->getValue();
        self::assertSame(['Kaze no Uta', 'themoviedb', true], [$explained?->text('title'), $explained?->source('title'), $explained?->originalTitle]);
        self::assertFalse($this->service()->explain(2)->getValue()?->originalTitle);

        $this->exec("UPDATE mediamanager_titles SET original_title = 'Wind' WHERE media_title_id = 1");
        $this->merge();
        self::assertSame('Wind', $this->titles()[0]['title'], 'The media manager goes first.');

        $this->choose('use_original_title', '0');
        $this->merge();
        self::assertSame('Show', $this->titles()[0]['title'], "The title's own No wins.");
    }

    /** A search match nobody confirmed gives no title, and an album has no original title to use. */
    public function testAnUnconfirmedMatchAndAnAlbumGiveNoOriginalTitle(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET original_title = 'Kaze no Uta', match_kind = 'search'");
        $this->exec("UPDATE mediamanager_titles SET original_title = 'Artist' WHERE media_title_id = 2");
        $this->exec("UPDATE media_titles SET kind = 'album' WHERE id = 2");
        $this->useOriginalTitle = true;

        $this->merge();

        self::assertSame(['Show', 'Show'], array_column($this->titles(), 'title'));
    }

    /** A choice that cannot be read stops the merge rather than merging the title under the install's order. */
    /**
     * An episode match whose list of proofs or of provider episodes is malformed JSON is read as
     * holding no proof and naming one episode, so the merge of its title and of every other title
     * in the same pass still runs.
     */
    public function testAMatchWithMalformedListsMergesAsIfItHadNone(): void
    {
        foreach ([1, 2] as $id) {
            $volume = $id * 10;
            $entry = $id * 100;
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ($volume, $id, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($entry, $volume, $id, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, duration, created_at, updated_at) VALUES ($entry, 1, 'sonarr', 'One', '2020-01-01', 1500, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '" . self::NOW . "', episode_order = 'aired' WHERE media_title_id = $id");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, duration, fetched_at, created_at, updated_at) VALUES ($id, 4, 'themoviedb', 1, 1, 'e', 'Uno', '2020-02-02', 1600, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, proofs_json, joined, created_at, updated_at) VALUES (100, 'themoviedb', 'sure', 'e', '[\"sonarr', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at) VALUES (200, 'themoviedb', 'sure', 'e', '[\"e\",', '[]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->choose('first_source', "'themoviedb'");

        $this->merge();

        self::assertSame(['name' => 'Uno', 'release_date' => '2020-02-02', 'duration' => 1600.0], $this->episode(1), 'Malformed proofs hold no proof that Sonarr names another episode.');
        self::assertSame(['name' => 'One', 'release_date' => '2020-01-01', 'duration' => 1500.0], $this->episode(2), 'A malformed list of provider episodes names the match\'s one episode.');
    }

    public function testAMergeThatCannotReadTheChoicesFails(): void
    {
        $this->exec('DROP TABLE media_title_metadata_choices');

        self::assertTrue($this->service()->mergeTitles([1, 2])->isFailure());
        self::assertSame([['title' => 'Show'], ['title' => 'Show']], $this->rows('SELECT title FROM media_titles ORDER BY id'));
    }

    private function choose(string $columns, string $values): void
    {
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, $columns, chosen_at) VALUES (1, $values, '" . self::NOW . "')");
    }

    /** @return list<array<string, mixed>> */
    private function titles(): array
    {
        return $this->rows('SELECT t.id, t.title, t.release_year, t.tmdb_id, d.studio, d.certification, d.genres_json, d.original_language, d.tagline
            FROM media_titles t JOIN media_title_details d ON d.media_title_id = t.id ORDER BY t.id');
    }

    /** @return array<string, mixed> */
    private function episode(int $titleId): array
    {
        return $this->rows('SELECT name, release_date, duration FROM media_entries WHERE media_title_id = ' . $titleId)[0] ?? [];
    }

    private function merge(): int
    {
        $merged = $this->service()->mergeTitles([1, 2]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());

        return $merged->getValue();
    }

    private function service(): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn($this->useOriginalTitle);

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            choices: new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), $config, new LibraryPathChoices(FixedLibraryRegistry::withPaths($this->paths))),
        );
    }
}
