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
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;

/**
 * v309 to v310: the groups of Metadata Matches' Episode Matching area are worked out over the
 * orders of TMDB and TVDB alike and over what every media server shows, so every stored group is
 * marked as owed a new grouping, which the background runner stores in batches. See
 * `EpisodeOrderGrouping`.
 *
 * The rules read two columns no trigger watched, `metadataprovider_titles.episode_order_source`
 * and `mediaserver_entries.shown_episode_hidden_at`, so the step drops each trigger
 * {@see CurrentSchema::episodeOrderGroupStatements()} names and creates it again as those
 * statements build it, because a trigger that exists
 * is never replaced by its `CREATE TRIGGER IF NOT EXISTS`. It then marks every series as owed and
 * adds a row for a series that has none.
 *
 * The next episode of a series is judged in the order Tabularr numbers the series by, TMDB's or
 * TheTVDB's, which `MetadataProviderNumberingRow` names, so the step also owes a merge, in
 * `media_title_owed_merges`, to each series with a stored next episode, and that merge works out
 * `next_episode_fit`, `next_episode_place`, and `next_episode_order` again from the rows the
 * providers already wrote, with no request to any of them. The debt is one of values gained, so a
 * plain merge settles it.
 *
 * Lock Titles and Summaries and Unlock Titles and Summaries lock and unlock in Jellyfin and Emby as
 * well as Plex, and Set Episode Order in Plex sets the order in Jellyfin and Emby too, so the three
 * labels name Media Servers, and the step gives the new labels to what
 * Tabularr named after the former ones: a preset named `Default - <label>` or
 * `Schedule - <label> - <stamp>`, and a trigger named `<source>: <label>`. A preset whose new name its
 * task already has keeps its own, and a name someone gave is kept. Past runs keep what they ran. See
 * docs/TASK_ENGINE.md "Task identity".
 *
 * Tabularr sets the Display order of a Jellyfin or Emby series too, so a sync writes the orders each
 * server offers into `remote_episode_orders_json`, as it does Plex's, and the step gives them to every
 * Jellyfin and Emby series stored before, because a sync does not write a series it finds unchanged.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run does the same again.
 */
final class V310EpisodeOrderGroupRules implements MigrationStep
{
    /**
     * Each renamed lock task's key to its label before and after this version.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array LOCK_TASK_LABELS = [
        '20c92dd9' => ['Lock Titles and Summaries in Plex', 'Lock Titles and Summaries in Media Servers'],
        'f716a4f8' => ['Unlock Titles and Summaries in Plex', 'Unlock Titles and Summaries in Media Servers'],
    ];

    // The rename of Set Episode Order in Plex to Media Servers. This block holds only that rename.

    /**
     * Set Episode Order's key to its label before and after this version, because the task sets the
     * order in Jellyfin and Emby as well as Plex.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array EPISODE_ORDER_TASK_LABELS = [
        '79e7bc1a' => ['Set Episode Order in Plex', 'Set Episode Order in Media Servers'],
    ];

    /**
     * Every task this version renames, by key, with its label before and after, so the lock tasks'
     * block below gives the new labels to the presets and triggers of each one.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array TASK_LABELS = self::LOCK_TASK_LABELS + self::EPISODE_ORDER_TASK_LABELS;

    // The end of the Set Episode Order rename block.

    public function targetVersion(): int
    {
        return 310;
    }

    public function describe(): string
    {
        return 'Grouping every series again by the episode orders of every provider and what every media server shows, and naming the presets and triggers Tabularr stored after the two lock tasks and Set Episode Order, which now name Media Servers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $failed = self::regroup($db);
        $broken = $failed === null ? self::renameLockTasks($db, $ddl) : self::failure($failed);
        $broken ??= self::offerDisplayOrders($db);
        if ($broken !== null) {
            $db->exec('ROLLBACK');

            return $broken;
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit the new episode order groups: ' . $message);
        }

        /** @var Result<null> */
        return Result::success('Every series is owed a new episode order group.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Creates the triggers again and marks every series, or says what failed. */
    private static function regroup(SqliteConnection $db): ?string
    {
        foreach (CurrentSchema::episodeOrderGroupStatements() as $sql) {
            if (preg_match('/^CREATE TRIGGER IF NOT EXISTS (cache_episode_order_groups_\w+)/', $sql, $named) !== 1) {
                continue;
            }
            /* sql-identifier: the name is a word of the literal DDL episodeOrderGroupStatements() returns */
            if (!$db->exec('DROP TRIGGER IF EXISTS ' . $named[1])) {
                return 'Could not drop the trigger ' . $named[1] . ': ' . $db->lastErrorMsg();
            }
        }
        foreach (CurrentSchema::episodeOrderGroupStatements() as $sql) {
            /* sql-identifier: episodeOrderGroupStatements() returns only literal DDL */
            if (!$db->exec($sql)) {
                return 'Could not create the episode order groups: ' . $db->lastErrorMsg();
            }
        }
        if (!$db->exec("INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
                         SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE kind = 'series'
                         ON CONFLICT(media_title_id) DO UPDATE SET owed = 1")) {
            return 'Could not mark every series as owed a new episode order group: ' . $db->lastErrorMsg();
        }
        if (!$db->exec("INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went)
                         SELECT d.media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0
                           FROM media_title_details d JOIN media_titles mt ON mt.id = d.media_title_id AND mt.kind = 'series'
                          WHERE d.next_episode_number IS NOT NULL
                         ON CONFLICT(media_title_id) DO UPDATE SET owed_at = excluded.owed_at, generation = generation + 1")) {
            return 'Could not owe a merge to the series with a next episode: ' . $db->lastErrorMsg();
        }

        return null;
    }

    // The lock tasks' rename to Media Servers. This block holds only that rename.

    /** The name a preset the app named after a renamed task takes, or null when the app did not name it. */
    public static function lockTaskPresetName(string $taskKey, string $name): ?string
    {
        [$old, $new] = self::TASK_LABELS[$taskKey] ?? ['', ''];
        if ($old === '') {
            return null;
        }
        if ($name === 'Default - ' . $old) {
            return 'Default - ' . $new;
        }
        if (preg_match('/^Schedule - ' . preg_quote($old, '/') . '( - \d{8}-\d{6})$/', $name, $match) === 1) {
            return 'Schedule - ' . $new . $match[1];
        }

        return null;
    }

    /**
     * Gives the new labels of every task in `TASK_LABELS` to the presets and triggers the app named.
     *
     * @return Result<null>|null the failure, or null when every rename was done
     */
    private static function renameLockTasks(SqliteConnection $db, SchemaDdlOperations $ddl): ?Result
    {
        if ($ddl->columnExists('triggers', 'task_key')) {
            foreach (self::TASK_LABELS as $key => [$old, $new]) {
                // A trigger the trigger wizard made is named `<source>: <label>`, numbered from 2 when the name is taken.
                $failed = self::write($db, "UPDATE triggers SET name = substr(name, 1, instr(name, ': ' || :old) + 1) || :new || substr(name, instr(name, ': ' || :old) + 2 + length(:old))
                    WHERE task_key = :key AND instr(name, ': ' || :old) > 1
                      AND (substr(name, instr(name, ': ' || :old) + 2 + length(:old)) = '' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [2-9]' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [1-9][0-9]*' AND substr(name, instr(name, ': ' || :old) + 3 + length(:old)) NOT GLOB '*[^0-9]*')", [
                    ':key' => $key, ':old' => $old, ':new' => $new,
                ]);
                if ($failed !== null) {
                    return $failed;
                }
            }
        }
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return null;
        }
        $read = $db->prepare('SELECT id, task_key, preset_name FROM task_presets ORDER BY id');
        if ($read === false) {
            return Result::databaseFailure('Could not prepare the read of the task presets: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $read->execute();
        if ($rows === false) {
            $read->close();

            return self::failure('Could not read the task presets: ' . $db->lastErrorMsg());
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $read->close();
        $presets = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            $presets[] = Cast::toStringKeyedArray($row);
        }
        $names = [];
        foreach ($presets as $row) {
            $names[RowCast::string($row['task_key'] ?? null) . "\n" . mb_strtolower(RowCast::string($row['preset_name'] ?? null))] = true;
        }
        foreach ($presets as $row) {
            $key = RowCast::string($row['task_key'] ?? null);
            $name = self::lockTaskPresetName($key, RowCast::string($row['preset_name'] ?? null));
            if ($name === null || isset($names[$key . "\n" . mb_strtolower($name)])) {
                continue;
            }
            $names[$key . "\n" . mb_strtolower($name)] = true;
            $failed = self::write($db, 'UPDATE task_presets SET preset_name = :name WHERE id = :id', [':name' => $name, ':id' => RowCast::int($row['id'] ?? null)]);
            if ($failed !== null) {
                return $failed;
            }
        }

        return null;
    }

    /**
     * @param array<string, string|int> $bindings
     * @return Result<null>|null the failure, or null when the write was done
     */
    private static function write(SqliteConnection $db, string $sql, array $bindings): ?Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a rename of the presets and triggers of the renamed tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $done = $statement->execute();
        $statement->close();

        return $done === false ? self::failure('Could not follow the renamed tasks: ' . $db->lastErrorMsg()) : null;
    }

    // The end of the lock tasks' rename block.

    // The display orders of Jellyfin and Emby. This block holds only them.

    /**
     * The orders a Jellyfin server offers for every series under Display order, as
     * `JellyfinFamilyItemMapper::offeredOrders()` lists them in this version.
     */
    public const string JELLYFIN_ORDERS = '[{"id":"","name":"Aired","tmdb":"aired","tvdb":"aired"},{"id":"originalAirDate","name":"Original Air Date","tmdb":""},'
        . '{"id":"absolute","name":"Absolute","tmdb":"","tvdb":"absolute","tmdbGroup":"absolute"},{"id":"dvd","name":"DVD","tmdb":"","tvdb":"dvd","tmdbGroup":"dvd"},'
        . '{"id":"digital","name":"Digital","tmdb":""},'
        . '{"id":"storyArc","name":"Story Arc","tmdb":""},{"id":"production","name":"Production","tmdb":""},{"id":"tv","name":"TV","tmdb":""},'
        . '{"id":"alternate","name":"Alternate","tmdb":"","tvdb":"alternate"},{"id":"regional","name":"Regional","tmdb":"","tvdb":"regional"},'
        . '{"id":"altdvd","name":"Alternate DVD","tmdb":"","tvdb":"altdvd"}]';

    /** The orders an Emby server offers for every series under Display order. */
    public const string EMBY_ORDERS = '[{"id":"","name":"Aired","tmdb":"aired","tvdb":"aired"},{"id":"Absolute","name":"Absolute","tmdb":"","tvdb":"absolute"},'
        . '{"id":"Dvd","name":"DVD","tmdb":"","tvdb":"dvd"}]';

    /**
     * Gives each Jellyfin and Emby series the orders its server offers, which a sync writes from this
     * version on, because a sync that finds a series unchanged does not write it again, and until a
     * row holds them the Episode Matching card says the server's orders are not read and Closest does
     * not count them.
     *
     * @return Result<null>|null the failure, or null when every series has them
     */
    private static function offerDisplayOrders(SqliteConnection $db): ?Result
    {
        foreach (['jellyfin' => self::JELLYFIN_ORDERS, 'emby' => self::EMBY_ORDERS] as $service => $orders) {
            $statement = $db->prepare("UPDATE mediaserver_titles SET remote_episode_orders_json = :orders
                WHERE service = :service AND remote_episode_orders_json IS NULL
                  AND media_title_id IN (SELECT id FROM media_titles WHERE kind = 'series')");
            if ($statement === false) {
                return Result::databaseFailure('Could not prepare the display orders of ' . $service . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $statement->bindValue(':orders', $orders, SQLITE3_TEXT);
            $statement->bindValue(':service', $service, SQLITE3_TEXT);
            $done = $statement->execute();
            $statement->close();
            if ($done === false) {
                return self::failure('Could not give the ' . $service . ' series the display orders their server offers: ' . $db->lastErrorMsg());
            }
        }

        return null;
    }

    // The end of the display orders block.

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
