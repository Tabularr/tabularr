<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/** Reads tags created by one sync whose only current app link is that same connection. */
final class TagSyncCreatedTagRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * @return Result<list<array{id: int, remote_key: string, label: string, description: string, color: ?string, icon: ?string, group_color: ?string, group_icon: ?string, follow_group_color: bool, follow_group_icon: bool, sort_order: int}>>
     */
    public function eligible(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT t.id, t.label, t.description, t.color, t.icon, t.sort_order, m.remote_key,
                    t.follow_group_color, t.follow_group_icon, g.color AS group_color, g.icon AS group_icon
               FROM tags t
               JOIN tag_mappings m ON m.tag_id = t.id AND m.connection_id = :connection_id
               LEFT JOIN tag_groups g ON g.id = t.group_id
              WHERE t.created_by_sync_connection_id = :connection_id
                AND t.is_archived = 0
                AND NOT EXISTS (SELECT 1 FROM tag_mappings other WHERE other.tag_id = t.id AND other.id <> m.id)
              ORDER BY t.id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'tags created by sync',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $tags = [];
        foreach ($rows->getValue() as $row) {
            $tags[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'remote_key' => RowCast::string($row['remote_key'] ?? null),
                'label' => RowCast::string($row['label'] ?? null),
                'description' => RowCast::string($row['description'] ?? null),
                'color' => RowCast::nullableString($row['color'] ?? null),
                'icon' => RowCast::nullableString($row['icon'] ?? null),
                'group_color' => RowCast::nullableString($row['group_color'] ?? null),
                'group_icon' => RowCast::nullableString($row['group_icon'] ?? null),
                'follow_group_color' => RowCast::bool($row['follow_group_color'] ?? null),
                'follow_group_icon' => RowCast::bool($row['follow_group_icon'] ?? null),
                'sort_order' => RowCast::int($row['sort_order'] ?? null),
            ];
        }

        return Result::successWithArray($tags);
    }
}
