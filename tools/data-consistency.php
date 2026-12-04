<?php

declare(strict_types=1);

use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;

require_once __DIR__ . '/../vendor/autoload.php';

/** Builds read-only consistency queries and returns bounded examples for each result. */
final class DataConsistencyAudit
{
    /** @var array<string, array<string, array{name: string, type: string, pk: int}>> */
    private array $tables = [];

    /** Registers pure SQL functions and discovers the attached database schemas. */
    public function __construct(private readonly SqliteConnection $db)
    {
        $db->createFunction('audit_normalize_path', PathNormalizer::normalize(...), 1, SQLITE3_DETERMINISTIC);
        $db->createFunction('audit_lower', UnicodeLower::lower(...), 1, SQLITE3_DETERMINISTIC);
        $db->createFunction('audit_multiple_ids', self::multipleIds(...), 1, SQLITE3_DETERMINISTIC);
        foreach (self::rows($db, 'PRAGMA table_list') as $table) {
            $schema = RowCast::string($table['schema']);
            $name = RowCast::string($table['name']);
            if (!in_array($schema, ['main', 'runtime'], true) || $table['type'] !== 'table' || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            $key = $schema . '.' . $name;
            $this->tables[$key] = [];
            foreach (self::rows($db, 'PRAGMA ' . self::quote($schema) . '.table_info(' . self::quote($name) . ')') as $column) {
                $this->tables[$key][RowCast::string($column['name'])] = [
                    'name' => RowCast::string($column['name']), 'type' => RowCast::string($column['type']), 'pk' => RowCast::int($column['pk']),
                ];
            }
        }
        ksort($this->tables);
    }

    /** Opens existing files without the factory's writable configuration or app bootstrap. */
    public static function open(string $path): SqliteConnection
    {
        $main = self::databasePath($path);
        $runtime = self::databasePath(dirname($main) . '/runtime.db');
        $db = new SqliteConnection($main, SQLITE3_OPEN_READONLY);
        $statement = $db->prepare('ATTACH DATABASE :path AS runtime');
        if ($statement === false) {
            throw new RuntimeException($db->lastErrorMsg());
        }
        $statement->bindValue(':path', self::uri($runtime), SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            throw new RuntimeException($db->lastErrorMsg());
        }
        $result->finalize();
        $statement->close();
        return $db;
    }

    /** @return array<string, string> One SELECT returns a count and at most five example ids. */
    public function queries(): array
    {
        foreach (['media_titles', 'media_volumes', 'media_entries', 'media_items', 'media_entry_items', 'media_files', 'people', 'jobs', 'media_title_tags', 'mediaserver_labels', 'mediamanager_tags'] as $table) {
            if (!isset($this->tables['main.' . $table])) {
                throw new RuntimeException('Required table is missing: ' . $table);
            }
        }
        foreach (['job_logs', 'job_files'] as $table) {
            if (!isset($this->tables['runtime.' . $table])) {
                throw new RuntimeException('Required table is missing: runtime.' . $table);
            }
        }
        $queries = [];
        $parents = [
            'media_volumes' => ['media_title_id' => 'media_titles'],
            'media_entries' => ['media_volume_id' => 'media_volumes', 'media_title_id' => 'media_titles'],
            'media_items' => ['media_title_id' => 'media_titles'],
            'media_entry_items' => ['media_entry_id' => 'media_entries', 'media_item_id' => 'media_items', 'media_title_id' => 'media_titles'],
            'media_files' => ['media_item_id' => 'media_items'],
        ];
        foreach ($parents as $table => $links) {
            foreach ($links as $column => $parent) {
                $queries['identity.' . $table . '.' . $column] = $this->parentQuery('main.' . $table, $column, 'main.' . $parent, false);
            }
        }
        $queries['identity.entry_title_mismatch'] = self::summary('SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE e.media_title_id IS NOT v.media_title_id');
        $queries['identity.junction_title_mismatch'] = self::summary("SELECT CAST(j.media_entry_id AS TEXT) || ':' || j.media_item_id AS id FROM media_entry_items j JOIN media_entries e ON e.id = j.media_entry_id JOIN media_items i ON i.id = j.media_item_id WHERE j.media_title_id IS NOT e.media_title_id OR j.media_title_id IS NOT i.media_title_id");
        $targets = [
            'media_file_id' => 'media_files', 'media_title_id' => 'media_titles', 'media_entry_id' => 'media_entries',
            'media_volume_id' => 'media_volumes', 'mediainfo_video_track_id' => 'mediainfo_video_tracks',
            'mediamanager_file_id' => 'mediamanager_files',
        ];
        foreach ($this->tables as $table => $columns) {
            $name = explode('.', $table)[1];
            if (!preg_match('/^(mediaserver_|mediamanager_|mediainfo_)/', $name) && $name !== 'media_title_tags') {
                continue;
            }
            foreach ($targets as $column => $parent) {
                if (isset($columns[$column])) {
                    $queries['satellite.' . $table . '.' . $column] = $this->parentQuery($table, $column, 'main.' . $parent, true);
                }
            }
            foreach (['mediainfo_video_track_id' => 'mediainfo_video_tracks', 'mediamanager_file_id' => 'mediamanager_files'] as $column => $parent) {
                if (isset($columns[$column])) {
                    $queries['satellite.' . $table . '.live_file'] = self::summary('SELECT ' . $this->id($table, 's') . ' AS id FROM ' . self::table($table) . ' s JOIN ' . self::quote($parent) . ' p ON p.id = s.' . self::quote($column) . ' LEFT JOIN media_files f ON f.id = p.media_file_id WHERE f.id IS NULL OR f.deleted_at IS NOT NULL');
                }
            }
        }
        $queries['satellite.media_title_tags.tag_id'] = $this->parentQuery('main.media_title_tags', 'tag_id', 'main.tags', false);
        foreach (SharedStrings::kinds() as $kind) {
            foreach (SharedStrings::references($kind) as [$table, $column]) {
                $queries['shared_strings.' . $table . '.' . $column] = self::summary('SELECT ' . $this->id('main.' . $table, 's') . ' AS id FROM ' . self::quote($table) . ' s'
                    . ' WHERE s.' . self::quote($column) . ' IS NOT NULL AND NOT EXISTS (SELECT 1 FROM shared_strings ss WHERE ss.id = s.' . self::quote($column) . ' AND ss.kind = ' . $kind . ')');
            }
        }
        // Namesakes with distinct MusicBrainz ids or distinct Plex person keys are separate
        // people. A group counts when two of its people share a Plex key or carry none.
        $queries['people.duplicate_names'] = self::summary("SELECT MIN(id) AS id FROM people GROUP BY name COLLATE NOCASE HAVING COUNT(*) > 1"
            . " AND COUNT(DISTINCT NULLIF(audit_lower(trim(COALESCE(musicbrainz_artist_id, ''))), '')) <= 1"
            . " AND COUNT(*) > COUNT(DISTINCT NULLIF(trim(COALESCE(mediaserver_person_key, '')), ''))");
        $queries['people.duplicate_musicbrainz_id'] = self::summary("SELECT MIN(id) AS id FROM people WHERE musicbrainz_artist_id IS NOT NULL AND trim(musicbrainz_artist_id) <> '' GROUP BY audit_lower(musicbrainz_artist_id) HAVING COUNT(*) > 1");
        foreach (['musicbrainz_artist_id', 'mediaserver_person_key'] as $column) {
            $queries['people.multiple_ids.' . $column] = self::summary('SELECT id FROM people WHERE audit_multiple_ids(' . self::quote($column) . ') = 1');
        }
        $queries['tags.mediaserver_label_count'] = self::summary("SELECT l.id FROM mediaserver_labels l LEFT JOIN (
            SELECT m.connection_id, audit_lower(CAST(j.value AS TEXT)) AS name, COUNT(DISTINCT m.media_title_id) AS n
            FROM mediaserver_titles m JOIN json_each(CASE WHEN json_valid(m.labels_json) THEN m.labels_json ELSE '[]' END) j
            GROUP BY m.connection_id, audit_lower(CAST(j.value AS TEXT))
            ) c ON c.connection_id = l.connection_id AND c.name = audit_lower(l.name)
            WHERE l.title_count IS NOT COALESCE(c.n, 0)");
        $queries['tags.mediamanager_tag_count'] = self::summary("SELECT t.id FROM mediamanager_tags t LEFT JOIN (
            SELECT m.connection_id, CAST(j.value AS TEXT) AS remote_tag_id, COUNT(DISTINCT m.media_title_id) AS n
            FROM mediamanager_titles m JOIN json_each(CASE WHEN json_valid(m.tags_json) THEN m.tags_json ELSE '[]' END) j
            GROUP BY m.connection_id, CAST(j.value AS TEXT)
            ) c ON c.connection_id = t.connection_id AND c.remote_tag_id = t.remote_tag_id
            WHERE t.title_count IS NOT COALESCE(c.n, 0)");
        $queries['paths.noncanonical'] = self::summary('SELECT id FROM media_files WHERE deleted_at IS NULL AND file_path IS NOT audit_normalize_path(file_path)');
        $queries['paths.separator_pairs'] = self::summary("WITH paths AS MATERIALIZED (SELECT id, file_path, replace(file_path, char(92), '/') AS k FROM media_files WHERE deleted_at IS NULL) SELECT CAST(a.id AS TEXT) || ':' || b.id AS id
            FROM paths a JOIN paths b
            ON b.k = a.k AND b.id > a.id WHERE a.file_path <> b.file_path");
        foreach (['running' => 'started_at', 'queued' => 'queued_at'] as $status => $column) {
            $queries['jobs.stale_' . $status] = self::summary("SELECT id FROM jobs WHERE status = '" . $status . "' AND julianday(COALESCE(" . self::quote($column) . ", created_at)) < julianday('now', '-1 day')");
        }
        foreach (['job_logs', 'job_files', 'job_data_groups'] as $table) {
            $queries['jobs.runtime.' . $table . '.job_id'] = $this->parentQuery('runtime.' . $table, 'job_id', 'main.jobs', false);
        }
        foreach ($this->tables as $table => $columns) {
            foreach ($columns as $column => $info) {
                if ($table === 'runtime.events' && in_array($column, ['created_at', 'last_at'], true)) {
                    continue;
                }
                if (!str_ends_with($column, '_at') || strtoupper($info['type']) !== 'TEXT' || $column === 'originally_available_at') {
                    continue;
                }
                $value = self::quote($column);
                $queries['datetime.' . $table . '.' . $column] = self::summary('SELECT ' . $this->id($table) . ' AS id FROM ' . self::table($table)
                    . ' WHERE ' . $value . ' IS NOT NULL AND (typeof(' . $value . ") <> 'text' OR length(" . $value . ') <> 19 OR '
                    . $value . " NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]' OR "
                    . 'datetime(' . $value . ', \'+0 seconds\') IS NOT ' . $value . ')');
            }
        }
        // EventBuffer owns millisecond UTC timestamps rather than DbClock's second precision.
        foreach (['created_at', 'last_at'] as $column) {
            $value = self::quote($column);
            $queries['event_timestamp.runtime.events.' . $column] = self::summary('SELECT id FROM runtime.events WHERE '
                . 'typeof(' . $value . ") <> 'text' OR length(" . $value . ') <> 23 OR '
                . $value . " NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9].[0-9][0-9][0-9]' OR "
                . 'datetime(substr(' . $value . ', 1, 19), \'+0 seconds\') IS NOT substr(' . $value . ', 1, 19)');
        }
        return $queries;
    }

    /** @return array<string, array{count: int, examples: list<string>}> */
    public function run(): array
    {
        $results = [];
        foreach ($this->queries() as $name => $query) {
            $row = self::rows($this->db, $query)[0];
            $examples = json_decode(RowCast::string($row['examples']), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($examples) || !array_is_list($examples)) {
                throw new RuntimeException('The audit query returns an invalid example list: ' . $name);
            }
            $results[$name] = ['count' => RowCast::int($row['count']), 'examples' => array_map(RowCast::string(...), $examples)];
        }
        return $results;
    }

    /** Counts duplicate groups or violating rows, with deterministic bounded examples. */
    private static function summary(string $bad): string
    {
        return 'WITH bad AS MATERIALIZED (' . $bad . ') SELECT COUNT(*) AS count, '
            . "(SELECT json_group_array(id) FROM (SELECT id FROM bad ORDER BY id LIMIT 5)) AS examples FROM bad";
    }

    /** Finds rows whose referenced parent is absent or soft-deleted. */
    private function parentQuery(string $table, string $column, string $parent, bool $softDeleted): string
    {
        $bad = 'p.id IS NULL';
        if ($softDeleted && isset($this->tables[$parent]['deleted_at'])) {
            $bad .= ' OR p.deleted_at IS NOT NULL';
        }
        return self::summary('SELECT ' . $this->id($table, 's') . ' AS id FROM ' . self::table($table) . ' s LEFT JOIN '
            . self::table($parent) . ' p ON p.id = s.' . self::quote($column) . ' WHERE s.' . self::quote($column) . ' IS NOT NULL AND (' . $bad . ')');
    }

    /** Composite keys identify junction rows without relying on SQLite rowid allocation. */
    private function id(string $table, string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        if (isset($this->tables[$table]['id'])) {
            return $prefix . 'id';
        }
        $keys = array_filter($this->tables[$table], static fn(array $column): bool => $column['pk'] > 0);
        uasort($keys, static fn(array $a, array $b): int => $a['pk'] <=> $b['pk']);
        return $keys === [] ? $prefix . 'rowid' : implode(" || ':' || ", array_map(static fn(array $key): string => 'CAST(' . $prefix . self::quote($key['name']) . ' AS TEXT)', $keys));
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private static function table(string $table): string
    {
        return implode('.', array_map(self::quote(...), explode('.', $table)));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(SqliteConnection $db, string $query): array
    {
        $statement = $db->prepare($query);
        if ($statement === false) {
            throw new RuntimeException($db->lastErrorMsg() . ': ' . $query);
        }
        $result = $statement->execute();
        if ($result === false) {
            $statement->close();
            throw new RuntimeException($db->lastErrorMsg() . ': ' . $query);
        }
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();
        $statement->close();
        return $rows;
    }

    /** Rejects mapped remote drives before opening a database or resolving its target. */
    private static function databasePath(string $path): string
    {
        if (preg_match('/^[mh]:/i', $path)) {
            throw new RuntimeException('Remote database drives are refused.');
        }
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved) || preg_match('/^[mh]:/i', $resolved)) {
            throw new RuntimeException('Database must be an existing local file: ' . $path);
        }
        return $resolved;
    }

    private static function uri(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return 'file:' . str_replace(['%', '?', '#'], ['%25', '%3F', '%23'], $path) . '?mode=ro';
    }

    /** Detects repeated UUIDs and common list delimiters in scalar person identifier fields. */
    private static function multipleIds(?string $value): int
    {
        if ($value === null || trim($value) === '') {
            return 0;
        }
        $uuids = preg_match_all('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', $value);
        return $uuids > 1 || preg_match('/[,;|\r\n]|\S\s+\/\s+\S|^\s*\[/', $value) === 1 ? 1 : 0;
    }
}

if (realpath(Cast::toString($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        if (!isset($argv) || count($argv) !== 2) {
            throw new RuntimeException('Usage: php tools/data-consistency.php <tabularr.db>. The sibling runtime.db is required.');
        }
        $db = DataConsistencyAudit::open($argv[1]);
        $results = (new DataConsistencyAudit($db))->run();
        $exit = 0;
        foreach ($results as $name => $result) {
            fwrite(STDOUT, $name . ' count=' . $result['count'] . ' examples=' . json_encode($result['examples'], JSON_THROW_ON_ERROR) . "\n");
            if ($result['count'] > 0) {
                $exit = 1;
            }
        }
        $db->close();
        exit($exit);
    } catch (Throwable $error) {
        fwrite(STDERR, 'data-consistency: ' . $error->getMessage() . "\n");
        exit(2);
    }
}
