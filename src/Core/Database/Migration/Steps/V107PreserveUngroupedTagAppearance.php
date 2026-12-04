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

/** Keeps the current appearance and ends inheritance when a tag leaves its group. */
final class V107PreserveUngroupedTagAppearance implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 107;
    }

    public function describe(): string
    {
        return 'Preserving tag appearance when leaving a group';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec(<<<'SQL'
DROP TRIGGER IF EXISTS tag_group_membership_changed;
CREATE TRIGGER tag_group_membership_changed
AFTER UPDATE OF group_id ON tags
BEGIN
    UPDATE tags
       SET color = CASE WHEN NEW.group_id IS NOT NULL AND NEW.follow_group_color = 1 THEN (SELECT color FROM tag_groups WHERE id = NEW.group_id) ELSE color END,
           icon = CASE WHEN NEW.group_id IS NOT NULL AND NEW.follow_group_icon = 1 THEN (SELECT icon FROM tag_groups WHERE id = NEW.group_id) ELSE icon END,
           follow_group_color = CASE WHEN NEW.group_id IS NULL THEN 0 ELSE NEW.follow_group_color END,
           follow_group_icon = CASE WHEN NEW.group_id IS NULL THEN 0 ELSE NEW.follow_group_icon END
     WHERE id = NEW.id AND (NEW.follow_group_color = 1 OR NEW.follow_group_icon = 1);
END;
SQL)) {
            return Result::databaseFailure('Could not replace the tag group membership trigger: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Ungrouped tags keep their appearance.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
