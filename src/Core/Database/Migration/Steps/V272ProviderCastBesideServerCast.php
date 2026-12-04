<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v271 to v272: rebuilds `media_title_people` so a title's credit is unique on a person in a role
 * once from the sources that are no metadata provider and once from a provider, rather than once in
 * all. A metadata provider's cast is then stored beside the cast of a Plex that is turned off, a
 * person both name included, and the title shows the provider's cast while that Plex is off.
 *
 * SQLite drops a table's UNIQUE constraint only by rebuilding the table. The step copies every
 * credit with its id, so no id a page or a log holds changes, carries over the last id the table
 * gave, so no id is given twice, and builds the table's indexes again, the new unique index among
 * them, with a new index of the credits no provider wrote, which a provider's credit seeks to learn
 * whether a media server in use credits its title. A credit whose title or person no longer exists cannot be copied
 * under the table's foreign keys and is left behind, which no read showed either, and the step says
 * how many. One transaction covers the step, and a database that already has the new index is left
 * alone.
 */
final class V272ProviderCastBesideServerCast implements MigrationStep
{
    /** The DDL as of v272, frozen here because a later version may change the current one. */
    private const string REBUILT_DDL = <<<'SQL'
CREATE TABLE media_title_people_v272 (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    media_title_id INTEGER NOT NULL,
    person_id INTEGER NOT NULL,
    role_kind TEXT NOT NULL,
    character_name TEXT,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    credit_detail TEXT,
    provider_connection_id INTEGER,
    provider_person_id TEXT,
    provider_photo_path TEXT,
    server_connection_id INTEGER,
    FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
    FOREIGN KEY(person_id) REFERENCES people(id)
)
SQL;

    private const string COLUMNS = 'id, media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at,
        credit_detail, provider_connection_id, provider_person_id, provider_photo_path, server_connection_id';

    /** Copies every credit whose title and person exist, which the foreign keys require. */
    private const string COPY_SQL = 'INSERT INTO media_title_people_v272 (' . self::COLUMNS . ')
        SELECT ' . self::COLUMNS . ' FROM media_title_people m
         WHERE EXISTS (SELECT 1 FROM media_titles t WHERE t.id = m.media_title_id)
           AND EXISTS (SELECT 1 FROM people p WHERE p.id = m.person_id)
         ORDER BY m.id';

    /** The indexes of v272, frozen here for the same reason as the DDL. */
    private const array INDEXES = [
        'CREATE INDEX idx_media_title_people_person ON media_title_people(person_id)',
        'CREATE INDEX idx_media_title_people_provider ON media_title_people(provider_connection_id, updated_at) WHERE provider_connection_id IS NOT NULL',
        'CREATE UNIQUE INDEX idx_media_title_people_credit ON media_title_people(media_title_id, person_id, role_kind, (IFNULL(provider_connection_id, 0) > 0))',
        'CREATE INDEX idx_media_title_people_server_credit ON media_title_people(media_title_id, server_connection_id) WHERE provider_connection_id IS NULL',
    ];

    public function targetVersion(): int
    {
        return 272;
    }

    public function describe(): string
    {
        return "Letting a title keep a metadata provider's cast beside the cast of a Plex that is turned off";
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'idx_media_title_people_credit'") !== null) {
            return Result::success('Title credits are already unique per kind of source.', LogLevel::Debug)->withCategory($category);
        }
        // An older database may lack a column a step before this one adds while it runs, so each is
        // there before the copy names it.
        foreach (['credit_detail' => 'TEXT', 'server_connection_id' => CurrentSchema::TITLE_CREDIT_SERVER_CONNECTION, ...CurrentSchema::METADATA_PROVIDER_ARTWORK_COLUMNS['media_title_people']] as $column => $definition) {
            $ddl->addColumnIfMissing('media_title_people', $column, $definition);
        }
        $failures = $ddl->takeFailures();
        if ($failures !== []) {
            return Result::databaseFailure('Could not add the title credit columns: ' . implode(' ', $failures))->withCategory($category);
        }
        $before = self::credits($db);
        // The last id the table gave, which the new table goes on from, so no id is given twice.
        $lastId = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_title_people'");
        $lastId = is_int($lastId) ? $lastId : 0;

        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not start the title credit rebuild: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (['DROP TABLE IF EXISTS media_title_people_v272', self::REBUILT_DDL, self::COPY_SQL, 'DROP TABLE media_title_people',
            'ALTER TABLE media_title_people_v272 RENAME TO media_title_people', ...self::INDEXES,
            "UPDATE sqlite_sequence SET seq = {$lastId} WHERE name = 'media_title_people' AND seq < {$lastId}", 'COMMIT'] as $sql) {
            /* sql-identifier: every statement is a literal above, and the last id an integer read from sqlite_sequence */
            if (!$db->exec($sql)) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not rebuild media_title_people: ' . $message)->withCategory($category);
            }
        }
        $after = self::credits($db);

        return Result::success(sprintf(
            '%d title credits copied, each unique per kind of source; %d whose title or person no longer exists were left behind.',
            $after,
            $before - $after,
        ), LogLevel::Debug)->withCategory($category);
    }

    private static function credits(SqliteConnection $db): int
    {
        $count = $db->querySingle('SELECT COUNT(*) FROM media_title_people');

        return is_int($count) ? $count : 0;
    }
}
