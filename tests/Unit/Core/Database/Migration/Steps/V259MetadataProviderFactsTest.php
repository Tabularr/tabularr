<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V176MetadataProviderEpisodes;
use App\Core\Database\Migration\Steps\V259MetadataProviderFacts;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V259 adds the facts a metadata provider answers beside what the merge reads, and marks every
 * fetched title due by the spread's last day, so the daily refresh fills them a slice a day. A
 * title never fetched gets no mark, no stored value or fetch time changes, and applying it twice
 * changes nothing more.
 */
final class V259MetadataProviderFactsTest extends TestCase
{
    public function testItTargetsTwoHundredFiftySix(): void
    {
        self::assertSame(259, (new V259MetadataProviderFacts())->targetVersion());
    }

    public function testTheColumnsArriveAndEveryFetchedTitleIsMarkedDueOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue((new V174MetadataProviderTitles())->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue((new V176MetadataProviderEpisodes())->apply($db, $ddl, $logger)->isSuccess());
        foreach ([[1, "'2026-11-20 10:00:00'"], [2, "'2026-06-01 10:00:00'"], [3, 'NULL']] as [$title, $fetched]) {
            self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at)
                VALUES ({$title}, 5, 'themoviedb', '{$title}', 'source_id', 'Film {$title}', {$fetched}, '2026-11-14', '2026-11-14')"));
        }
        $before = $this->rows($db, 'SELECT media_title_id, title, fetched_at, updated_at FROM metadataprovider_titles ORDER BY media_title_id');
        $step = new V259MetadataProviderFacts();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $due = gmdate('Y-m-d', time() + SettingsRegistry::METADATA_PROVIDER_NEW_FACTS_SPREAD_DAYS * 86400);
        $db->exec("UPDATE metadataprovider_titles SET refetch_due_by = '2026-12-01' WHERE media_title_id = 2");
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        foreach (CurrentSchema::METADATA_PROVIDER_FACT_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                self::assertTrue($ddl->columnExists($table, $column), $table . '.' . $column);
            }
        }
        self::assertSame(
            [[1, $due], [2, '2026-12-01'], [3, null]],
            array_map(static fn(array $row): array => [$row['media_title_id'], $row['refetch_due_by']], $this->rows($db, 'SELECT media_title_id, refetch_due_by FROM metadataprovider_titles ORDER BY media_title_id')),
            'A second run marks no title that already holds a mark, and a title never fetched gets none.',
        );
        self::assertSame($before, $this->rows($db, 'SELECT media_title_id, title, fetched_at, updated_at FROM metadataprovider_titles ORDER BY media_title_id'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_metadataprovider_titles_refetch_due'"));
        $db->close();
    }

    /** @return list<array<string, mixed>> */
    private function rows(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
