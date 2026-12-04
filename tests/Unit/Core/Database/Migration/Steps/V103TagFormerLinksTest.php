<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V103TagFormerLinks;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V103 adds `tag_former_links`, one tag per connection and remote name without case, which
 * goes with its tag. The v102 shape comes from the v81 fixture walked through the real steps.
 */
final class V103TagFormerLinksTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 103) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES (1, 'sonarr', 'Sonarr', 'sonarr_main')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'subs', 'Waiting For Subs', 'waiting for subs', 0, '{$now}', '{$now}'),
            (2, 'kids', 'Kids', 'kids', 0, '{$now}', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredAndThree(): void
    {
        self::assertSame(103, (new V103TagFormerLinks())->targetVersion());
    }

    public function testOneRowPerConnectionAndNameWithoutCaseGoesWithItsTag(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $now = self::NOW;

        $this->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES
            (1, 'waiting_for_subs', 1, '{$now}'), (1, 'kids', 2, '{$now}')");
        self::assertFalse(@$this->db->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
            VALUES (1, 'WAITING_FOR_SUBS', 2, '{$now}')"));
        self::assertFalse(@$this->db->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
            VALUES (9, 'other', 1, '{$now}')"));

        $this->exec('DELETE FROM tags WHERE id = 1');
        self::assertSame('kids', $this->db->querySingle('SELECT group_concat(remote_name) FROM tag_former_links'));
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        $this->exec("INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES (1, 'kids', 2, '" . self::NOW . "')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM tag_former_links'));
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V103TagFormerLinks());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
