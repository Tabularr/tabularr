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
 * v288 to v289: makes a title's credit unique on a person in a role once per metadata provider
 * connection, rather than once for every provider together, so TheTVDB's cast and TMDB's cast of the
 * same title are stored side by side, a person both name included, and each provider's pass replaces
 * only its own. The sources that are no metadata provider, a media server, an NFO file, and a music
 * tag, still share one credit of a person in a role.
 *
 * The step replaces the unique index `idx_media_title_people_credit` with
 * `idx_media_title_people_source_credit`, and changes no row, because every title's credits are
 * unique on the new key when they are unique on the old one, which splits the providers no finer.
 * A unique index, unlike a table's UNIQUE constraint, is dropped without rebuilding the table. One
 * transaction covers the step, and each statement can run again and then changes nothing, so a
 * database that has the new index already loses the old one all the same.
 */
final class V289ProviderCastPerConnection implements MigrationStep
{
    /** The index as of v289, frozen here because a later version may change the current one. */
    private const string INDEX = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_media_title_people_source_credit
        ON media_title_people(media_title_id, person_id, role_kind, IFNULL(provider_connection_id, 0))';

    public function targetVersion(): int
    {
        return 289;
    }

    public function describe(): string
    {
        return "Keeping each metadata provider's cast of a title beside the other provider's";
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not start the title credit index change: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (['DROP INDEX IF EXISTS idx_media_title_people_credit', self::INDEX, 'COMMIT'] as $sql) {
            /* sql-identifier: every statement is a literal above */
            if (!$db->exec($sql)) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not change the unique index of media_title_people: ' . $message)->withCategory($category);
            }
        }

        return Result::success('Title credits are unique per provider connection.', LogLevel::Debug)->withCategory($category);
    }
}
