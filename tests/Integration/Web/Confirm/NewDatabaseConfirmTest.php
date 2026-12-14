<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Web\Confirm\NewDatabase;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The database recovery page lists what starts over with a new database.
 *
 * A new database takes the whole file, so what it takes is every table a database has. A table
 * added later fails here until a line of the list covers it or this test says why none does.
 */
final class NewDatabaseConfirmTest extends ControllerDatabaseTest
{
    use AssertsConsequences;

    /** A new database starts these over and the reader loses nothing by it. */
    private const array UNLISTED = [
        'app_table_changes' => 'a cache version',
        'cache_episode_order_group_marks' => 'a cache, which a new database starts over',
        'cache_episode_order_groups' => 'a cache, which a new database starts over',
        'cache_folder_counts' => 'a cache',
        'cache_library_totals' => 'a cache',
        'cache_versions' => 'cache versions',
        'connection_data_clears' => 'the data it counts goes with the database',
        'connection_owed_file_dates' => 'the file dates a media server owes, which a new database works out from its own rows',
        'connection_owed_title_merges' => 'the merges a connection turned on or off owes, which a new database works out from its own rows',
        'connection_versions' => 'the next check of each connection fills it',
        'connections' => 'written from config.json at the next start',
        'fts5_search_entries' => 'the search index, built from the rows',
        'fts5_search_file_names' => 'the search index, built from the rows',
        'fts5_search_people' => 'the search index, built from the rows',
        'fts5_search_title_names' => 'the search index, built from the rows',
        'fts5_search_titles' => 'the search index, built from the rows',
        'job_path_locks' => 'held only while a run works',
        'libraries' => 'written from config.json at the next start',
        'library_file_generations' => 'a cache version',
        'library_path_media_servers' => 'written from config.json at the next start',
        'library_paths' => 'written from config.json at the next start',
        'login_attempts' => 'the sign-in limit counts from zero',
        'media_change_marks' => 'the marks of the change journal, whose new token builds every kept Folder view again',
        'media_changes' => 'a journal of changed files, which only the kept Folder views read',
        'process_leases' => 'held only while a process runs',
        'system_backups' => 'the backup folder is indexed again',
    ];

    public function testTheListCoversEveryTableOfADatabase(): void
    {
        $tables = [];
        $rows = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $name = $row['name'];
            self::assertIsString($name);
            // The tables SQLite keeps an FTS5 index in belong to the index of their name.
            $tables[] = preg_replace('/^(fts5_\w+?)_(?:config|content|data|docsize|idx)$/', '$1', $name) ?? $name;
        }

        self::assertConfirmListsTheWrites(NewDatabase::cases(), array_values(array_unique($tables)), self::UNLISTED);
    }
}
