<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V329SearchMatchDatesLeaveTheTitle;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\OwedTablesBeforeTheLedger;

/**
 * Pins which titles the update owes a merge for a release date a search match gave: a title that
 * holds a date and that a search match holds a date for, and no other.
 *
 * Title 1 holds a search match's date, title 2 a confirmed match's, title 3 no date beside a search
 * match, title 4 a date and a search match with none, and title 5 is owed a merge already.
 */
final class V329SearchMatchDatesLeaveTheTitleTest extends TestCase
{
    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        // The step was written against the owed tables V363 later moved into the owed work ledger.
        OwedTablesBeforeTheLedger::create($this->db);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'tmdb', 'TMDB', 'themoviedb')");
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$id}, '/m/{$id}', 'now', 'now')");
        }
        $this->exec("INSERT INTO media_title_details (media_title_id, release_date) VALUES (1, '2023-08-14'), (2, '2020-01-01'), (3, NULL), (4, '2019-02-02'), (5, '2018-03-03')");
        foreach ([1 => ['search', "'2023-08-14'"], 2 => ['user', "'2020-01-01'"], 3 => ['search', "'2017-08-20'"], 4 => ['search', 'NULL'], 5 => ['search', "'2018-03-03'"]] as $id => [$kind, $date]) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, release_date, created_at, updated_at)
                VALUES ({$id}, 1, 'themoviedb', '{$id}', '{$kind}', {$date}, 'now', 'now')");
        }
        $this->exec("INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went) VALUES (5, '2026-01-01 00:00:00', 3, 1)");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testOwesAPlainMergeToEachTitleThatHoldsASearchMatchsDate(): void
    {
        $step = new V329SearchMatchDatesLeaveTheTitle();
        self::assertSame(329, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            // Title 5 keeps the debt it had, which a merge after a source left repays.
            self::assertSame([[1, 1, 0], [5, 3, 1]], $this->owed(), "Run {$run}");
        }
        self::assertSame([['2023-08-14'], ['2020-01-01'], [null], ['2019-02-02'], ['2018-03-03']], $this->rows('SELECT release_date FROM media_title_details ORDER BY media_title_id'), 'The step changes no date; the merge does.');
    }

    /** A title with no details row gets an empty one, as a new title gets one, and a second run adds none. */
    public function testGivesEveryTitleADetailsRow(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (6, '/m/6', 'now', 'now'), (7, '/m/7', 'now', 'now')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, year, release_date, created_at, updated_at)
            VALUES (6, 1, 'themoviedb', '6', 'search', 2011, '2011-03-01', 'now', 'now')");
        $step = new V329SearchMatchDatesLeaveTheTitle();
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            self::assertSame([[1], [2], [3], [4], [5], [6], [7]], $this->rows('SELECT media_title_id FROM media_title_details ORDER BY media_title_id'), "Run {$run}");
        }
        self::assertSame([[null], [null]], $this->rows('SELECT release_date FROM media_title_details WHERE media_title_id IN (6, 7) ORDER BY media_title_id'), 'An empty row holds no value.');
    }

    public function testAFailureOwesNothing(): void
    {
        $this->db->failNext('exec', 'INSERT INTO media_title_owed_merges');

        $result = (new V329SearchMatchDatesLeaveTheTitle())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertSame([[5, 3, 1]], $this->owed());
    }

    /** @return list<list<int>> */
    private function owed(): array
    {
        return array_map(
            static fn(array $row): array => array_map(RowCast::int(...), $row),
            $this->rows('SELECT media_title_id, generation, data_went FROM media_title_owed_merges ORDER BY media_title_id'),
        );
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
