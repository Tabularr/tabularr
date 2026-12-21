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
 * v310 to v311: a file's own episode title decides its match where it names one episode of the
 * provider, so every series whose episodes a provider listed is matched again, and each order keeps
 * how many of its files at another number are specials.
 *
 * The step adds `metadataprovider_titles.episodes_at_special` and
 * `metadataprovider_episode_orders.at_special`, which start empty, and owes a merge, in `media_title_owed_merges`, to each series with a
 * provider row that holds its episodes. The episode map's version is part of its key, so that merge
 * builds the map again from the rows the providers already wrote, with no request to any of them,
 * counts every order again, and judges again what each media server shows. The daily Prune History
 * and Logs task merges every owed series, and so does the last merge of every library scan, so no
 * person has to start anything. The debt is one of values gained, so a plain merge settles it.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run finds the columns
 * and owes the same series again.
 */
final class V311EpisodeTitleMatches implements MigrationStep
{
    /**
     * The columns this step adds, copied from {@see CurrentSchema::EPISODE_ORDER_SPECIALS_COLUMNS} when
     * the step shipped, so the provider row's column that V372EpisodeMapTitles later moved to a table
     * of its own is still added here.
     *
     * @var array<string, string>
     */
    private const array COLUMNS = [
        'metadataprovider_titles'         => 'episodes_at_special',
        'metadataprovider_episode_orders' => 'at_special',
    ];

    public function targetVersion(): int
    {
        return 311;
    }

    public function describe(): string
    {
        return 'Matching every series\' files to the episodes their own titles name, and counting the files each episode order holds among its specials';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $failed = null;
        foreach (self::COLUMNS as $table => $column) {
            if ($failed === null && !$ddl->addColumnIfMissing($table, $column, 'INTEGER')) {
                $failed = 'Could not add ' . $column . ' to ' . $table . ': ' . $db->lastErrorMsg();
            }
        }
        if ($failed === null && !$db->exec("INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went)
                         SELECT DISTINCT p.media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0
                           FROM metadataprovider_titles p JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = 'series'
                          WHERE p.episodes_fetched_at IS NOT NULL
                         ON CONFLICT(media_title_id) DO UPDATE SET owed_at = excluded.owed_at, generation = generation + 1")) {
            $failed = 'Could not owe a merge to every series whose episodes a provider listed: ' . $db->lastErrorMsg();
        }
        if ($failed !== null) {
            $db->exec('ROLLBACK');

            return self::failure($failed);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit the matches owed to every series: ' . $message);
        }

        /** @var Result<null> */
        return Result::success('Every series whose episodes a provider listed is owed a merge that matches its files again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
