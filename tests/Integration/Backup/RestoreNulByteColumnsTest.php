<?php

declare(strict_types=1);

namespace Tests\Integration\Backup;

use App\Backup\BackupStaging;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the restore's check for a NUL byte to every column of tabularr.db that holds a path or a
 * file name, as docs/PATHS.md "Names with a NUL byte" says a restore refuses such a backup whole.
 *
 * A restore takes a whole database in, so a path column the check does not read lets a path with
 * the byte reach the disk, a script, or config.json. The case builds the current schema, finds
 * every column whose name says it holds a path, a folder, or a file name, and fails on one that
 * {@see BackupStaging::nulByteColumns()} does not read and {@see NOT_A_FILE_PATH} does not name.
 */
final class RestoreNulByteColumnsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The words a column's name holds when the column may hold a path or a file name. */
    private const string PATH_LIKE = '/path|dir|folder|file_?name|root|location/i';

    /**
     * The columns whose names look like a path's but that hold no path to a file, each with why.
     *
     * @var array<string, string>
     */
    private const array NOT_A_FILE_PATH = [
        'cache_folder_counts.total_dirs' => 'A count of folders.',
        'fts5_search_file_names.filename' => 'The index of media_files.filename, which reads the name from media_files and keeps no copy of its own.',
        'library_path_media_servers.library_path_id' => 'The ID of a library path.',
        'media_title_people.provider_photo_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'metadataprovider_entries.still_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'metadataprovider_entries.directors_json' => 'Names of people; "dir" is part of "directors".',
        'metadataprovider_titles.poster_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'metadataprovider_titles.backdrop_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'metadataprovider_titles.banner_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'metadataprovider_volumes.poster_path' => 'Part of a provider\'s image URL, and the image is cached under a hash.',
        'tag_mappings.direction' => 'Which way a tag maps; "dir" is part of "direction".',
        'tag_sync_connections.direction_kind' => 'Which way a tag syncs; "dir" is part of "direction".',
        'triggers.retired_hook_path' => 'The path of a URL Tabularr answered, which names no file.',
    ];

    public function testTheRestoreReadsEveryColumnThatHoldsAPath(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('restore-nul-columns'));
        $library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $db = $library->getDb();

        $read = [];
        foreach (BackupStaging::nulByteColumns() as [$table, $column]) {
            $read[$table . '.' . $column] = true;
        }
        $unread = [];
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        self::assertNotFalse($tables);
        while (is_array($row = $tables->fetchArray(SQLITE3_ASSOC))) {
            $table = Cast::toString($row['name'] ?? '');
            $columns = $db->query("SELECT name FROM pragma_table_info('" . str_replace("'", "''", $table) . "')");
            self::assertNotFalse($columns);
            while (is_array($column = $columns->fetchArray(SQLITE3_ASSOC))) {
                $name = $table . '.' . Cast::toString($column['name'] ?? '');
                if (preg_match(self::PATH_LIKE, Cast::toString($column['name'] ?? '')) === 1 && !isset($read[$name]) && !isset(self::NOT_A_FILE_PATH[$name])) {
                    $unread[] = $name;
                }
            }
            $columns->finalize();
        }
        $tables->finalize();
        $library->close();

        self::assertSame([], $unread, 'A restore does not read these for a NUL byte. Add each that holds a path to BackupStaging::OTHER_PATH_COLUMNS or OTHER_JSON_PATH_COLUMNS, or name it in NOT_A_FILE_PATH with the reason it holds none.');
    }

    public function testEveryColumnNamedAsNotAFilePathStillExists(): void
    {
        foreach (array_keys(self::NOT_A_FILE_PATH) as $name) {
            self::assertMatchesRegularExpression(self::PATH_LIKE, explode('.', $name)[1], $name . ' no longer looks like a path, so its entry is out of date.');
        }
    }
}
