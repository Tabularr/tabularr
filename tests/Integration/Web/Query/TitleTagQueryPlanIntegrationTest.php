<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Query\FilterConditionBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs every title-tag membership shape through an audited production connection.
 *
 * The dedicated plan-gate arms QueryPlanAuditor around the integration suite, so
 * dropping either media_title_tags access path turns this test run into a gate
 * failure even though the fixture is intentionally tiny.
 */
final class TitleTagQueryPlanIntegrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $databasePath;
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $path = $this->createTemporaryFile('title-tag-plan', 'title-tag-plan.tmp');
        $this->databasePath = $path;

        $logger = self::createStub(LoggerInterface::class);
        $this->db = (new SqliteConnectionFactory())->open(
            $this->databasePath,
            $logger,
            foreignKeys: true,
        );
        $this->runner = new SqliteStatementRunner($this->db, $logger);

        self::assertTrue($this->db->exec(
            'CREATE TABLE media_titles (
                id INTEGER PRIMARY KEY,
                title_path TEXT NOT NULL UNIQUE
            );
            CREATE TABLE media_title_tags (
                media_title_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL,
                source_kind TEXT NOT NULL,
                source_key TEXT NOT NULL,
                PRIMARY KEY (media_title_id, tag_id, source_kind, source_key)
            );
            CREATE INDEX idx_media_title_tags_tag_title
                ON media_title_tags(tag_id, media_title_id);',
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title_path) VALUES
                (1, '/library/one'), (2, '/library/two'), (3, '/library/three');
             INSERT INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key)
             VALUES
                (1, 10, 'manual', 'manual'),
                (1, 20, 'manual', 'manual'),
                (2, 20, 'manual', 'manual');",
        ));
    }

    protected function tearDown(): void
    {
        $this->db->close();
        foreach ([$this->databasePath, $this->databasePath . '-wal', $this->databasePath . '-shm'] as $path) {
            if (is_file($path)) {
                self::assertTrue(unlink($path));
            }
        }
    }

    public function testAllTagMembershipOperatorsUseAuditedQueryShapes(): void
    {
        $cases = [
            ['has_any', [10, 20], [], [1, 2]],
            ['has_all', [10, 20], [], [1]],
            ['has_none', [10], [], [2, 3]],
            ['has_exactly', [10, 20], [], [1]],
            ['is_tagged', [], [], [1, 2]],
            ['is_untagged', [], [], [3]],
            ['has_any', [], ['missing-tag'], []],
        ];

        foreach ($cases as [$operator, $tagIds, $unresolved, $expectedIds]) {
            $alloc = new SqlPlaceholderAllocator();
            $conditions = (new FilterConditionBuilder())->buildFilterConditions([[
                'source' => 'title',
                'field' => 'title_tags',
                'operator' => $operator,
                'values' => [],
                'connector' => 'and',
                'enabled' => true,
                'resolved_lookup' => [
                    'tag_ids' => $tagIds,
                    'unresolved' => $unresolved,
                ],
            ]], $alloc);
            self::assertCount(1, $conditions);

            $result = $this->runner->fetchAll(
                'SELECT mt.id
                   FROM media_titles mt
                  WHERE mt.id IN (1, 2, 3)
                    AND ' . $conditions[0]->sql . '
                  ORDER BY mt.id',
                $conditions[0]->bindings,
                $operator,
                'TitleTagQueryPlanIntegrationTest',
            );
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(
                $expectedIds,
                array_map(
                    static fn(array $row): int => RowCast::int($row['id'] ?? null),
                    $result->getValue(),
                ),
            );
        }
    }
}
