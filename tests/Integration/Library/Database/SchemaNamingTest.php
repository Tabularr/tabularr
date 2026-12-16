<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Checks the names in both databases built by the current fresh-schema path against
 * CODING_STANDARDS "Schema naming". The violation list is empty, so a step that adds a name
 * outside the rule fails here.
 */
final class SchemaNamingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Each family a table's name may start with, and what its rows belong to.
     *
     * @var array<string, string>
     */
    private const array FAMILIES = [
        'api'              => 'A caller of the public API.',
        'app'              => 'Tabularr itself.',
        'cache'            => 'A stored answer Tabularr can make again.',
        'connection'       => 'A connection of config.json.',
        'directory'        => 'A directory Tabularr writes into.',
        'event'            => 'An event on the Events page.',
        'job'              => 'One run of a task, and what goes with that run.',
        'library'          => 'A library or work folder of config.json.',
        'login'            => 'A sign-in attempt.',
        'media'            => 'The identity chain, and what is kept per title, entry, and file.',
        'mediainfo'        => 'What MediaInfo reads from a file.',
        'mediamanager'     => 'What a media manager such as Sonarr, Radarr, or Lidarr holds.',
        'mediaserver'      => 'What a media server such as Plex, Jellyfin, or Emby holds.',
        'metadataprovider' => 'What a metadata provider such as TMDB or TheTVDB holds.',
        'nfo'              => 'An NFO file and what it says.',
        'notice'           => 'A dismissed notice, or a refresh an upgrade owes.',
        'notification'     => 'Where notifications go, and what was sent.',
        'people'           => 'A person named in credits.',
        'plexmatch'        => 'A .plexmatch file Tabularr wrote.',
        'process'          => 'A background process.',
        'scan'             => 'A library scan, and what it found or still owes.',
        'schedule'         => 'A schedule.',
        'script'           => 'A file in the tasks folder.',
        'shared'           => 'A value many rows share.',
        'staged'           => 'An output waiting for Accept or Reject.',
        'system'           => 'A record of the whole installation, such as a backup.',
        'tag'              => 'A tag, its rules, and its links to remote tags.',
        'task'             => 'A task, and what is kept past its runs.',
        'temp'             => 'A temp file Tabularr handed out.',
        'title_tag'        => "A tag's state on one title: the removal it holds and the history of its changes.",
        'trigger'          => 'A webhook trigger.',
        'ui'               => 'A preset of the web UI.',
        'user'             => 'The sign-in account.',
        'watch'            => 'What the folder watcher can watch.',
    ];

    /**
     * Words a table's name never uses, each with the word that says it.
     *
     * @var array<string, string>
     */
    private const array RETIRED_WORDS = [
        'pending' => 'owed',
        'debt'    => 'owed',
        'debts'   => 'owed',
        'keep'    => 'choices',
        'keeps'   => 'choices',
        'miss'    => 'absences, or unmatched',
        'misses'  => 'absences, or unmatched',
        'probe'   => 'absences',
        'probes'  => 'absences',
    ];

    /**
     * Tables a retired word fits, each with its reason.
     *
     * @var array<string, string>
     */
    private const array RETIRED_WORD_EXCEPTIONS = [
        'runtime.directory_write_probes' => 'A row is a real probe, a file Tabularr wrote to learn whether it can.',
    ];

    /** @var list<string> Words that name a service or a brand, which a family never is. */
    private const array SERVICE_WORDS = ['sonarr', 'radarr', 'lidarr', 'servarr', 'plex', 'jellyfin', 'emby', 'tmdb', 'tvdb', 'trakt'];

    /** @var list<string> The ids the services issue to everyone, which keep the service's name. */
    private const array SERVICE_ID_COLUMNS = ['tmdb_id', 'tvdb_id'];

    /**
     * Config keys and external field vocabularies keep their source spelling.
     * A canonical app field is not exempt merely because its value came from a source.
     *
     * @var list<string>
     */
    private const array SOURCE_ENUM_COLUMNS = [
        'main.connections.type',
        'main.library_paths.media_type',
        'main.mediamanager_titles.album_type',
        'main.mediamanager_released_titles.series_type',
        'main.mediamanager_titles.series_type',
        'main.mediaserver_libraries.library_type',
        'main.mediaserver_titles.library_type',
        'main.mediainfo_music_tags.cover_type',
        'main.nfo_titles.album_type',
        'main.mediainfo_music_tags.release_type',
        'main.mediainfo_video_tracks.scan_type',
    ];

    /**
     * Columns that store a value `Json::encode*()` made and keep another name, each with its reason.
     *
     * @var array<string, string>
     */
    private const array ENCODED_WITHOUT_SUFFIX = [
        'app_settings.setting_value' => 'A setting value may have several formats, so it is not a JSON column.',
    ];

    /** @var list<string> */
    private const array CURRENT_VIOLATIONS = [];

    private ?MainDatabase $library = null;

    protected function tearDown(): void
    {
        $this->library?->close();
        $this->library = null;
    }

    public function testFreshSchemaNamesMatchTheStandard(): void
    {
        $db = $this->freshSchema();
        [$columns, $issues] = $this->inspect($db);

        self::assertSame([], array_values(array_diff(self::SOURCE_ENUM_COLUMNS, $columns)), 'An outside-owned enum column left the fresh schema. Recheck the exemption.');
        self::assertSame(self::CURRENT_VIOLATIONS, $issues, 'Name it as CODING_STANDARDS "Schema naming" says: its family first, then what a row is.');
    }

    public function testInspectorFindsNewAppOwnedNames(): void
    {
        $db = $this->freshSchema();
        self::assertTrue($db->exec('CREATE TABLE audit_record (id INTEGER PRIMARY KEY, is_deleted INTEGER, event_type TEXT, "BadName" TEXT)'));
        self::assertTrue($db->exec('CREATE TABLE scan_pending_reads (id INTEGER PRIMARY KEY)'));
        self::assertTrue($db->exec('CREATE TABLE plex_artist_folders (id INTEGER PRIMARY KEY, sonarr_series_id INTEGER, tmdb_id INTEGER)'));

        [, $issues] = $this->inspect($db);

        self::assertContains('column-name:main.audit_record.BadName', $issues);
        self::assertContains('enum:main.audit_record.event_type', $issues);
        self::assertContains('soft-delete:main.audit_record.is_deleted', $issues);
        self::assertContains('table:main.audit_record', $issues);
        self::assertContains('family:main.audit_record', $issues);
        self::assertContains('retired-word:main.scan_pending_reads (pending, say owed)', $issues);
        self::assertContains('family:main.plex_artist_folders', $issues);
        self::assertContains('service:main.plex_artist_folders', $issues);
        self::assertContains('service:main.plex_artist_folders.sonarr_series_id', $issues);
        self::assertNotContains('service:main.plex_artist_folders.tmdb_id', $issues);
    }

    public function testAFamilyNoTableUsesIsFound(): void
    {
        self::assertSame([], $this->unusedFamilies($this->freshSchema()), 'Remove the family from the list, or name the table it is for.');

        $db = $this->freshSchema();
        self::assertTrue($db->exec('DROP TABLE runtime.watch_scope_paths'));
        self::assertSame(['watch'], $this->unusedFamilies($db));
    }

    public function testEveryJsonColumnOfTheSchemaEndsInJsonAndEveryColumnWrittenAsJsonDoes(): void
    {
        [$columns] = $this->inspect($this->freshSchema());
        $jsonColumns = array_values(array_filter($columns, static fn(string $column): bool => str_ends_with($column, '_json')));
        self::assertGreaterThan(90, count($jsonColumns), 'The schema names its JSON columns, so the check sees them.');

        $written = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = str_replace('\\', '/', $file->getPathname());
            if (!str_ends_with($path, '.php') || str_contains($path, '/Core/Database/Migration/')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'Json::encode')) {
                continue;
            }
            foreach (self::columnsWrittenAsJson($source) as $column) {
                $written[$column] = true;
            }
        }
        $written = array_diff(array_keys($written), array_keys(self::ENCODED_WITHOUT_SUFFIX));

        self::assertSame([], array_values($written), 'A column that stores JSON ends in _json.');
    }

    public function testAColumnWrittenAsJsonWithoutTheSuffixIsFound(): void
    {
        $source = <<<'PHP'
            $folders = Json::encode($roots);
            $this->runner->execute(
                'INSERT INTO "runtime"."title_folder_root_reads" (connection_config_key, root_folders, read_at)
                 VALUES (:key, :roots, :now)',
                [':key' => [$key, SQLITE3_TEXT], ':roots' => [$folders, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            );
            $this->runner->execute('UPDATE ui_presets SET config = :config WHERE id = :id', [':config' => [Json::encodeStored($config), SQLITE3_TEXT], ':id' => [1, SQLITE3_INTEGER]]);
            $this->runner->execute('UPDATE jobs SET options_json = :options, latest = :latest WHERE id = :id', [':options' => [Json::encode($options), SQLITE3_TEXT], ':latest' => [$folders === '' ? 0 : 1, SQLITE3_INTEGER]]);
            PHP;

        self::assertSame(['title_folder_root_reads.root_folders', 'ui_presets.config'], self::columnsWrittenAsJson($source));
    }

    /**
     * `table.column` of each column an INSERT or UPDATE in `$source` gives a value that
     * `Json::encode*()` made, directly or through a variable that holds one, and that does not end
     * in `_json`.
     *
     * @return list<string>
     */
    private static function columnsWrittenAsJson(string $source): array
    {
        preg_match_all('/\$(\w+)\s*=\s*(?:\(string\)\s*)?[\w\\\\]*Json::encode\w*\(/', $source, $assigned);
        $encoded = array_fill_keys($assigned[1], true);

        // Each statement's values are bound after it and before the next one, because two
        // statements of a file may use one placeholder name for different columns.
        $statements = [];
        preg_match_all('/INSERT\s+(?:OR\s+\w+\s+)?INTO\s+(?:"?\w+"?\.)?"?(\w+)"?\s*\(([^)]*)\)\s*VALUES\s*\(([^)]*)\)/i', $source, $inserts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($inserts as $insert) {
            $names = array_map('trim', explode(',', $insert[2][0]));
            $values = array_map('trim', explode(',', $insert[3][0]));
            $statements[$insert[0][1]] = count($names) === count($values)
                ? array_map(static fn(string $name, string $value): array => [$insert[1][0], $name, $value], $names, $values)
                : [];
        }
        preg_match_all('/UPDATE\s+(?:"?\w+"?\.)?"?(\w+)"?\s+SET\s+(.*?)\s+WHERE/is', $source, $updates, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($updates as $update) {
            preg_match_all('/(\w+)\s*=\s*(:\w+)/', $update[2][0], $sets, PREG_SET_ORDER);
            $statements[$update[0][1]] = array_map(static fn(array $set): array => [$update[1][0], $set[1], $set[2]], $sets);
        }
        ksort($statements);
        $starts = array_keys($statements);

        $found = [];
        foreach (array_values($statements) as $i => $writes) {
            $from = $starts[$i];
            $window = substr($source, $from, ($starts[$i + 1] ?? strlen($source)) - $from);
            $bound = [];
            preg_match_all('/[\'"](:\w+)[\'"]\s*=>\s*(\[?[^,\]\n]*)/', $window, $pairs, PREG_SET_ORDER);
            preg_match_all('/bindValue\(\s*[\'"](:\w+)[\'"]\s*,\s*([^,\n]*)/', $window, $binds, PREG_SET_ORDER);
            foreach ([...$pairs, ...$binds] as $pair) {
                $bound[$pair[1]][] = trim($pair[2]);
            }
            foreach ($writes as [$table, $name, $placeholder]) {
                if (str_ends_with($name, '_json') || preg_match('/^:\w+$/D', $placeholder) !== 1) {
                    continue;
                }
                if (self::holdsJson($bound[$placeholder] ?? [], $encoded)) {
                    $found[] = $table . '.' . $name;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Whether one of a placeholder's bound values is what `Json::encode*()` made.
     *
     * @param list<string> $values
     * @param array<string, true> $encoded the variables that hold such a value
     */
    private static function holdsJson(array $values, array $encoded): bool
    {
        foreach ($values as $value) {
            if (str_contains($value, 'Json::encode')) {
                return true;
            }
            if (preg_match('/^\[?\s*\$(\w+)\s*(?:,|\]|$)/', $value, $variable) === 1 && isset($encoded[$variable[1]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{list<string>, list<string>} Existing columns and naming violations.
     */
    private function inspect(SqliteConnection $db): array
    {
        $columns = [];
        $issues = [];

        foreach ($this->tables($db) as $tableName) {
            [$schema, $table] = explode('.', $tableName, 2);
            if (preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/D', $table) !== 1) {
                $issues[] = 'table-name:' . $tableName;
            }
            if (!str_ends_with($table, 's') && $table !== 'people' && !str_ends_with($table, '_people')) {
                $issues[] = 'table:' . $tableName;
            }
            if (self::familyOf($table) === null) {
                $issues[] = 'family:' . $tableName;
            }
            $words = explode('_', $table);
            foreach (self::RETIRED_WORDS as $retired => $word) {
                if (in_array($retired, $words, true) && !isset(self::RETIRED_WORD_EXCEPTIONS[$tableName])) {
                    $issues[] = 'retired-word:' . $tableName . ' (' . $retired . ', say ' . $word . ')';
                }
            }
            if (array_intersect(self::SERVICE_WORDS, $words) !== []) {
                $issues[] = 'service:' . $tableName;
            }

            $quotedTable = str_replace('"', '""', $table);
            $info = $db->query("PRAGMA \"{$schema}\".table_xinfo(\"{$quotedTable}\")");
            self::assertNotFalse($info);
            while ($columnRow = $info->fetchArray(SQLITE3_ASSOC)) {
                $column = RowCast::string($columnRow['name'] ?? null);
                $name = $tableName . '.' . $column;
                $columns[] = $name;
                if (preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/D', $column) !== 1) {
                    $issues[] = 'column-name:' . $name;
                }
                if ($column === 'is_deleted') {
                    $issues[] = 'soft-delete:' . $name;
                }
                if (($column === 'type' || str_ends_with($column, '_type')) && !in_array($name, self::SOURCE_ENUM_COLUMNS, true)) {
                    $issues[] = 'enum:' . $name;
                }
                $isServiceId = in_array($column, self::SERVICE_ID_COLUMNS, true) || str_starts_with($column, 'rating_');
                if (!$isServiceId && array_intersect(self::SERVICE_WORDS, explode('_', $column)) !== []) {
                    $issues[] = 'service:' . $name;
                }
            }
            $info->finalize();
        }

        sort($columns);
        sort($issues);

        return [$columns, $issues];
    }

    /** @return list<string> */
    private function unusedFamilies(SqliteConnection $db): array
    {
        $used = [];
        foreach ($this->tables($db) as $tableName) {
            $used[self::familyOf(explode('.', $tableName, 2)[1]) ?? ''] = true;
        }

        return array_values(array_diff(array_keys(self::FAMILIES), array_keys($used)));
    }

    /** The family a table's name starts with, the longest that fits, or null. */
    private static function familyOf(string $table): ?string
    {
        $found = null;
        foreach (array_keys(self::FAMILIES) as $family) {
            $plural = match (true) {
                $family === 'people'       => 'people',
                str_ends_with($family, 'y') => substr($family, 0, -1) . 'ies',
                default                    => $family . 's',
            };
            if (($table === $plural || str_starts_with($table, $family . '_')) && strlen($family) > strlen($found ?? '')) {
                $found = $family;
            }
        }

        return $found;
    }

    /** @return list<string> Every app table of both databases, as `schema.table`. */
    private function tables(SqliteConnection $db): array
    {
        $tables = [];
        foreach (['main', 'runtime'] as $schema) {
            $result = $db->query("SELECT name FROM \"{$schema}\".sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE 'fts5_%' ORDER BY name");
            self::assertNotFalse($result);
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $tables[] = $schema . '.' . RowCast::string($row['name'] ?? null);
            }
            $result->finalize();
        }

        return $tables;
    }

    private function freshSchema(): SqliteConnection
    {
        $this->library?->close();
        $dir = $this->createTemporaryDirectory('schema-naming');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);

        $this->library = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->library,
            $logger,
            new RuntimeDatabase($logger, $dir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $this->library->getDb();
    }
}
