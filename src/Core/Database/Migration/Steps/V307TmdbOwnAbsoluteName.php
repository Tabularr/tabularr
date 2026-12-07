<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v306 to v307: Tabularr's own Absolute order over TMDB's aired seasons is named Absolute from
 * Aired, where it was Absolute, because TMDB's community names many of its episode groups Absolute
 * or Absolute Order, and Compare Episodes then listed two orders a person could not tell apart.
 *
 * The step renames the order where the database names it: its row among a series' orders, which
 * has no group id, a series' fetched order when it is that one rather than a group asked for by
 * its id, and a person's choice of it, which names no group. A group named Absolute keeps its
 * name, because it has a group id. The next fetch of a series' orders writes the same name, and
 * numbers a group whose name repeats another's.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds no old name
 * left and changes nothing.
 */
final class V307TmdbOwnAbsoluteName implements MigrationStep
{
    /** TMDB's service name in the metadata provider tables. */
    private const string SERVICE = 'themoviedb';

    /** The order's name before this version. */
    public const string OLD_NAME = 'Absolute';

    /** The order's name from this version, `TmdbEpisodeMapper::OWN_ABSOLUTE_NAME` when the step shipped. */
    public const string NEW_NAME = 'Absolute from Aired';

    /** Each table and the statement that renames the order in it. */
    private const array RENAMES = [
        'metadataprovider_episode_orders' => "UPDATE metadataprovider_episode_orders SET name = :new
            WHERE service = :service AND episode_order = 'absolute' AND order_id = '' AND name = :old",
        'metadataprovider_titles' => "UPDATE metadataprovider_titles SET episode_order_name = :new
            WHERE service = :service AND episode_order = 'absolute' AND episode_order_name = :old
              AND COALESCE(episode_order_request, '') NOT LIKE 'id:%'",
        'metadataprovider_title_choices' => "UPDATE metadataprovider_title_choices SET episode_order_name = :new
            WHERE service = :service AND episode_order = 'absolute' AND COALESCE(episode_order_group, '') = '' AND episode_order_name = :old",
    ];

    public function targetVersion(): int
    {
        return 307;
    }

    public function describe(): string
    {
        return 'Naming Tabularr\'s own TMDB Absolute order Absolute from Aired';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        foreach (self::RENAMES as $table => $sql) {
            if (!$ddl->columnExists($table, $table === 'metadataprovider_episode_orders' ? 'name' : 'episode_order_name')) {
                continue;
            }
            /* sql-identifier: literal SQL of RENAMES */
            $done = $runner->execute($sql, [
                ':new'     => [self::NEW_NAME, SQLITE3_TEXT],
                ':old'     => [self::OLD_NAME, SQLITE3_TEXT],
                ':service' => [self::SERVICE, SQLITE3_TEXT],
            ], 'Rename TMDB\'s own Absolute order', $category);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Tabularr\'s own TMDB Absolute order is named Absolute from Aired.', LogLevel::Debug)->withCategory($category);
    }
}
