<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Identity\PeopleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Locks Phase D: mediainfo people columns route into per-track media_entry_people and an
 * album-level media_title_people rollup, splitting multi-values and peeling annotations.
 */
final class PeopleCreditRouterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private MainDatabase $libraryDb;
    private string $now = '2026-07-23 00:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('people-router');
        $this->libraryDb = $this->createMainDatabase();
        $this->runMigration();

        // Album title. Disc 1  to  track 5 entry, with the file's item linked to that entry.
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Album', '/lib/Artist/Album', 'album', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (50, 5, 1, 5, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES (1, 1, 1, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (50, 1, 1, 1, '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, NULL, '/lib/Artist/Album/05 - Everything.flac', '05 - Everything.flac', 'flac', 100, 1748000000, '{$this->now}')");
    }

    public function testRoutesEntryCreditsWithAnnotationsAndTitleRollup(): void
    {
        $this->seedMusic(
            albumPerformer: 'M2M',
            mbArtist: 'art-m2m',
            performer: 'M2M',
            composer: 'Marion Raven (electric guitar);Marit Larsen (percussion)',
        );

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue());

        // Entry credits: performer M2M + two composers with credit_detail.
        self::assertSame('M2M', $this->scalar("SELECT p.name FROM media_entry_people mep JOIN people p ON p.id = mep.person_id WHERE mep.media_entry_id = 50 AND mep.role_kind = 'performer'"));
        self::assertSame(
            'Marion Raven|electric guitar;Marit Larsen|percussion',
            $this->scalar("SELECT group_concat(p.name || '|' || mep.credit_detail, ';') FROM media_entry_people mep JOIN people p ON p.id = mep.person_id WHERE mep.media_entry_id = 50 AND mep.role_kind = 'composer' ORDER BY mep.sort_order"),
        );

        // Album performer. Title rollup, and the M2M person carries the artist MB id.
        self::assertSame('performer', $this->scalar("SELECT role_kind FROM media_title_people WHERE media_title_id = 1"));
        self::assertSame('art-m2m', $this->scalar("SELECT musicbrainz_artist_id FROM people WHERE name = 'M2M'"));
    }

    public function testBareSlashNameSurvives(): void
    {
        $this->seedMusic(albumPerformer: 'AC/DC', mbArtist: null, performer: 'AC/DC');

        $this->router()->routeForFiles([10])->getValue();

        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM people WHERE name = 'AC/DC'"), 'AC/DC is one person, never split.');
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 50 AND role_kind = 'performer'"));
    }

    /**
     * End-to-end proof that the pipe and backslash delimiters reach the people graph, not just
     * the splitter. Both values are verbatim rows from the reference library.
     */
    public function testSpacedPipeSplitsIntoSeparatePeople(): void
    {
        $this->seedMusic(albumPerformer: 'John Zorn | Bill Laswell', mbArtist: null, performer: 'John Zorn | Bill Laswell');

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue());

        self::assertSame(
            'Bill Laswell;John Zorn',
            $this->scalar("SELECT group_concat(p.name, ';') FROM (SELECT p.name FROM media_entry_people mep JOIN people p ON p.id = mep.person_id WHERE mep.media_entry_id = 50 AND mep.role_kind = 'performer' ORDER BY p.name) p"),
        );
    }

    public function testSpacedBackslashSplitsComposerFromArrangerCredit(): void
    {
        $this->seedMusic(albumPerformer: 'Joe Hisaishi', mbArtist: null, composer: 'Joe Hisaishi \\ Arr. Toshio Mashima');

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue());

        self::assertSame(
            'Arr. Toshio Mashima;Joe Hisaishi',
            $this->scalar("SELECT group_concat(p.name, ';') FROM (SELECT p.name FROM media_entry_people mep JOIN people p ON p.id = mep.person_id WHERE mep.media_entry_id = 50 AND mep.role_kind = 'composer' ORDER BY p.name) p"),
        );
    }

    /** The pipe's `AC/DC` case: a bare pipe belongs to the name. */
    public function testBarePipeNameSurvives(): void
    {
        $this->seedMusic(albumPerformer: 'M|A|R|R|S', mbArtist: null, performer: 'M|A|R|R|S');

        $this->router()->routeForFiles([10])->getValue();

        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM people WHERE name = 'M|A|R|R|S'"), 'M|A|R|R|S is one person, never split.');
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 50 AND role_kind = 'performer'"));
    }

    public function testDoesNotDuplicateAcrossRoles(): void
    {
        $this->seedMusic(albumPerformer: 'M2M', mbArtist: null, producer: 'EastWest Japan / Jimmy Bralower');

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue());
        self::assertSame('2', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 50 AND role_kind = 'producer'"));
    }

    public function testIsIdempotent(): void
    {
        $this->seedMusic(albumPerformer: 'M2M', mbArtist: 'art-m2m', composer: 'Marit Larsen');

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue());
        // Second run: the entry already has credits, so the candidate predicate excludes it.
        self::assertSame(0, $this->router()->routeForFiles([10])->getValue());
        self::assertSame(0, $this->router()->sweepAll()->getValue());
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 50 AND role_kind = 'composer'"));
    }

    public function testWholeLibrarySweepRoutesEveryCandidateAcrossBatches(): void
    {
        // The setUp file (id 10) plus two more candidates, each its own item/entry/file. With
        // a batch size of 1 the keyset sweep spans multiple fetches; all three must route.
        $this->seedMusic(albumPerformer: 'M2M', mbArtist: null, performer: 'M2M');
        $this->seedCandidate(itemId: 2, entryId: 60, fileId: 20, performer: 'Marit Larsen');
        $this->seedCandidate(itemId: 3, entryId: 70, fileId: 30, performer: 'Marion Raven');

        self::assertSame(3, $this->routerWithBatchSize(1)->sweepAll()->getValue(), 'Every candidate across all batches is routed.');
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 60 AND role_kind = 'performer'"));
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 70 AND role_kind = 'performer'"));
    }

    /**
     * An album ripped to one file is linked to every track its cue sheet lists, and the file's tags
     * are the credits of each of them, so every track is credited, as a rebuild of the credits does.
     */
    public function testAFileOfAWholeAlbumCreditsEachOfItsTracks(): void
    {
        $this->seedMusic(albumPerformer: 'M2M', performer: 'M2M', composer: 'Marion Raven');
        $db = $this->libraryDb->getDb();
        foreach ([60 => 2, 70 => 3] as $entryId => $position) {
            $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entryId}, 5, 1, {$entryId}, '{$this->now}', '{$this->now}')");
            $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, 1, 1, {$position}, '{$this->now}')");
        }

        self::assertSame(1, $this->router()->routeForFiles([10])->getValue(), 'One file was read.');
        $credits = "SELECT group_concat(media_entry_id || ' ' || role_kind || ' ' || name, ', ') FROM (SELECT mep.media_entry_id, mep.role_kind, p.name FROM media_entry_people mep JOIN people p ON p.id = mep.person_id ORDER BY 1, 2)";
        $each = '50 composer Marion Raven, 50 performer M2M, 60 composer Marion Raven, 60 performer M2M, 70 composer Marion Raven, 70 performer M2M';
        self::assertSame($each, $this->scalar($credits));

        self::assertSame(0, $this->router()->sweepAll()->getValue(), 'A file whose every track is credited is read no more.');

        // A track that an earlier version left without credits gets them, and the others keep theirs.
        $db->exec('DELETE FROM media_entry_people WHERE media_entry_id = 70');
        self::assertSame(1, $this->router()->sweepAll()->getValue());
        self::assertSame($each, $this->scalar($credits));
    }

    /**
     * The inline path normalizes the id list it is handed before it queries.
     *
     * `array_values(array_unique(array_filter(array_map('intval', $ids), fn => $id > 0)))`
     * (`:146`) is four transforms on one line and every one of them escaped, because the
     * only caller in the suite passes a single clean id. The list arrives from a scan's
     * touched-file ledger, where a repeated id and a zero are both ordinary.
     */
    public function testRouteForFilesNormalizesTheIdListItIsHanded(): void
    {
        $this->seedMusic(albumPerformer: 'M2M', mbArtist: null, performer: 'M2M');

        self::assertSame(1, $this->router()->routeForFiles([10, 10, 0, -1])->getValue(), 'Duplicates and non-positive ids drop out.');
        self::assertSame('1', $this->scalar("SELECT COUNT(*) FROM media_entry_people WHERE media_entry_id = 50 AND role_kind = 'performer'"));

        $empty = $this->router()->routeForFiles([0, -3]);
        self::assertTrue($empty->isSuccess());
        self::assertSame(0, $empty->getValue());
        self::assertSame('No file IDs to route.', $empty->getMessage(), 'An all-invalid list short-circuits before any query.');
    }

    // Helpers

    /** A full album track candidate: its own item, entry, file and a people-tagged music row. */
    private function seedCandidate(int $itemId, int $entryId, int $fileId, string $performer): void
    {
        $db = $this->libraryDb->getDb();
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entryId}, 5, 1, {$entryId}, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ({$itemId}, 1, {$itemId}, '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$itemId}, 1, 1, '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$fileId}, {$itemId}, NULL, '/lib/Artist/Album/{$fileId}.flac', '{$fileId}.flac', 'flac', 100, 1748000000, '{$this->now}')");
        $db->exec(
            "INSERT INTO mediainfo_music_tags (media_file_id, track_position, performer, created_at, updated_at)
             VALUES ({$fileId}, {$entryId}, '" . $db->escapeString($performer) . "', '{$this->now}', '{$this->now}')",
        );
    }

    private function seedMusic(
        ?string $albumPerformer = null,
        ?string $mbArtist = null,
        ?string $performer = null,
        ?string $composer = null,
        ?string $producer = null,
    ): void {
        $db = $this->libraryDb->getDb();
        $q = static fn(?string $v): string => $v === null ? 'NULL' : "'" . $db->escapeString($v) . "'";
        $db->exec(
            "INSERT INTO mediainfo_music_tags (media_file_id, track_position, album_performer, musicbrainz_album_artist_id, performer, composer, producer, created_at, updated_at)
             VALUES (10, 5, {$q($albumPerformer)}, {$q($mbArtist)}, {$q($performer)}, {$q($composer)}, {$q($producer)}, '{$this->now}', '{$this->now}')",
        );
    }

    private function router(): PeopleCreditRouter
    {
        // No batch-size argument: exercises the production default.
        return $this->buildRouter(null);
    }

    private function routerWithBatchSize(int $batchSize): PeopleCreditRouter
    {
        return $this->buildRouter($batchSize);
    }

    private function buildRouter(?int $batchSize): PeopleCreditRouter
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());

        $deps = [
            $this->libraryDb,
            $factory,
            new MediaWriteTransaction($this->libraryDb, $logger, $factory),
            new PeopleRepository($this->libraryDb, $factory, $logger),
            $logger,
        ];

        return $batchSize === null
            ? new PeopleCreditRouter(...$deps)
            : new PeopleCreditRouter(...$deps, sweepBatchSize: $batchSize);
    }

    private function scalar(string $sql): string
    {
        return Cast::toString($this->libraryDb->getDb()->querySingle($sql));
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
