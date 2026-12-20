<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager;

use App\Config\Config;
use App\Config\Model\NamingFormat;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Services\SonarrSeriesTypes;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SeriesNamingFormat;
use App\MediaManager\MediaManagerSeriesTypeSource;
use App\MediaManager\MediaManagerSeriesTypeSources;
use App\MediaManager\SeriesTypes\HeldSeriesType;
use App\MediaManager\SeriesTypes\SeriesTypeRepository;
use App\MediaManager\SeriesTypes\SeriesTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * The type Sonarr gives each series, over the real schema: which Sonarr answers for a folder, when
 * a type is still to be read, how the types fill in, and which format a file's name follows.
 *
 * Library path `/tv` belongs to the Sonarr with the ID 10 and `/tv4k` to the one with the ID 20,
 * while no media manager is set for `/loose`.
 */
final class SeriesTypesDatabaseTest extends LibraryMutationDatabaseTest
{
    private SeriesTypeRepository $stored;

    /** @var list<string> What Sonarr was asked. */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type, api_key) VALUES (10, 'hd', 'HD', 'sonarr', 'key'), (20, 'uhd', 'UHD', 'sonarr', 'key'), (30, 'films', 'Films', 'radarr', 'key')");
        $this->exec("INSERT INTO libraries (id, name, kind) VALUES (1, 'TV', 'library')");
        $this->exec("INSERT INTO library_paths (library_id, path, media_manager_connection_id) VALUES (1, '/tv', 10), (1, '/tv4k', 20), (1, '/loose', NULL)");
        $this->stored = new SeriesTypeRepository($this->main, $this->logger, $this->factory);
    }

    /** @param array<int, string|null> $types The type each connection's row holds. */
    private function series(int $id, string $path, array $types, string $kind = 'series'): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, 'Show $id', '$path', '$kind', 'now', 'now')");
        foreach ($types as $connection => $type) {
            $value = $type === null ? 'NULL' : "'$type'";
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, series_type, created_at, updated_at) VALUES ($id, $connection, 'sonarr', '" . ($id * 100) . "', $value, 'now', 'now')");
        }
    }

    private function heldAt(string $path): ?HeldSeriesType
    {
        return self::assertSucceeded($this->stored->heldAt($path));
    }

    /** The Sonarr whose library path holds the folder answers for it, when two hold the series with different types. */
    public function testTheSonarrWhoseRootFolderHoldsTheFolderAnswers(): void
    {
        $this->series(1, '/tv/Show', [10 => 'daily', 20 => 'anime']);
        $this->series(2, '/tv4k/Show', [10 => 'daily', 20 => 'anime']);
        $this->series(3, '/loose/Show', [10 => 'daily', 20 => 'anime']);

        self::assertEquals(new HeldSeriesType(1, true, 10, SonarrSeriesType::Daily, true), $this->heldAt('/tv/Show'));
        self::assertEquals(new HeldSeriesType(2, true, 20, SonarrSeriesType::Anime, true), $this->heldAt('/tv4k/Show'));
        self::assertEquals(new HeldSeriesType(3, true, 10, SonarrSeriesType::Daily, true), $this->heldAt('/loose/Show'), 'the Sonarr of the longest standing, where no library path names one');
    }

    /** A type is owed while the folder's own Sonarr gave none, whatever another Sonarr says. */
    public function testATypeIsOwedUntilTheFoldersOwnSonarrGaveOne(): void
    {
        $this->series(1, '/tv/Not Filled', [10 => null, 20 => 'anime']);
        $this->series(3, '/tv/Not Synced', []);
        $this->series(4, '/tv/Asked Before', []);
        $this->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (4, 'now')");
        $this->series(5, '/loose/By Hand', []);
        $this->series(6, '/tv/Film', [], 'movie');

        self::assertTrue($this->heldAt('/tv/Not Filled')?->isOwed());
        self::assertTrue($this->heldAt('/tv/Not Synced')?->isOwed());
        self::assertEquals(new HeldSeriesType(4, false, 0, null, false), $this->heldAt('/tv/Asked Before'));
        self::assertEquals(new HeldSeriesType(5, false, 0, null, false), $this->heldAt('/loose/By Hand'));
        self::assertNull($this->heldAt('/tv/Film'));
        self::assertNull($this->heldAt('/tv/Nowhere'));
    }

    /**
     * The record of a series its Sonarr lost keeps the type it had, for adding it back, and has no ID
     * there. The maintenance run does not ask its Sonarr about it every day, and only a rename of one of
     * its files does.
     */
    public function testASeriesItsSonarrLostOwesNoTypeToTheMaintenanceRun(): void
    {
        $this->series(1, '/tv/Lost', [10 => 'daily']);
        $this->series(2, '/tv/Lost Before', [10 => null]);
        $this->exec('UPDATE mediamanager_titles SET remote_id = NULL');

        self::assertEquals(new HeldSeriesType(1, true, 10, null, false), $this->heldAt('/tv/Lost'));
        self::assertEquals(new HeldSeriesType(2, true, 10, null, false), $this->heldAt('/tv/Lost Before'));
        self::assertSame([], self::assertSucceeded($this->stored->connectionsOwingTypes()));
    }

    /**
     * A series Sonarr lost can be back in it before the next sync says so, as Add Titles Back to Media
     * Manager leaves it, so its Sonarr is asked before a file is named. Standard is its type only when
     * Sonarr still does not hold it.
     */
    public function testASeriesThatIsBackInSonarrIsAskedAboutBeforeASyncKnows(): void
    {
        $this->series(1, '/tv/Back', [10 => 'daily']);
        $this->exec('UPDATE mediamanager_titles SET remote_id = NULL');

        self::assertSame(SonarrSeriesType::Daily, self::assertSucceeded($this->types(Result::successWithObject(SonarrSeriesType::Daily))->of('/tv/Back')));
        self::assertSame(SonarrSeriesType::Standard, self::assertSucceeded($this->types(Result::noOp('HD holds no such series.'))->of('/tv/Back')));
        self::assertTrue($this->types(Result::dependencyFailure('HD did not answer.'))->of('/tv/Back')->isFailure());

        $this->series(2, '/loose/No Longer There', [10 => 'daily']);
        $this->exec('UPDATE mediamanager_titles SET remote_id = NULL');
        self::assertEquals(new HeldSeriesType(2, false, 0, null, false), $this->heldAt('/loose/No Longer There'), 'No library path of a Sonarr holds this folder, so there is none to ask.');
    }

    /** A Sonarr that is turned off answers for nothing, so its series has no manager. */
    public function testASonarrThatIsOffAnswersForNothing(): void
    {
        $this->series(1, '/tv/Show', [10 => 'daily']);
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 10');

        self::assertFalse($this->heldAt('/tv/Show')?->managed);
    }

    /** A series whose type is not known is read from Sonarr, stored, and not asked about again. */
    public function testATypeThatIsNotKnownIsReadFromSonarrAndKept(): void
    {
        $this->series(1, '/tv/Show', [10 => null]);
        $types = $this->types(Result::successWithObject(SonarrSeriesType::Anime));

        $read = [self::assertSucceeded($types->of('/tv/Show')), self::assertSucceeded($types->of('/tv/Show'))];

        self::assertSame([SonarrSeriesType::Anime, SonarrSeriesType::Anime], $read);
        self::assertSame(['/tv/Show'], $this->asked);
        self::assertSame('anime', $this->db->querySingle('SELECT series_type FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** No type is guessed while Sonarr does not answer, and a series no Sonarr ever held is Standard. */
    public function testNoTypeIsGuessedWhileSonarrDoesNotAnswer(): void
    {
        $this->series(1, '/tv/Show', [10 => null]);
        $this->series(2, '/loose/By Hand', []);
        $this->series(3, '/tv/Not In Sonarr', []);

        self::assertTrue($this->types(Result::dependencyFailure('HD did not answer.'))->of('/tv/Show')->isFailure());
        self::assertSame(SonarrSeriesType::Standard, self::assertSucceeded($this->types(Result::noOp('HD holds no such series.'))->of('/tv/Not In Sonarr')));
        $this->asked = [];
        self::assertSame(SonarrSeriesType::Standard, self::assertSucceeded($this->types(Result::dependencyFailure('not asked'))->of('/loose/By Hand')));
        self::assertSame([], $this->asked);
    }

    /**
     * The library says Sonarr manages the series, and Sonarr does not find its folder, as after a
     * folder moved or with a wrong path mapping. Standard would be a guess that renames a daily or an
     * anime file with the wrong format.
     */
    public function testASeriesItsSonarrDoesNotFindHasNoTypeRatherThanStandard(): void
    {
        $this->series(1, '/tv/Moved Away', [10 => null]);

        $read = $this->types(Result::noOp('HD holds no series at this folder.'))->of('/tv/Moved Away');

        self::assertTrue($read->isFailure());
        self::assertStringContainsString('Scan & Update', $read->getMessage());
        self::assertNull($this->db->querySingle('SELECT series_type FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A Sonarr that answers an empty list or part of one, as one that is still starting may, is asked again. */
    public function testTypesComeInByThemselvesAfterASonarrAnsweredTooLittle(): void
    {
        $this->series(1, '/tv/One', [10 => null]);
        $this->series(2, '/tv/Two', [10 => null]);
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class));
        $filled = [];
        foreach ([[], [100 => SonarrSeriesType::Daily], [100 => SonarrSeriesType::Daily, 200 => SonarrSeriesType::Anime]] as $answer) {
            $filled[] = self::assertSucceeded($this->types(all: Result::successWithArray($answer))->fillOwed($reach, $reach->notRead(), $reach->notRead()));
        }

        self::assertSame([0, 1, 1], $filled);

        self::assertSame(['daily', 'anime'], array_column($this->rows('SELECT series_type FROM mediamanager_titles ORDER BY media_title_id'), 'series_type'));
    }

    /** The types fill in with one request to each Sonarr that owes any, and a Sonarr that owes none is not asked. */
    public function testTheTypesFillInWithOneRequestToEachSonarr(): void
    {
        $this->series(1, '/tv/One', [10 => null]);
        $this->series(2, '/tv/Two', [10 => null]);
        $this->series(3, '/tv/Changed Since', [10 => 'standard']);
        $this->series(5, '/tv4k/Known', [20 => 'daily']);
        $types = $this->types(all: Result::successWithArray([100 => SonarrSeriesType::Anime, 200 => SonarrSeriesType::Daily, 300 => SonarrSeriesType::Anime, 500 => SonarrSeriesType::Standard]));
        $notRead = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class));

        self::assertSame(2, self::assertSucceeded($types->fillOwed($notRead, $notRead->notRead(), $notRead->notRead())));
        self::assertSame(['anime', 'daily', 'standard', 'daily'], array_column($this->rows('SELECT series_type FROM mediamanager_titles ORDER BY media_title_id'), 'series_type'));
        self::assertSame(0, self::assertSucceeded($types->fillOwed($notRead, $notRead->notRead(), $notRead->notRead())));
        self::assertSame(['all of HD'], $this->asked);
    }

    /** A Sonarr that is unavailable or does not answer leaves its types to the next run and fails nothing. */
    public function testASonarrThatDoesNotAnswerLeavesItsTypesOwed(): void
    {
        $this->series(1, '/tv/One', [10 => null]);
        $this->series(2, '/tv4k/Two', [20 => null]);
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'uhd' => new ConnectionOutage('2026-12-09 15:14:00', 'UHD did not answer.'),
        ]);
        $notRead = $reach->notRead();

        $types = $this->types(all: Result::dependencyFailure('Could not read the types.')->withFailureReason(ConnectionFailure::Refused));

        self::assertSame(0, self::assertSucceeded($types->fillOwed($reach, $notRead, $reach->notRead())));
        self::assertSame(['all of HD'], $this->asked);
        self::assertTrue($notRead->has('hd'));
        self::assertTrue($notRead->has('uhd'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_titles WHERE series_type IS NULL'));
    }

    /** @return iterable<string, array{string, ?NamingFormat}> */
    public static function names(): iterable
    {
        yield 'a standard episode' => ['/tv/Standard/Season 01/Show - S01E01 - A.mkv', NamingFormat::StandardEpisode];
        yield 'a daily episode named by its date' => ['/tv/Daily/Season 2024/Show - 2024-03-15 - A.mkv', NamingFormat::DailyEpisode];
        yield 'a daily episode named by its number' => ['/tv/Daily/Season 2024/Show - S2024E07 - A.mkv', NamingFormat::DailyEpisode];
        yield 'a special of a daily series' => ['/tv/Daily/Specials/Show - S00E01 - A.mkv', NamingFormat::StandardEpisode];
        yield 'an anime episode with an absolute number' => ['/tv/Anime/Season 01/Show - S01E01 - 001 - A.mkv', NamingFormat::AnimeEpisode];
        yield 'an anime name of absolute numbers alone' => ['/tv/Anime/Season 01/Show - 001 - A.mkv', NamingFormat::AnimeEpisode];
        yield 'two anime episodes with absolute numbers' => ['/tv/Anime/Season 01/Show - S01E01-E02 - A.mkv', NamingFormat::AnimeEpisode];
        yield 'two anime episodes one of which has none' => ['/tv/Anime/Season 01/Show - S01E02-E03 - A.mkv', NamingFormat::StandardEpisode];
        yield 'an anime special' => ['/tv/Anime/Specials/Show - S00E01 - A.mkv', NamingFormat::StandardEpisode];
        yield 'an episode Sonarr holds without a number, though the library has one' => ['/tv/Anime/Season 01/Show - S01E03 - A.mkv', NamingFormat::StandardEpisode];
        yield 'a series whose type is not known' => ['/tv/Owed/Season 01/Show - S01E01 - A.mkv', NamingFormat::StandardEpisode];
        yield 'a series no Sonarr manages, named by its date' => ['/loose/By Hand/Show - 2024-03-15 - A.mkv', NamingFormat::StandardEpisode];
        yield 'a movie' => ['/tv/Film/Film (2020).mkv', null];
        yield 'a file outside every title' => ['/elsewhere.mkv', null];
    }

    #[DataProvider('names')]
    public function testAFilesNameFollowsTheFormatOfItsSeries(string $path, ?NamingFormat $expected): void
    {
        $this->series(1, '/tv/Standard', [10 => 'standard']);
        $this->series(2, '/tv/Daily', [10 => 'daily']);
        $this->series(3, '/tv/Anime', [10 => 'anime']);
        $this->series(4, '/tv/Owed', [10 => null]);
        $this->series(5, '/loose/By Hand', []);
        $this->series(6, '/tv/Film', [], 'movie');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 3, 1, 'now', 'now'), (2, 3, 0, 'now', 'now')");
        $this->exec("INSERT INTO media_entries (id, media_title_id, media_volume_id, number, absolute_number, created_at, updated_at) VALUES
            (1, 3, 1, 1, NULL, 'now', 'now'), (2, 3, 1, 2, 2, 'now', 'now'), (3, 3, 1, 3, 3, 'now', 'now'), (4, 3, 2, 1, NULL, 'now', 'now')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, absolute_number, created_at, updated_at) VALUES
            (1, 10, 'sonarr', 1, 'now', 'now'), (3, 10, 'sonarr', NULL, 'now', 'now'), (4, 10, 'sonarr', NULL, 'now', 'now')");
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => implode('/', array_slice(explode('/', $path), 0, 3)) === $path ? '' : implode('/', array_slice(explode('/', $path), 0, 3)));

        self::assertSame($expected, new SeriesNamingFormat($paths, $this->stored, new ResultHandler($this->logger))->formatOf($path));
    }

    /**
     * @param Result<SonarrSeriesType>|null $one What Sonarr answers for one series.
     * @param Result<array<int, SonarrSeriesType>>|null $all What it answers for every series.
     */
    private function types(?Result $one = null, ?Result $all = null): SeriesTypes
    {
        $source = self::createStub(MediaManagerSeriesTypeSource::class);
        $source->method('typeOfSeries')->willReturnCallback(function (string $path) use ($one): Result {
            $this->asked[] = $path;

            return $one ?? Result::noOp('not asked');
        });
        $source->method('typesOfAllSeries')->willReturnCallback(function (Connection $connection) use ($all): Result {
            $this->asked[] = 'all of ' . $connection->name;

            return $all ?? Result::successWithArray([]);
        });
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): Connection => new Connection((string) $id, strtoupper((string) $id), 'sonarr', true, '127.0.0.1', 8989, false, '', 'key', ''));

        return new SeriesTypes($this->stored, new MediaManagerSeriesTypeSources(MediaManagerPorts::keyedLike(SonarrSeriesTypes::class, $source)), MediaManagerPorts::router($this->logger), $registry, new ResultHandler($this->logger));
    }
}
