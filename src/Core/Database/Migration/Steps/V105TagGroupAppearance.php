<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Adds group icons and live group appearance choices to tags and sync settings. */
final class V105TagGroupAppearance implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 105;
    }

    public function describe(): string
    {
        return 'Adding group appearance inheritance to title tags';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A start that ended before the version was stamped runs this again, with some or all of
        // the columns and triggers there.
        foreach ([
            ['tag_groups', 'icon', 'TEXT'],
            ['tags', 'follow_group_color', 'INTEGER NOT NULL DEFAULT 0'],
            ['tags', 'follow_group_icon', 'INTEGER NOT NULL DEFAULT 0'],
            ['tag_sync_connections', 'group_colors', 'INTEGER NOT NULL DEFAULT 0'],
            ['tag_sync_connections', 'group_icons', 'INTEGER NOT NULL DEFAULT 0'],
        ] as [$table, $column, $definition]) {
            if (!$ddl->addColumnIfMissing($table, $column, $definition)) {
                return Result::databaseFailure('Could not add tag group appearance: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statements = [
            <<<'SQL'
CREATE TRIGGER IF NOT EXISTS tag_group_appearance_changed
AFTER UPDATE OF color, icon ON tag_groups
BEGIN
    UPDATE tags
       SET color = CASE WHEN follow_group_color = 1 THEN NEW.color ELSE color END,
           icon = CASE WHEN follow_group_icon = 1 THEN NEW.icon ELSE icon END,
           updated_at = NEW.updated_at
     WHERE group_id = NEW.id AND (follow_group_color = 1 OR follow_group_icon = 1);
END
SQL,
            <<<'SQL'
CREATE TRIGGER IF NOT EXISTS tag_group_membership_changed
AFTER UPDATE OF group_id ON tags
BEGIN
    UPDATE tags
       SET color = CASE WHEN NEW.follow_group_color = 1 THEN (SELECT color FROM tag_groups WHERE id = NEW.group_id) ELSE color END,
           icon = CASE WHEN NEW.follow_group_icon = 1 THEN (SELECT icon FROM tag_groups WHERE id = NEW.group_id) ELSE icon END
     WHERE id = NEW.id AND (NEW.follow_group_color = 1 OR NEW.follow_group_icon = 1);
END
SQL,
            <<<'SQL'
CREATE TRIGGER IF NOT EXISTS tag_group_membership_inserted
AFTER INSERT ON tags
WHEN NEW.follow_group_color = 1 OR NEW.follow_group_icon = 1
BEGIN
    UPDATE tags
       SET color = CASE WHEN NEW.follow_group_color = 1 THEN (SELECT color FROM tag_groups WHERE id = NEW.group_id) ELSE color END,
           icon = CASE WHEN NEW.follow_group_icon = 1 THEN (SELECT icon FROM tag_groups WHERE id = NEW.group_id) ELSE icon END
     WHERE id = NEW.id;
END
SQL,
        ];
        foreach ($statements as $statement) {
            if (!$db->exec($statement)) {
                return Result::databaseFailure('Could not add tag group appearance: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Tag group appearance is available.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
