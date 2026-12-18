<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\ScanOwedTitleReadRepository;
use App\Library\Scanner\ScanOwedTitleReads;
use App\Library\Scanner\ScanState;
use App\Library\ValueObjects\ScanScope;
use PHPUnit\Framework\TestCase;

/**
 * The titles Read Missing MediaInfo changed after the scan that found them are read by the next
 * Library Scan over them: the scan enters them in its changed-title ledger for the files that
 * changed them, ends them once it finished, and keeps one written again while it ran.
 */
final class ScanOwedTitleReadsTest extends TestCase
{
    private SqliteConnection $db;

    private ScanOwedTitleReads $owed;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL)');
        $this->db->exec("INSERT INTO media_titles VALUES (1, '/m/Music/3OH!3/NEED'), (2, '/m/Music/Flume/Palaces'), (3, '/m/Movies/Heat (1995)'), (4, '')");
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->owed = new ScanOwedTitleReads(
            new ScanOwedTitleReadRepository($database, $logger, new SqliteRunnerFactory(), new OwedWorkLedger($database, $logger, new SqliteRunnerFactory())),
            new ResultHandler($logger),
            $logger,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAScanOverTheOwedTitlesReadsThemForTheirFilesAlone(): void
    {
        $this->owed->owe([1, 2, 4, 99], FileTypeService::CATEGORY_AUDIO);

        $state = new ScanState();
        $take = $this->owed->takeInto($state, new ScanScope(directories: ['/m/Music/3OH!3']));

        self::assertSame(['/m/Music/3OH!3/NEED'], $take->titlePaths);
        self::assertSame(['/m/Music/3OH!3/NEED'], $state->getChangedTitlePaths());
        self::assertSame(['/m/Music/3OH!3/NEED'], $state->changedTitlePathsReading([FileTypeService::CATEGORY_AUDIO]));
        self::assertSame([], $state->changedTitlePathsReading([FileTypeService::CATEGORY_VIDEO]), 'a source that reads only videos does not read the album');
    }

    public function testAScanOfEveryLibraryTakesEveryOwedTitleAndEndsThemOnceItFinished(): void
    {
        $this->owed->owe([1, 2], FileTypeService::CATEGORY_AUDIO);

        $take = $this->owed->takeInto(new ScanState(), new ScanScope(coversEveryLibrary: true));
        self::assertSame(['/m/Music/3OH!3/NEED', '/m/Music/Flume/Palaces'], $take->titlePaths);
        self::assertSame(2, $this->rows(), 'a scan that stops before it finishes leaves them for the next');

        $this->owed->settle($take);
        self::assertSame(0, $this->rows());
    }

    public function testATitleOwedAgainWhileAScanRanIsKeptForTheNext(): void
    {
        $this->owed->owe([1, 2], FileTypeService::CATEGORY_AUDIO);
        $take = $this->owed->takeInto(new ScanState(), new ScanScope(coversEveryLibrary: true));
        $this->owed->owe([2], FileTypeService::CATEGORY_AUDIO);

        $this->owed->settle($take);

        self::assertSame(1, $this->rows());
        self::assertSame('/m/Music/Flume/Palaces', $this->db->querySingle('SELECT subject_path FROM scan_owed_work_items'));
    }

    public function testATitleOwedForFilesOfTwoCategoriesIsReadByEverySource(): void
    {
        $this->owed->owe([3], FileTypeService::CATEGORY_AUDIO);
        $this->owed->owe([3], FileTypeService::CATEGORY_VIDEO);

        $state = new ScanState();
        $this->owed->takeInto($state, new ScanScope(files: ['/m/Movies/Heat (1995)/Heat.mkv']));

        self::assertSame(['/m/Movies/Heat (1995)'], $state->changedTitlePathsReading([FileTypeService::CATEGORY_SUBTITLE]));
    }

    /**
     * A scan that ends its owed title reads seeks each title by the ledger's whole key, as the table it
     * replaced sought each by its path, rather than reading every owed title read once for each 400 titles.
     */
    public function testEndingTheReadsSeeksEachTitleByTheWholeKey(): void
    {
        $this->db->exec('BEGIN');
        for ($title = 10; $title < 3010; $title++) {
            $this->db->exec("INSERT INTO media_titles VALUES ($title, '/m/Series/Show $title')");
        }
        // The ledger holds the fetches metadata providers owe beside the title reads, one per title.
        $this->db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
            INSERT INTO scan_owed_work_items (reason, source, subject_id, written_at, written_seq) SELECT 'provider-fetch', CAST(1 + i % 3 AS TEXT), i, '2026-12-18 00:00:00', 1 FROM n");
        $this->db->exec('COMMIT');
        $this->owed->owe(range(10, 3009), FileTypeService::CATEGORY_AUDIO);
        $this->db->exec('ANALYZE');
        $take = $this->owed->takeInto(new ScanState(), new ScanScope(directories: ['/m/Series/Show 10']));

        [, $statements] = $this->db->recordingStatements(fn() => $this->owed->settle($take));

        $deletes = array_values(array_filter($statements, static fn(string $sql): bool => str_starts_with(ltrim($sql), 'DELETE FROM scan_owed_work_items')));
        self::assertNotSame([], $deletes);
        foreach ($deletes as $delete) {
            $plan = $this->plan($delete);
            self::assertStringContainsString('subject_path=?', $plan, $plan);
        }
    }

    private function plan(string $sql): string
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        $plan = '';
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan .= RowCast::string($row['detail'] ?? null) . "\n";
        }

        return $plan;
    }

    public function testNothingOwedTakesNothing(): void
    {
        $state = new ScanState();

        self::assertSame([], $this->owed->takeInto($state, new ScanScope(coversEveryLibrary: true))->titlePaths);
        self::assertSame([], $state->getChangedTitlePaths());
    }

    private function rows(): int
    {
        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items'));
    }
}
