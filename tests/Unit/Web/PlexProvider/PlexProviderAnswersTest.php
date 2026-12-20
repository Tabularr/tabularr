<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\SettingsRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Files\PrivateDataFile;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use App\Web\Controllers\PlexProviderController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderAnswers;
use App\Web\PlexProvider\PlexProviderKey;
use App\Web\PlexProvider\PlexProviderKeyFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\PlexProvider\PlexProviderCallersFactory;
use Tests\Support\SeriesTextDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The documents Plex gets, in the shapes it asked for on 1.43.3, and everything that is refused. */
final class PlexProviderAnswersTest extends SeriesTextDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string FILE = 'Some Show (2020)/Season 02/Some Show - S02E01.mkv';

    private PlexProviderKeyFile $keyFile;

    private PlexProviderKey $key;

    private PlexProviderActivity $activity;

    private string $activityPath;

    private float $seconds = 0.0;

    private bool $runtimeMade = false;

    private SpyLogger $spy;

    /** How far the clock goes on at each reading of it. */
    private float $step = 0.0;

    protected function setUp(): void
    {
        parent::setUp();
        $runtime = $this->createTemporaryDirectory('plex-provider');
        $this->keyFile = new PlexProviderKeyFile($runtime . '/' . PlexProviderKeyFile::FILE_NAME, new PrivateDataFile());
        // The allowance's clock stands still, so it refills by nothing while a test asks thousands of times.
        $this->activityPath = $runtime . '/' . PlexProviderActivity::FILE_NAME;
        $this->activity = new PlexProviderActivity($this->activityPath, static fn(): float => 1_000_000.0);
        $made = $this->keyFile->readOrMake();
        self::assertTrue($made->isSuccess(), $made->getMessage());
        $this->key = $made->getValue();
        $this->spy = new SpyLogger();
    }

    /**
     * Each request is kept with what was asked by Tabularr's own title and numbers, the name Plex gave
     * for a match, and the outcome, and one debug line says the same. No row and no line holds the
     * address's secret.
     */
    public function testEveryRequestIsKeptWithWhatWasAskedAndTheOutcome(): void
    {
        $show = $this->matched(['type' => 2, 'filename' => self::FILE, 'title' => 'Some Show']);
        $this->ask('POST', '/library/metadata/matches', [], ['type' => 4, 'filename' => self::FILE, 'title' => 'Episode 1']);
        $this->ask('POST', '/library/metadata/matches', [], ['type' => 2, 'filename' => 'Nobody/Season 01/Nobody - S01E01.mkv', 'title' => 'Nobody']);
        $this->get(self::text($show, 'key') . '/images');
        $this->get(self::text($show, 'key') . '/children');
        $this->ask('GET', '/api/v1/tasks');
        $this->ask('POST', '/library/metadata/matches', [], ['filename' => self::FILE], SettingsRegistry::PLEX_PROVIDER_BODY_MAX_BYTES + 1);

        $rows = array_map(static fn(ProviderRequestRow $row): array => [$row->asked(), $row->item(), $row->askedName, $row->outcome->value], $this->kept());
        self::assertSame([
            ['Not read, because it was refused', '', null, 'too_large'],
            ['A page the provider does not have', '', null, 'not_found'],
            ['The seasons of a show', 'Title 1', null, 'answered'],
            ['The pictures of an item', 'Title 1', null, 'nothing_to_add'],
            ['A match for a show', '', 'Nobody', 'not_found'],
            ['A match for an episode', 'Title 1 S02E01', 'Episode 1', 'answered'],
            ['A match for a show', 'Title 1', 'Some Show', 'answered'],
        ], $rows);

        $secret = $this->key->secret;
        $stored = json_encode($this->rows('SELECT * FROM runtime.mediaserver_provider_requests'), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secret, $stored);
        $lines = array_values(array_filter(array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $this->spy->entries), static fn(string $line): bool => str_starts_with($line, 'Plex on ')));
        self::assertCount(7, $lines, 'One debug line for each request.');
        self::assertStringContainsString('asked match_episode of title 1 season 2 episode 1 and got 200: Answered with 1 item.', implode("\n", $lines));
        self::assertStringNotContainsString($secret, json_encode($this->spy->entries, JSON_THROW_ON_ERROR));
    }

    public function testARequestRefusedForItsRateIsStillKept(): void
    {
        $answers = array_map(fn(int $i): ?Response => $this->ask('GET', '/', ['n' => (string) $i]), range(1, SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST + 1));

        self::assertSame(429, end($answers)?->getStatusCode());
        self::assertNotSame([], $this->kept(ProviderRequestOutcome::RateLimited));
        $refused = $this->kept(ProviderRequestOutcome::RateLimited)[0];
        self::assertSame('Not read, because it was refused', $refused->asked(), 'A refusal comes before the request is read.');
        self::assertSame('Refused, because Plex asked faster than Tabularr answers. Plex does not ask again until it refreshes the item.', $refused->outcome->sentence(0), 'Plex Media Server 1.43.3 did not ask again after a 429.');
    }

    public function testTheAddressSaysWhatTheProviderIsAndNoBuild(): void
    {
        $document = $this->get('/');

        self::assertSame(['Tabularr Metadata Provider (TV Shows)', '1.1.0', $this->key->identifier()], [
            self::at($document, 'MediaProvider', 'title'), self::at($document, 'MediaProvider', 'version'), self::at($document, 'MediaProvider', 'identifier'),
        ]);
        self::assertSame([2, 3, 4, null], array_map(static fn(int $place): mixed => self::at($document, 'MediaProvider', 'Types', $place, 'type'), range(0, 3)), 'A show, a season, and an episode.');
        self::assertSame([['type' => 'metadata', 'key' => '/library/metadata'], ['type' => 'match', 'key' => '/library/metadata/matches']], self::at($document, 'MediaProvider', 'Feature'));
    }

    /**
     * The same address with /movies after it is the provider of movies, under an identifier of its
     * own and with the movie type alone, because Plex refuses a provider of movies and shows behind
     * Plex Series, as Plex Media Server 1.43.3 did on guest 623. Each answers its own kind alone.
     */
    public function testTheAddressOfMoviesIsAProviderOfMoviesAlone(): void
    {
        $this->movie(7, '/movies/A Film (2001)/A Film (2001).mkv', 77);
        $this->provider(7, self::TMDB, 'themoviedb', 'A Film on TMDB', 'TMDB film plot', ownKey: 0);
        $document = $this->get('/movies');

        self::assertSame(['Tabularr Metadata Provider (Movies)', $this->key->identifier() . '.movies'], [self::at($document, 'MediaProvider', 'title'), self::at($document, 'MediaProvider', 'identifier')]);
        self::assertSame([1, null], array_map(static fn(int $place): mixed => self::at($document, 'MediaProvider', 'Types', $place, 'type'), range(0, 1)));
        self::assertSame($this->key->identifier() . '.movies', self::at($document, 'MediaProvider', 'Types', 0, 'Scheme', 0, 'scheme'));

        $found = $this->matchDocument(['type' => 1, 'filename' => 'A Film (2001)/A Film (2001).mkv'], '/movies');
        self::assertCount(1, $found);
        self::assertSame(['movie', 'A Film on TMDB'], [self::text($found[0], 'type'), self::text($found[0], 'title')]);
        $movie = $this->get('/movies' . self::text($found[0], 'key'));
        self::assertSame('TMDB film plot', self::at($movie, 'MediaContainer', 'Metadata', 0, 'summary'));
        self::assertStringStartsWith($this->key->identifier() . '.movies://movie/', self::text($movie, 'MediaContainer', 'Metadata', 0, 'guid'));

        self::assertSame([], $this->matchDocument(['type' => 1, 'filename' => 'A Film (2001)/A Film (2001).mkv']), 'The address of shows answers no movie.');
        self::assertSame([], $this->matchDocument(['type' => 2, 'filename' => self::FILE], '/movies'), 'The address of movies answers no show.');
        self::assertSame([], self::at($this->get(self::text($found[0], 'key')), 'MediaContainer', 'Metadata') ?? [], "A movie's key on the address of shows.");
    }

    public function testASeasonIsMatchedByItsFileAndAnsweredInTheFilesNumbers(): void
    {
        $season = $this->matched(['type' => 3, 'parentTitle' => 'Some Show', 'index' => 2, 'includeChildren' => 1, 'episodeOrder' => 'tmdbAiring', 'filename' => self::FILE]);

        self::assertSame(
            ['season', 2, 'Season 2', 'Some Show on TMDB', 2],
            [self::at($season, 'type'), self::at($season, 'index'), self::at($season, 'title'), self::at($season, 'parentTitle'), self::at($season, 'Children', 'size')],
        );
        $episode = self::at($season, 'Children', 'Metadata', 0);
        self::assertSame(
            ['episode', 'TMDB name 4', 1, 2, '2024-01-04', 2024, 'TMDB summary 4'],
            array_map(static fn(string $field): mixed => self::at($episode, $field), ['type', 'title', 'index', 'parentIndex', 'originallyAvailableAt', 'year', 'summary']),
        );
        self::assertSame($this->key->identifier() . '://episode/' . self::text($episode, 'ratingKey'), self::at($episode, 'guid'));
        self::assertSame(self::at($season, 'ratingKey'), self::at($episode, 'parentRatingKey'));
        self::assertSame(1, $this->activity->seasons());
    }

    /**
     * A season's own name and plot stand where Plex shows a season's title and summary, and a name
     * that says no more than the number leaves Season N.
     */
    public function testASeasonIsAnsweredWithItsOwnNameAndPlot(): void
    {
        $this->providerSeason(1, self::TMDB, 'themoviedb', 1, 'The Beginning', 'The plot of the first season');

        $show = $this->matched(['type' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        self::assertSame(
            [[1, 'The Beginning', 'The plot of the first season'], [2, 'Season 2', null]],
            array_map(static fn(mixed $season): array => [self::at($season, 'index'), self::at($season, 'title'), self::at($season, 'summary')], Cast::toList(self::at($show, 'Children', 'Metadata'))),
        );
        $season = $this->matched(['type' => 3, 'index' => 1, 'includeChildren' => 1, 'filename' => 'Some Show (2020)/Season 01/Some Show - S01E01.mkv']);
        self::assertSame(['The Beginning', 'The plot of the first season', 'The Beginning'], [self::at($season, 'title'), self::at($season, 'summary'), self::at($season, 'Children', 'Metadata', 0, 'parentTitle')]);
        self::assertSame('The Beginning', self::at($this->get(self::text($season, 'key')), 'MediaContainer', 'Metadata', 0, 'title'), 'A key asked again gives the same name.');

        $this->exec("UPDATE metadataprovider_volumes SET name = 'Season 1'");
        self::assertSame('Season 1', self::at($this->matched(['type' => 3, 'index' => 1, 'filename' => 'Some Show (2020)/Season 01/Some Show - S01E01.mkv']), 'title'));
    }

    /** The files of season 2 are TMDB's season 1, so TMDB's season 2 is not theirs. */
    public function testASeasonOfTheProviderThatIsNotTheFilesSeasonGivesNothing(): void
    {
        $this->providerSeason(1, self::TMDB, 'themoviedb', 2, 'Not These Files', 'Another plot', joined: 0);

        $season = $this->matched(['type' => 3, 'index' => 2, 'filename' => self::FILE]);

        self::assertSame(['Season 2', null], [self::at($season, 'title'), self::at($season, 'summary')]);
    }

    public function testAShowIsAnsweredWithItsTaglineAndItsOriginalTitle(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET tagline = 'Winter is coming.', original_title = 'Ein Titel'");

        $show = $this->matched(['type' => 2, 'filename' => self::FILE]);
        self::assertSame(['Winter is coming.', 'Ein Titel'], [self::at($show, 'tagline'), self::at($show, 'originalTitle')]);
        self::assertSame(['Winter is coming.', 'Ein Titel'], [self::at($this->get(self::text($show, 'key')), 'MediaContainer', 'Metadata', 0, 'tagline'), self::at($this->get(self::text($show, 'key')), 'MediaContainer', 'Metadata', 0, 'originalTitle')]);

        $this->exec("UPDATE metadataprovider_titles SET original_title = 'SOME SHOW ON TMDB'");
        self::assertNull(self::at($this->matched(['type' => 2, 'filename' => self::FILE]), 'originalTitle'), 'The title again says nothing new.');
    }

    /**
     * A show is answered with its countries, its collection, its runtime in milliseconds, and its credits,
     * as Plex's own API lists them: an actor with the character as `role`, and a director, a writer, and a
     * producer by name alone.
     */
    public function testAShowIsAnsweredWithItsCountriesCollectionRuntimeAndCredits(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET origin_countries_json = '[\"US\"]', collection = 'The Collection', duration = 1500");
        $now = '2026-11-24 12:00:00';
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'An Actor', '{$now}', '{$now}'), (2, 'A Director', '{$now}', '{$now}'), (3, 'A Writer', '{$now}', '{$now}'), (4, 'A Producer', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, provider_connection_id, created_at, updated_at)
            VALUES (1, 1, 'actor', 'A Character', 0, 3, '{$now}', '{$now}'), (1, 2, 'director', NULL, 0, 3, '{$now}', '{$now}'), (1, 3, 'writer', NULL, 0, 3, '{$now}', '{$now}'), (1, 4, 'producer', NULL, 0, 3, '{$now}', '{$now}')");

        $show = self::at($this->get(self::text($this->matched(['type' => 2, 'filename' => self::FILE]), 'key')), 'MediaContainer', 'Metadata', 0);
        self::assertSame([['tag' => 'US']], self::at($show, 'Country'));
        self::assertSame([['tag' => 'The Collection']], self::at($show, 'Collection'));
        self::assertSame(1_500_000, self::at($show, 'duration'));
        self::assertSame([['tag' => 'An Actor', 'role' => 'A Character']], self::at($show, 'Role'));
        self::assertSame([[['tag' => 'A Director']], [['tag' => 'A Writer']], [['tag' => 'A Producer']]], [self::at($show, 'Director'), self::at($show, 'Writer'), self::at($show, 'Producer')]);
    }

    /**
     * A stored text that is not valid UTF-8 is answered with the replacement character in its place,
     * because json_encode refuses the whole document for one such byte, which answered Plex with an
     * empty document that said nothing about the show.
     */
    public function testATextThatIsNotValidUtf8IsAnsweredWithTheRestOfTheShow(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET tagline = CAST(X'57696E74657220FF' AS TEXT)");

        $show = $this->matched(['type' => 2, 'filename' => self::FILE]);
        self::assertSame("Winter \u{FFFD}", self::at($show, 'tagline'));
        self::assertSame('Some Show on TMDB', self::at($show, 'title'));
    }

    /** Plex lists an episode's people by name under Director and Writer, as its own API does. */
    public function testAnEpisodeIsAnsweredWithItsDirectorsAndWriters(): void
    {
        $this->exec("UPDATE metadataprovider_entries SET directors_json = '[\"Tim Van Patten\"]', writers_json = '[\"David Benioff\",\"D. B. Weiss\"]' WHERE provider_id = '4'");

        $season = $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        $first = self::at($season, 'Children', 'Metadata', 0);
        self::assertSame([['tag' => 'Tim Van Patten']], self::at($first, 'Director'));
        self::assertSame([['tag' => 'David Benioff'], ['tag' => 'D. B. Weiss']], self::at($first, 'Writer'));
        $second = self::at($season, 'Children', 'Metadata', 1);
        self::assertSame([null, null], [self::at($second, 'Director'), self::at($second, 'Writer')], 'An episode nobody is credited with has no list.');
        self::assertSame(self::at($first, 'Director'), self::at($this->get(self::text($first, 'key')), 'MediaContainer', 'Metadata', 0, 'Director'));
    }

    public function testEveryOrderIsTheOneOrderThereIs(): void
    {
        $plain = $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        foreach (['tmdbAiring', 'tmdbGroup-5f', 'tvdbDvd', 'nonsense'] as $order) {
            self::assertSame($plain, $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE, 'episodeOrder' => $order]), $order);
        }
        $show = $this->matched(['type' => 2, 'filename' => self::FILE]);
        self::assertNull(self::at($show, 'SeasonType'), 'No order is offered.');
        $children = self::text($show, 'key') . '/children';
        self::assertSame($this->get($children), $this->get($children, ['episodeOrder' => 'nonsense']));
    }

    public function testAKeyIsAskedAgainWithoutAFileName(): void
    {
        $show = $this->matched(['type' => 2, 'title' => 'Some Show', 'includeChildren' => 1, 'filename' => self::FILE]);
        self::assertSame([1, 2], [self::at($show, 'Children', 'Metadata', 0, 'index'), self::at($show, 'Children', 'Metadata', 1, 'index')]);
        $key = self::text($show, 'key');

        self::assertSame($show, self::at($this->get($key, ['includeChildren' => '1']), 'MediaContainer', 'Metadata', 0));
        self::assertSame([], self::at($this->get($key . '/extras'), 'MediaContainer', 'Metadata'));
        self::assertSame([], self::at($this->get($key . '/images'), 'MediaContainer', 'Image'));
        $seasons = self::at($this->get($key . '/children'), 'MediaContainer');
        self::assertSame([2, 2], [self::at($seasons, 'totalSize'), self::at($seasons, 'size')]);
        self::assertSame(5, self::at($this->get($key . '/grandchildren'), 'MediaContainer', 'totalSize'));
        $episodes = self::at($this->get(self::text($seasons, 'Metadata', 1, 'key') . '/children', ['X-Plex-Container-Start' => '1', 'X-Plex-Container-Size' => '1']), 'MediaContainer');
        self::assertSame([1, 2, 1, 'TMDB name 5'], [self::at($episodes, 'offset'), self::at($episodes, 'totalSize'), self::at($episodes, 'size'), self::at($episodes, 'Metadata', 0, 'title')]);
        self::assertSame('TMDB name 5', self::at($this->get(self::text($episodes, 'Metadata', 0, 'key')), 'MediaContainer', 'Metadata', 0, 'title'));
    }

    public function testAKeyOutlivesAReplacedAddress(): void
    {
        $show = $this->matched(['type' => 2, 'filename' => self::FILE]);
        $replaced = $this->keyFile->replace();
        self::assertTrue($replaced->isSuccess(), $replaced->getMessage());
        $this->key = $replaced->getValue();

        self::assertSame(self::at($show, 'ratingKey'), self::at($this->get(self::text($show, 'key')), 'MediaContainer', 'Metadata', 0, 'ratingKey'));
    }

    public function testAFileWithADateInItsNameIsMatchedAlone(): void
    {
        $this->episode(1, 2, 9, '/tv/Some Show (2020)/Season 02/Some Show - 2024-05-06.mkv');
        $this->match($this->entryId(1, 2, 9), 'themoviedb', '3');
        $matched = $this->matchDocument(['type' => 4, 'date' => '2024-05-06', 'grandparentTitle' => 'Some Show', 'filename' => 'Some Show (2020)/Season 02/Some Show - 2024-05-06.mkv']);

        self::assertSame([1, 2, 9, 'TMDB name 3'], [count($matched), self::at($matched, 0, 'parentIndex'), self::at($matched, 0, 'index'), self::at($matched, 0, 'title')]);
    }

    /** The request for a file of several episodes is kept with every one of them. */
    public function testAFileOfSeveralEpisodesIsKeptWithEachOfThem(): void
    {
        $file = $this->entryId(1, 2, 2);
        $this->exec('UPDATE media_entry_items SET position = 2 WHERE media_item_id = ' . $file);
        $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (' . $this->entryId(1, 2, 1) . ", {$file}, 1, 1, '" . self::NOW . "')");

        $this->ask('POST', '/library/metadata/matches', [], ['type' => 4, 'filename' => 'Some Show (2020)/Season 02/Some Show - S02E02.mkv']);

        self::assertSame(['Title 1 S02E01-E02'], array_map(static fn(ProviderRequestRow $row): string => $row->item(), $this->kept()));
        self::assertStringContainsString('asked match_episode of title 1 S02E01-E02 and got 200', json_encode($this->spy->entries, JSON_THROW_ON_ERROR));
    }

    /** No document holds an external id, and a show and a season hold no image, which Plex Series gives. */
    public function testNoDocumentHoldsAnExternalIdOrAShowOrSeasonImage(): void
    {
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/still.jpg'");
        $this->exec("UPDATE metadataprovider_volumes SET poster_path = '/season.jpg'");
        $this->exec("UPDATE metadataprovider_titles SET poster_path = '/poster.jpg', backdrop_path = '/backdrop.jpg', tvdb_id = 1111, imdb_id = 'tt0000001'");
        $show = $this->matched(['type' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        $season = $this->matched(['type' => 3, 'index' => 2, 'filename' => self::FILE]);
        $episode = $this->matched(['type' => 4, 'filename' => self::FILE]);
        $text = json_encode([$show, $season, $this->get(self::text($show, 'key')), $episode], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        foreach (['"Guid"', 'tmdb://', 'tvdb://', 'imdb://', 'tt0000001', '/tv/', '.mkv', 'poster', 'backdrop', 'season.jpg'] as $never) {
            self::assertStringNotContainsString($never, $text);
        }
        self::assertStringNotContainsString('thumb', json_encode([$show, $season], JSON_THROW_ON_ERROR));
        self::assertSame([], self::at($this->get(self::text($show, 'key') . '/images'), 'MediaContainer', 'Image'));
        self::assertSame([], self::at($this->get(self::text($season, 'key') . '/images'), 'MediaContainer', 'Image'));
    }

    /**
     * An episode TMDB has a still of is answered with it, as `thumb` and as a `snapshot` image, the
     * way Plex's own example provider gives TMDB's stills, and its pictures list that still alone.
     */
    public function testAnEpisodeIsAnsweredWithTmdbsStill(): void
    {
        $this->exec("UPDATE metadataprovider_entries SET still_path = '/still-4.jpg' WHERE provider_id = '4'");
        $address = 'https://image.tmdb.org/t/p/original/still-4.jpg';

        $season = $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        $first = self::at($season, 'Children', 'Metadata', 0);
        self::assertSame($address, self::at($first, 'thumb'));
        self::assertSame([['type' => 'snapshot', 'url' => $address, 'alt' => 'TMDB name 4']], self::at($first, 'Image'));
        $second = self::at($season, 'Children', 'Metadata', 1);
        self::assertSame([null, null], [self::at($second, 'thumb'), self::at($second, 'Image')], 'An episode without a still has none.');
        self::assertSame($address, self::at($this->matched(['type' => 4, 'filename' => self::FILE]), 'thumb'));

        $images = self::at($this->get(self::text($first, 'key') . '/images'), 'MediaContainer');
        self::assertSame([1, [['type' => 'snapshot', 'url' => $address, 'alt' => 'TMDB name 4']]], [self::at($images, 'size'), self::at($images, 'Image')]);
        self::assertSame([], self::at($this->get(self::text($second, 'key') . '/images'), 'MediaContainer', 'Image'));
        self::assertSame(['nothing_to_add', 'answered'], array_map(static fn(ProviderRequestRow $row): string => $row->outcome->value, array_slice($this->kept(), 0, 2)), 'Newest first.');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function matchesOfNothing(): iterable
    {
        yield 'a title alone' => [['type' => 2, 'title' => 'Some Show', 'year' => 2020]];
        yield 'an id alone' => [['type' => 2, 'title' => 'Some Show', 'guid' => 'tmdb://2222']];
        yield 'a folder that is guessed' => [['type' => 2, 'filename' => 'Some Show (2020)/Season 02/Some Show - S02E08.mkv']];
        yield 'a file name alone' => [['type' => 2, 'filename' => 'Some Show - S02E01.mkv']];
        yield 'a series the app has no text of' => [['type' => 2, 'filename' => 'Other Show/Season 01/Other Show - S01E01.mkv']];
        yield 'a season of nothing' => [['type' => 3, 'index' => 7, 'filename' => self::FILE]];
        yield 'a season with no number' => [['type' => 3, 'filename' => self::FILE]];
        yield 'a season that is no number' => [['type' => 3, 'index' => 'two', 'filename' => self::FILE]];
        yield 'a movie' => [['type' => 1, 'filename' => self::FILE]];
        yield 'music' => [['type' => 8, 'filename' => self::FILE]];
        yield 'no type' => [['filename' => self::FILE]];
        yield 'a file name that is a list' => [['type' => 2, 'filename' => [self::FILE]]];
        yield 'a file name far too long' => [['type' => 2, 'filename' => str_repeat('a/', 3000) . self::FILE]];
        yield 'nothing' => [[]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('matchesOfNothing')]
    public function testAnythingButAKnownFileIsMatchedWithNothing(array $body): void
    {
        self::assertSame([], $this->matchDocument($body));
    }

    public function testAKeyTheAppDidNotMakeAnswersNothing(): void
    {
        foreach (['show-1-' . str_repeat('0', 20), 'season-1-' . str_repeat('0', 20) . '-2', 'show-999-' . str_repeat('0', 20)] as $key) {
            self::assertSame([], self::at($this->get('/library/metadata/' . $key), 'MediaContainer', 'Metadata'), $key);
            self::assertSame([], self::at($this->get('/library/metadata/' . $key . '/children'), 'MediaContainer', 'Metadata'), $key);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function pathsOfNoDocument(): iterable
    {
        yield 'another path' => ['GET', '/settings'];
        yield 'the app\'s API' => ['GET', '/api/v1/tasks'];
        yield 'a climb' => ['GET', '/../settings'];
        yield 'matches by GET' => ['GET', '/library/metadata/matches'];
        yield 'the provider by POST' => ['POST', '/'];
        yield 'an item by POST' => ['POST', '/library/metadata/show-1-' . str_repeat('0', 20)];
        yield 'an item\'s other part' => ['GET', '/library/metadata/show-1-' . str_repeat('0', 20) . '/credits'];
    }

    #[DataProvider('pathsOfNoDocument')]
    public function testNoOtherPathOfTheAddressIsAnswered(string $method, string $path): void
    {
        $response = $this->ask($method, $path);

        self::assertNotNull($response);
        self::assertSame(404, $response->getStatusCode());
    }

    public function testARequestTheGateDidNotAcceptIsAnsweredByNothing(): void
    {
        self::assertNull($this->controller()->answer(new Request('GET', $this->key->path())), 'Not accepted.');
        self::assertNull($this->controller()->answer(new Request('GET', '/plex-provider')));

        $old = $this->key->path();
        self::assertTrue($this->keyFile->replace()->isSuccess());
        $request = new Request('GET', $old);
        $request->acceptSecretPath();
        self::assertNull($this->controller()->answer($request), 'Replaced after the gate let it in.');
    }

    public function testALargeBodyIsRefusedBeforeItIsRead(): void
    {
        $response = $this->ask('POST', '/library/metadata/matches', [], ['filename' => self::FILE, 'type' => 2, 'title' => str_repeat('x', SettingsRegistry::PLEX_PROVIDER_BODY_MAX_BYTES)], SettingsRegistry::PLEX_PROVIDER_BODY_MAX_BYTES + 1);

        self::assertSame(413, $response?->getStatusCode());
    }

    /**
     * A body past the limit takes one request off the allowance as any request does, so a caller
     * that sends nothing but such bodies is refused for its rate like every other caller.
     */
    public function testALargeBodyIsCountedAgainstTheRate(): void
    {
        $this->leaveAllowance(1);
        $large = fn(): ?Response => $this->ask('POST', '/library/metadata/matches', [], ['filename' => self::FILE], SettingsRegistry::PLEX_PROVIDER_BODY_MAX_BYTES + 1);

        self::assertSame([413, 429, 429], [$large()?->getStatusCode(), $large()?->getStatusCode(), $large()?->getStatusCode()]);
    }

    /**
     * A caller that keeps asking past the rate is refused every time, and only the first refusals of
     * a minute are kept as rows and as debug lines, so what a refused request costs stays small.
     */
    public function testOnlyTheFirstRefusalsOfAMinuteAreKept(): void
    {
        $this->leaveAllowance(0);
        $asked = SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE + 40;
        $statuses = array_map(fn(int $i): ?int => $this->ask('GET', '/', ['n' => (string) $i])?->getStatusCode(), range(1, $asked));

        self::assertSame([429], array_values(array_unique($statuses)), 'Every one of them is refused.');
        self::assertCount(SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE, $this->kept(ProviderRequestOutcome::RateLimited));
        $lines = array_filter($this->spy->entries, static fn(array $entry): bool => is_string($entry['message']) && str_starts_with($entry['message'], 'Plex on '));
        self::assertCount(SettingsRegistry::PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE, $lines);
    }

    public function testTooManyRequestsAreRefused(): void
    {
        for ($i = 0; $i < SettingsRegistry::PLEX_PROVIDER_REQUEST_BURST; $i++) {
            self::assertSame(200, $this->ask('GET', '/')?->getStatusCode());
        }
        $refused = $this->ask('GET', '/');

        self::assertSame(429, $refused->getStatusCode());
        self::assertArrayHasKey('Retry-After', $refused->getHeaders());
    }

    /**
     * The answer of every episode reads the seasons sixteen at a time, and the seasons after the
     * read that ran past the time are left out.
     */
    public function testAnAnswerThatTakesTooLongLeavesTheRestOut(): void
    {
        foreach (range(3, 20) as $season) {
            $this->episode(1, $season, 1, "/tv/Some Show (2020)/Season {$season}/Some Show - S{$season}E01.mkv");
            $this->providerEpisode(1, self::TMDB, 'themoviedb', $season, 1, 's' . $season, 'TMDB name of ' . $season, '2024-02-01', '');
            $this->match($this->entryId(1, $season, 1), 'themoviedb', 's' . $season);
        }
        $show = $this->matched(['type' => 2, 'filename' => self::FILE]);
        self::assertSame(23, self::at($this->get(self::text($show, 'key') . '/grandchildren'), 'MediaContainer', 'totalSize'));
        $this->step = SettingsRegistry::PLEX_PROVIDER_ANSWER_SECONDS * 0.6;

        self::assertSame(3 + 2 + 14, self::at($this->get(self::text($show, 'key') . '/grandchildren'), 'MediaContainer', 'totalSize'), 'The first sixteen seasons were read in time.');
    }

    public function testEveryEpisodeOfALongSeriesIsOnOnePageOrAnother(): void
    {
        $this->longSeries();
        $path = self::text($this->matched(['type' => 2, 'filename' => self::FILE]), 'key') . '/grandchildren';

        $last = $this->get($path, ['X-Plex-Container-Start' => '500']);

        self::assertSame([600, 100], [self::at($last, 'MediaContainer', 'totalSize'), self::at($last, 'MediaContainer', 'size')]);
        self::assertSame(9, self::at($last, 'MediaContainer', 'Metadata', 99, 'parentIndex'));
    }

    /**
     * An answer of many episodes takes 1 off the allowance and 1 more for each 25 episodes it was
     * made from, so a caller that asks for every episode of a long series again and again is held
     * to what the answers cost, and a season of fewer than 25 episodes costs what any request does.
     */
    public function testAnAnswerCostsOneMoreForEachTwentyFiveEpisodes(): void
    {
        $this->longSeries();
        $path = self::text($this->matched(['type' => 2, 'filename' => self::FILE]), 'key') . '/grandchildren';
        $this->leaveAllowance(30);

        self::assertSame(600, self::at($this->get($path), 'MediaContainer', 'totalSize'));
        self::assertSame(5, $this->answeredUntilRefused(), '30 less 1 and 24 for 600 episodes.');
    }

    /** A page of a long list costs what the whole list does, because the whole list is read to make it. */
    public function testAPageOfALongListCostsWhatTheWholeListDoes(): void
    {
        $this->longSeries();
        $path = self::text($this->matched(['type' => 2, 'filename' => self::FILE]), 'key') . '/grandchildren';
        $this->leaveAllowance(30);

        self::assertSame(1, self::at($this->get($path, ['X-Plex-Container-Size' => '1']), 'MediaContainer', 'size'));
        self::assertSame(5, $this->answeredUntilRefused());
    }

    public function testASeasonOfFewerThanTwentyFiveEpisodesCostsOne(): void
    {
        foreach (range(3, 24) as $number) {
            $this->episode(1, 2, $number, "/tv/Some Show (2020)/Season 02/Some Show - S02E{$number}.mkv");
            $this->match($this->entryId(1, 2, $number), 'themoviedb', '1');
        }
        $this->leaveAllowance(10);

        $season = $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);

        self::assertCount(24, Cast::toList(self::at($season, 'Children', 'Metadata')));
        self::assertSame(9, $this->answeredUntilRefused());
    }

    public function testTheAnswerIsKeptByNobody(): void
    {
        self::assertSame('no-store', $this->ask('GET', '/')?->getHeaders()['Cache-Control'] ?? '');
    }

    public function testNothingIsWrittenToTheLibrary(): void
    {
        $before = $this->changes();
        $show = $this->matched(['type' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);
        $this->get(self::text($show, 'key') . '/grandchildren');
        $this->matched(['type' => 3, 'index' => 2, 'includeChildren' => 1, 'filename' => self::FILE]);

        // The only rows written are the three requests in runtime.db, kept for the Recent Requests list.
        self::assertSame([$before + 3, 3], [$this->changes(), count($this->kept())]);
    }

    /** Adds seasons 3 to 8 of 99 episodes each and one episode of season 9 to the show, 600 episodes in all. */
    private function longSeries(): void
    {
        foreach (range(3, 8) as $season) {
            foreach (range(1, 99) as $number) {
                $this->episode(1, $season, $number, "/tv/Some Show (2020)/Season 0{$season}/Some Show - S0{$season}E{$number}.mkv");
                $this->match($this->entryId(1, $season, $number), 'themoviedb', '1');
            }
        }
        $this->episode(1, 9, 1, '/tv/Some Show (2020)/Season 09/Some Show - S09E01.mkv');
        $this->match($this->entryId(1, 9, 1), 'themoviedb', '1');
    }

    /** How many plain requests are answered before the first is refused for the rate. */
    private function answeredUntilRefused(): int
    {
        for ($answered = 0; $answered < 100; $answered++) {
            if ($this->ask('GET', '/')?->getStatusCode() === 429) {
                return $answered;
            }
        }

        return $answered;
    }

    private function changes(): int
    {
        return Cast::toInt($this->rows('SELECT total_changes() AS n')[0]['n']);
    }

    /** What a document holds at a path of keys, or null. */
    private static function at(mixed $document, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $document = is_array($document) ? $document[$key] ?? null : null;
        }

        return $document;
    }

    private static function text(mixed $document, string|int ...$keys): string
    {
        return Cast::toString(self::at($document, ...$keys));
    }

    /**
     * The one item a match finds.
     *
     * @param array<string, mixed> $body
     */
    private function matched(array $body): mixed
    {
        $found = $this->matchDocument($body);
        self::assertCount(1, $found);

        return $found[0];
    }

    /**
     * @param array<string, mixed> $body
     * @return list<mixed>
     */
    private function matchDocument(array $body, string $face = ''): array
    {
        $response = $this->ask('POST', $face . '/library/metadata/matches', [], $body);
        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());

        return Cast::toList(self::at($this->document($response), 'MediaContainer', 'Metadata'));
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $response = $this->ask('GET', $path, $query);
        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode(), $path);

        return $this->document($response);
    }

    /** @return array<string, mixed> */
    private function document(Response $response): array
    {
        $document = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return Cast::toStringKeyedArray($document);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     */
    private function ask(string $method, string $path, array $query = [], array $body = [], int $bytes = 0): ?Response
    {
        $request = new Request($method, $this->key->path() . $path, $query, [], \App\Web\Http\RequestBody::ofFields($body, $bytes));
        $request->acceptSecretPath();

        return $this->controller()->answer($request);
    }

    /** Leaves this many requests of the allowance, as a caller that used up the rest does. */
    private function leaveAllowance(int $left): void
    {
        self::assertNotFalse(file_put_contents($this->activityPath, json_encode(['left' => $left, 'at' => 1_000_000.0], JSON_THROW_ON_ERROR)));
    }

    private function controller(): PlexProviderController
    {
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(function (): float {
            $this->seconds += $this->step;

            return $this->seconds;
        });

        return new PlexProviderController($this->keyFile, $this->activity, new PlexProviderAnswers($this->texts(), $this->activity, $clock, new ResultHandler($this->logger)), $this->requests(), PlexProviderCallersFactory::withoutConnections(), new ResultHandler($this->spy));
    }

    private function requests(): ProviderRequestLog
    {
        if (!$this->runtimeMade) {
            self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
            foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
                self::assertTrue($this->db->exec($sql));
            }
            $this->runtimeMade = true;
        }

        return new ProviderRequestLog($this->main, $this->factory, $this->logger);
    }

    /** @return list<ProviderRequestRow> */
    private function kept(?ProviderRequestOutcome $outcome = null): array
    {
        $page = $this->requests()->page('', $outcome, 1, 1000);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        return $page->getValue()['rows'];
    }
}
