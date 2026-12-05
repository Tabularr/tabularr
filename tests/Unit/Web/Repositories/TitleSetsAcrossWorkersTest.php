<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Backup\RestoreSettlement;
use App\Config\SettingsRegistry;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Web\Models\MediaQueryState;
use App\Web\Models\TitleCard;
use App\Web\Models\TitleCardPage;
use App\Web\Repositories\TitleCardRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Sqlite\RowCountingSqliteConnection;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\BuildsPostersViewWorkers;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Pins that the Posters view's set is built once for every web worker: a second worker, and the
 * grid's first block when it lands on another worker than the page, read the set the first one
 * stored and run no statement that matches the library or orders its titles. Each worker is its
 * own connection to one database file and one runtime.db, as FrankenPHP's workers are.
 */
final class TitleSetsAcrossWorkersTest extends LibraryMutationDatabaseTest
{
    use BuildsPostersViewWorkers;
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    private string $root;

    protected function databasePath(): string
    {
        return ($this->root ??= $this->createTemporaryDirectory('title-sets-workers')) . '/tabularr.db';
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->attachRuntimeOf($this->db, $this->root . '/runtime.db');
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies')");
        $this->seedTitle(1, 'Beta', '/m/Beta (2001)', ['kind' => 'movie', 'release_year' => 2001]);
        $this->seedTitle(2, 'alpha', '/m/alpha', ['kind' => 'series', 'release_year' => 2010]);
        $this->seedTitle(3, 'Gamma', '/m/Gamma', ['kind' => 'movie']);
        $this->seedTitle(5, 'Gone', '/m/Gone', ['kind' => 'movie']);
        $this->seedFile(100, 1, '/m/Beta (2001)/beta.mkv');
        $this->seedFile(200, 2, '/m/alpha/s1/a.mkv');
        $this->seedFile(201, 2, '/m/alpha/s2/b.mkv');
        $this->seedFile(300, 3, '/m/Gamma/g.mkv');
        $this->seedFile(500, 5, '/m/Gone/g.mkv');
        $this->exec("UPDATE media_files SET deleted_at = '2026-11-01 00:00:00' WHERE id = 500");
        $this->exec('UPDATE media_files SET library_id = 1, file_size = id');
    }

    protected function tearDown(): void
    {
        $this->closeWorkerConnections();
        parent::tearDown();
    }

    /** A second worker reads the set the first one built and stored, and builds nothing. */
    public function testASecondWorkerReadsTheSetTheFirstOneBuilt(): void
    {
        self::assertSame(['alpha', 'Beta', 'Gamma'], self::names($this->page($this->worker(), self::postersState())));

        $other = $this->otherConnection();
        $page = $this->page($this->worker($other), self::postersState());

        self::assertSame(['alpha', 'Beta', 'Gamma'], self::names($page));
        self::assertSame([3, 4], [$page->totalTitles, $page->totalMatches]);
        self::assertSame([], self::buildStatements($other), 'The second worker matched or ordered the library again.');
    }

    /** The grid's first block, served by another worker than the page, reads the page's set. */
    public function testTheFirstBlockOnAnotherWorkerReadsThePagesSet(): void
    {
        $this->page($this->worker(), self::postersState(2));

        $other = $this->otherConnection();
        $block = self::postersState(2, 2);
        $block->knownTotalRows = 3;

        self::assertSame(['Gamma'], self::names($this->page($this->worker($other), $block)));
        self::assertSame([], self::buildStatements($other), 'The block matched or ordered the library again.');
    }

    /**
     * The page and the grid's first block land on two workers at once, and both find no set. The
     * worker that finds the other building it waits, then reads the set the other one stored, and
     * matches and orders nothing.
     */
    public function testAWorkerThatWaitedForTheOtherWorkersBuildReadsItsSet(): void
    {
        $first = $this->worker();
        $other = $this->otherConnection();
        $second = $this->postersWorker($other, $this->databasePath(), $this->root . '/title-sorts', $this->logger, function () use ($first): void {
            $this->page($first, self::postersState());
        });

        self::assertSame(['alpha', 'Beta', 'Gamma'], self::names($this->page($second, self::postersState())));
        self::assertSame([], self::buildStatements($other), 'The worker that waited matched or ordered the library too.');
    }

    /** Another sort on the other worker orders the matches the first worker stored, and matches nothing. */
    public function testAnotherSortOnTheOtherWorkerOrdersTheStoredMatches(): void
    {
        $this->page($this->worker(), self::postersState());

        $other = $this->otherConnection();
        $bySize = self::postersState();
        $bySize->postersSort = 'file.file_size';

        self::assertSame([1, 3, 2], self::ids($this->page($this->worker($other), $bySize)));
        self::assertSame([], self::statementsReading($other, 'GROUP BY mi_ts.media_title_id'), 'The other worker matched the library again.');
    }

    /** The other direction on the other worker orders the values the first worker stored, and reads none. */
    public function testTheOtherDirectionOnTheOtherWorkerReadsTheStoredValues(): void
    {
        $bySize = self::postersState();
        $bySize->postersSort = 'file.file_size';
        $this->page($this->worker(), $bySize);

        $other = $this->otherConnection();
        $turned = clone $bySize;
        $turned->postersDirection = 'desc';

        self::assertSame([2, 3, 1], self::ids($this->page($this->worker($other), $turned)));
        self::assertSame([], self::statementsReading($other, 'SUM(f.file_size) AS v'), 'The other worker read the sizes again.');
        self::assertSame([], self::statementsReading($other, 'GROUP BY mi_ts.media_title_id'), 'The other worker matched the library again.');
    }

    /** A file that changed after the set was stored makes the next worker build it again, with the change. */
    public function testAChangedFileBuildsTheSetAgainOnAnotherWorker(): void
    {
        $this->page($this->worker(), self::postersState());
        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 500');

        $other = $this->otherConnection();
        self::assertSame(['alpha', 'Beta', 'Gamma', 'Gone'], self::names($this->page($this->worker($other), self::postersState())));
        self::assertNotSame([], self::buildStatements($other));
    }

    /** A stored set is read after a write that changes no table it read, however long ago it was built. */
    public function testAStoredSetOutlivesAWriteThatChangesNoTableItRead(): void
    {
        $this->page($this->worker(), self::postersState());
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + SettingsRegistry::TITLE_SET_BLOCK_SECONDS;

        $other = $this->otherConnection();
        self::assertCount(3, $this->page($this->worker($other), self::postersState())->cards);
        self::assertSame([], self::buildStatements($other));
    }

    /**
     * A block on another worker keeps the stored order after a title was renamed, while no file
     * changed for the stamp's time, as a worker's own set does, and then reads the new name.
     */
    public function testABlockOnAnotherWorkerKeepsTheStoredOrderWhileTheStampHolds(): void
    {
        $this->page($this->worker(), self::postersState());
        $this->exec("UPDATE media_titles SET title = 'zeta' WHERE id = 2");
        $block = self::postersState();
        $block->knownTotalRows = 3;

        $other = $this->otherConnection();
        self::assertSame([2, 1, 3], self::ids($this->page($this->worker($other), $block)));
        self::assertSame([], self::buildStatements($other));

        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS;
        $later = $this->otherConnection();
        self::assertSame([1, 3, 2], self::ids($this->page($this->worker($later), $block)), 'Once the stamp has run out, the block reads the new name.');
    }

    /**
     * A restored backup whose files differ from the replaced database's, though their stamp is the
     * one a stored set was built under, never serves that set: a backup that removed Gamma where the
     * live database brought Gone back advanced the generation as often, and the set the live
     * database stored a moment before the restore still names Gone and Gamma.
     */
    public function testASetStoredBeforeARestoreIsNotServedAfterIt(): void
    {
        $backup = $this->root . '/backup.db';
        self::assertTrue($this->db->exec("VACUUM INTO '" . $backup . "'"), $this->db->lastErrorMsg());
        $copy = new SqliteConnection($backup);
        self::assertTrue($copy->exec("UPDATE media_files SET deleted_at = '2026-11-02 00:00:00' WHERE id = 300"), $copy->lastErrorMsg());
        $copy->close();
        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 500');
        self::assertSame(['alpha', 'Beta', 'Gamma', 'Gone'], self::names($this->page($this->worker(), self::postersState())));
        self::assertSame($this->stampOf($this->databasePath()), $this->stampOf($backup), 'The backup does not share the stamp of the stored set, so the test proves nothing.');

        $floors = RestoreSettlement::floorsOf($this->db);
        self::assertTrue($floors->isSuccess(), $floors->getMessage());
        $settled = RestoreSettlement::settle($backup, $floors->getValue());
        self::assertTrue($settled->isSuccess(), $settled->getMessage());

        $restored = $this->workerConnection($backup, $this->root . '/runtime.db', $this->logger);
        $cards = $this->postersWorker($restored, $backup, $this->root . '/title-sorts', $this->logger);
        self::assertSame(['alpha', 'Beta'], self::names($this->page($cards, self::postersState())), 'The set stored before the restore was served after it.');
    }

    private function stampOf(string $path): int
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $stamp = $db->querySingle("SELECT COALESCE(SUM(generation), 0) + COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0) FROM library_file_generations");
        $db->close();
        self::assertIsInt($stamp);

        return $stamp;
    }

    private function worker(?RowCountingSqliteConnection $db = null): TitleCardRepository
    {
        return $this->postersWorker($db ?? $this->db, $this->databasePath(), $this->root . '/title-sorts', $this->logger);
    }

    private function otherConnection(): RowCountingSqliteConnection
    {
        return $this->workerConnection($this->databasePath(), $this->root . '/runtime.db', $this->logger);
    }

    private function page(TitleCardRepository $cards, MediaQueryState $state): TitleCardPage
    {
        return $this->successValue($cards->fetchPage($state));
    }

    /** @return list<string> */
    private static function names(TitleCardPage $page): array
    {
        return array_map(static fn(TitleCard $card): string => $card->name(), $page->cards);
    }

    /** @return list<int> */
    private static function ids(TitleCardPage $page): array
    {
        return array_map(static fn(TitleCard $card): int => $card->id, $page->cards);
    }
}
