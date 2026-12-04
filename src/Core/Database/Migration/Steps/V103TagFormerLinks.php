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

/**
 * v102 to v103: `tag_former_links` remembers which tag a removed link's remote name meant.
 *
 * A removed link's row is gone, so a tag whose label is no longer its remote name, because
 * cleanup or the user renamed it, could not be found again by that name. Restore after an
 * unlink and a remote tag the app deleted and created again then made a second tag. The row
 * holds one tag per connection and remote name, and the next link under that name takes it.
 * No existing row names the tag an old link held, so the table starts empty. See
 * docs/TITLE_TAG_SYNC.md "Identity and catalog".
 */
final class V103TagFormerLinks implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string TAG_FORMER_LINKS_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS tag_former_links (
    connection_id INTEGER NOT NULL,
    remote_name TEXT NOT NULL COLLATE NOCASE,
    tag_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (connection_id, remote_name),
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
)
SQL;

    public function targetVersion(): int
    {
        return 103;
    }

    public function describe(): string
    {
        return 'Remembering which tag a removed title tag link pointed at';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(self::TAG_FORMER_LINKS_DDL) === false) {
            return Result::databaseFailure('Could not create tag_former_links: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Tag former links table present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
