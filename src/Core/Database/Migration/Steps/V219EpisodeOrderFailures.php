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
 * v218 to v219: why an episode order could not be fetched and when it is asked again, and when a
 * media server was turned on that no sync has read since.
 *
 * `metadataprovider_episode_orders` is rebuilt with every row and id, because the new columns stand
 * before `members_json`, whose pages a read of the counts never walks. Every new column arrives
 * empty, so a server that is on is judged as before.
 */
final class V219EpisodeOrderFailures implements MigrationStep
{
    private const string TABLE = 'metadataprovider_episode_orders';

    private const string KEPT_COLUMNS = 'id, media_title_id, connection_id, service, episode_order, order_id, name, seasons_json,
        at_number, at_another, needs_review, without_match, newest_fits, score_key, fetched_at, created_at, updated_at, members_json';

    public function targetVersion(): int
    {
        return 219;
    }

    public function describe(): string
    {
        return 'Keeping why an episode order could not be fetched, and which media server waits for its first sync';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('connections', 'episodes_unread_since', CurrentSchema::CONNECTION_EPISODES_UNREAD_SINCE);
        if ($db->querySingle("SELECT COUNT(*) FROM pragma_table_info('" . self::TABLE . "') WHERE name = 'failures'") === 1) {
            return Result::success('Episode order failures ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $rebuilt = self::rebuild($db);
        if ($rebuilt->isFailure()) {
            $db->exec('ROLLBACK');

            return $rebuilt;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('Episode order failures added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function rebuild(SqliteConnection $db): Result
    {
        $before = $db->querySingle('SELECT COUNT(*) FROM ' . self::TABLE);
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = '" . self::TABLE . "'");
        foreach ([
            'DROP TABLE IF EXISTS ' . self::TABLE . '_v219',
            CurrentSchema::episodeOrdersDdl(self::TABLE . '_v219'),
            '/* plan-audit-allow */ INSERT INTO ' . self::TABLE . '_v219 (' . self::KEPT_COLUMNS . ') SELECT ' . self::KEPT_COLUMNS . ' FROM ' . self::TABLE,
            'DROP TABLE ' . self::TABLE,
            'ALTER TABLE ' . self::TABLE . '_v219 RENAME TO ' . self::TABLE,
            CurrentSchema::METADATA_PROVIDER_EPISODE_ORDERS_INDEX,
        ] as $sql) {
            /* sql-identifier: literals of this class and CurrentSchema's own DDL */
            if ($db->exec($sql) === false) {
                return self::failure('Could not rebuild ' . self::TABLE . ': ' . $db->lastErrorMsg());
            }
        }
        if (is_int($sequence) && !$db->exec('UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = '" . self::TABLE . "'")) {
            return self::failure('Could not keep the ' . self::TABLE . ' sequence: ' . $db->lastErrorMsg());
        }
        if (!is_int($before) || $db->querySingle('SELECT COUNT(*) FROM ' . self::TABLE) !== $before) {
            return self::failure('The ' . self::TABLE . ' rebuild did not keep every row.');
        }

        return Result::success('Episode orders rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
