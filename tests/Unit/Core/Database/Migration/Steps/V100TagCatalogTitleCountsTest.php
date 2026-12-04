<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V100TagCatalogTitleCounts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V100 adds `title_count` to both tag catalogs and fills it from the title columns.
 *
 * The v99 shape comes from the v81 fixture walked through the real steps before V100. Two
 * Sonarr connections use tag id 5 for different tags, so a count joined without the
 * connection would fail here.
 */
final class V100TagCatalogTitleCountsTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 100) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES
            (1, 'sonarr', 'Sonarr', 'sonarr_main'), (2, 'sonarr', 'Sonarr 4K', 'sonarr_4k'), (4, 'plex', 'Plex', 'plex_main')");
        foreach ([10, 11, 12, 20, 21] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'Title {$id}', 'title {$id}', '/media/{$id}', 'series', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES
            (10, 1, 'sonarr', '101', '[5,7]', '{$now}', '{$now}'),
            (11, 1, 'sonarr', '102', '[5]', '{$now}', '{$now}'),
            (12, 2, 'sonarr', '201', '[5]', '{$now}', '{$now}'),
            (10, 2, 'sonarr', '202', 'not json', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES
            (1, 'sonarr', '5', 'anime'), (1, 'sonarr', '7', 'kids'), (1, 'sonarr', '9', 'unused'), (2, 'sonarr', '5', 'uhd')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at) VALUES
            (20, 4, 'plex', 'rk-20', '[\"Netflix\",\"Kids\"]', '{$now}', '{$now}'),
            (21, 4, 'plex', 'rk-21', '[\"netflix\"]', '{$now}', '{$now}'),
            (21, 4, 'plex', 'rk-21b', '[\"Netflix\"]', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES
            (4, 'plex', '900', 'Netflix'), (4, 'plex', '901', 'Kids'), (4, 'plex', '902', 'Empty')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundred(): void
    {
        self::assertSame(100, (new V100TagCatalogTitleCounts())->targetVersion());
    }

    public function testEachServarrTagCountsTheTitlesOfItsOwnConnection(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            '1:5=2,1:7=1,1:9=0,2:5=1',
            $this->counts('SELECT connection_id, remote_tag_id AS k, title_count FROM mediamanager_tags ORDER BY connection_id, remote_tag_id'),
        );
    }

    public function testAPlexLabelCountsDistinctTitlesIgnoringCase(): void
    {
        // Title 21 carries the label twice, as "netflix" on one item and "Netflix" on
        // another, and counts once.
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            '4:Empty=0,4:Kids=1,4:Netflix=2',
            $this->counts('SELECT connection_id, name AS k, title_count FROM mediaserver_labels ORDER BY connection_id, name'),
        );
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            '1:5=2,1:7=1,1:9=0,2:5=1',
            $this->counts('SELECT connection_id, remote_tag_id AS k, title_count FROM mediamanager_tags ORDER BY connection_id, remote_tag_id'),
        );
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V100TagCatalogTitleCounts());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function counts(string $sql): string
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = RowCast::int($row['connection_id'] ?? null) . ':' . RowCast::string($row['k'] ?? null)
                . '=' . RowCast::int($row['title_count'] ?? null);
        }
        $result->finalize();

        return implode(',', $out);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
