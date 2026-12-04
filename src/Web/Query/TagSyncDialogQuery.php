<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\MediaServer\MediaServerService;

/**
 * Reads what the sync settings and preview dialogs show beside a plan: a connection's tag
 * catalog, and the label, color and icon of the tags a plan lands on.
 *
 * A Plex label is one remote tag per name without case, as the sync plan counts it.
 */
final class TagSyncDialogQuery
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The catalog's names with the titles each carries, most titles first.
     *
     * @return Result<list<array{name: string, titles: int}>>
     */
    public function names(TagSyncConnection $connection): Result
    {
        $sql = MediaServerService::tryFrom($connection->type) !== null
            ? 'SELECT MIN(name) AS name, MAX(title_count) AS titles FROM mediaserver_labels
                WHERE connection_id = :connection_id GROUP BY UNICODE_LOWER(name)
                ORDER BY titles DESC, name COLLATE NOCASE'
            : 'SELECT name, title_count AS titles FROM mediamanager_tags
                WHERE connection_id = :connection_id
                ORDER BY titles DESC, name COLLATE NOCASE';
        $rows = $this->runner->fetchAll(
            $sql,
            [':connection_id' => [$connection->connectionId, SQLITE3_INTEGER]],
            'sync catalog names',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => [
                'name' => RowCast::string($row['name'] ?? null),
                'titles' => RowCast::int($row['titles'] ?? null),
            ],
            $rows->getValue(),
        ));
    }

    /**
     * How many links the connection has.
     *
     * @return Result<int>
     */
    public function linkCount(int $connectionId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS total FROM tag_mappings WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'sync link count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['total'] ?? null));
    }

    /**
     * How many of the connection's links name a tag its catalog holds, which the sync settings
     * count as the app's tags that are linked already.
     *
     * @return Result<int>
     */
    public function catalogLinkCount(int $connectionId): Result
    {
        /* sql-identifier: TagConnectionSummary builds the catalog test from the literal alias it is given */
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS total FROM tag_mappings m
              WHERE m.connection_id = :connection_id AND ' . TagConnectionSummary::inCatalogSql('m'),
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'sync catalog link count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(RowCast::int($row->getValue()['total'] ?? null));
    }

    /**
     * The label, color and icon of each tag in `$tagIds`, keyed by id.
     *
     * @param list<int> $tagIds
     * @return Result<array<int, array{label: string, color: ?string, icon: ?string}>>
     */
    public function tags(array $tagIds): Result
    {
        $tagIds = array_values(array_unique(array_filter($tagIds, static fn(int $id): bool => $id > 0)));
        if ($tagIds === []) {
            return Result::successWithArray([]);
        }
        $ids = SqlFragment::inList('id', $tagIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT id, label, color, icon FROM tags WHERE ' . $ids->sql,
            $ids->bindings,
            'sync dialog tags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $tags = [];
        foreach ($rows->getValue() as $row) {
            $tags[RowCast::int($row['id'] ?? null)] = [
                'label' => RowCast::string($row['label'] ?? null),
                'color' => RowCast::nullableString($row['color'] ?? null),
                'icon' => RowCast::nullableString($row['icon'] ?? null),
            ];
        }

        return Result::successWithArray($tags);
    }
}
