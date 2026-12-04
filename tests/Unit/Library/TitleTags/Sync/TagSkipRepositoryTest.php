<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Sync\TagSkipRepository;
use PHPUnit\Framework\TestCase;

/** The skip key belongs to one connection and compares without case. */
final class TagSkipRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private TagSkipRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new TagSkipRepository($main, $logger, new SqliteRunnerFactory());
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sonarr-one', 'Sonarr One', 'sonarr'), (2, 'sonarr-two', 'Sonarr Two', 'sonarr')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testKindsAreSeparateForCollidingKeysAndDoNotOverwriteAnUnlink(): void
    {
        self::assertTrue($this->repository->markUnlinked(1, 'Same')->isSuccess());
        self::assertTrue($this->repository->markSkipped(1, 'same')->isSuccess());
        self::assertTrue($this->repository->markSkipped(2, 'same')->isSuccess());
        self::assertSame(['same'], array_keys($this->repository->datesFor(1)->getValue()));
        self::assertSame(['same'], array_keys($this->repository->datesFor(2)->getValue()));
        self::assertSame(
            ['unlinked', 'skipped'],
            $this->column('SELECT skip_kind FROM tag_remote_skips ORDER BY connection_id'),
        );

        self::assertTrue($this->repository->remove(1, 'sAmE')->isSuccess());
        self::assertSame([], $this->repository->datesFor(1)->getValue());
        self::assertSame(['same'], array_keys($this->repository->datesFor(2)->getValue()));
    }

    public function testDatesAreKeyedWithoutCaseAndCarryTheSaveTime(): void
    {
        self::assertTrue($this->repository->markUnlinked(1, 'Kids')->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tag_remote_skips SET created_at = '2026-09-20 10:00:00'"));

        self::assertSame(['kids' => '2026-09-20 10:00:00'], $this->repository->datesFor(1)->getValue());
        self::assertSame([], $this->repository->datesFor(2)->getValue());
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        $values = [];
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $values[] = RowCast::string($row[0] ?? null);
        }
        $query->finalize();

        return $values;
    }
}
