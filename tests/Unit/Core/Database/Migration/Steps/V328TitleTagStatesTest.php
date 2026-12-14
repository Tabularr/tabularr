<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V328TitleTagStates;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * The step folds the source rows of each title and tag into one state, gives each link a record of
 * every title its satellite holds the tag on, moves each queued send to its link, lists every item
 * unread, and drops the queue, and every title keeps exactly the tags it had. A second run finds
 * the new shape and changes nothing.
 *
 * The database is the current schema with `media_title_tags`, `tag_owed_pushes`, and
 * `tag_mapping_split_artists` put back in the shapes the step meets.
 */
final class V328TitleTagStatesTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $this->ddl = new SchemaDdlOperations($main, $logger);
        (new CurrentSchema($main, $this->ddl))->create();
        $this->exec(<<<'SQL'
DROP TABLE media_title_tags;
CREATE TABLE media_title_tags (
    media_title_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, source_kind TEXT NOT NULL, source_key TEXT NOT NULL,
    assigned_by_user_id INTEGER, reason TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    PRIMARY KEY (media_title_id, tag_id, source_kind, source_key));
CREATE TABLE tag_owed_pushes (
    id INTEGER PRIMARY KEY AUTOINCREMENT, mapping_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL,
    operation TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT, available_at TEXT NOT NULL,
    created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (mapping_id, media_title_id));
CREATE TABLE tag_mapping_split_artists (mapping_id INTEGER NOT NULL, artist_remote_id TEXT NOT NULL);
INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr'), (2, 'plex', 'Plex', 'plex');
INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES
    (1, 'anime', 'Anime', 'anime', '', ''), (2, 'kids', 'Kids', 'kids', '', ''), (3, 'hdr', 'HDR', 'hdr', '', '');
INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES
    (10, 'Ten', 'ten', '/m/10', 'movie', '', ''), (11, 'Eleven', 'eleven', '/m/11', 'movie', '', '');
INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES
    (5, 'bidirectional', 1, '7', 'anime', 1, '', ''), (6, 'bidirectional', 2, 'Kids', 'Kids', 2, '', '');
INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES
    (10, 1, 'sonarr', '110', '[7]', '', ''), (11, 1, 'sonarr', '111', '[]', '', '');
INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at) VALUES
    (10, 2, 'plex', 'rk-10', 'movie', '["kids"]', '', ''),
    (11, 2, 'plex', 'rk-11', 'movie', '["FAMILY", "Other"]', '', ''),
    (11, 2, 'plex', 'rk-11b', 'movie', 'not json', '', '');
INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '55', 'Family');
INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES
    (7, 'bidirectional', 2, '55', 'Family', 3, '', '');
INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at) VALUES
    (10, 1, 'integration', 'mapping:5', '2026-01-01', '2026-01-01'),
    (10, 1, 'manual', 'manual', '2026-01-02', '2026-01-02'),
    (10, 2, 'integration', 'mapping:6', '2026-01-03', '2026-01-03'),
    (11, 3, 'rule', '9', '2026-01-05', '2026-01-05'),
    (11, 3, 'integration', 'mapping:5', '2026-01-04', '2026-01-04');
INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at) VALUES
    (5, 11, 'add', 0, NULL, '2026-01-06', '', ''),
    (6, 11, 'remove', 6, 'Plex put it back.', '2026-01-06', '', '');
SQL);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachTitleKeepsItsTagsAsOneStateAndTheQueueMovesToItsLinks(): void
    {
        self::assertSame(328, (new V328TitleTagStates())->targetVersion());

        $this->apply();
        $first = $this->snapshot();
        $this->apply();

        self::assertSame(
            [
                [10, 1, 'person', '', '2026-01-01'],
                [10, 2, 'connection', '2', '2026-01-03'],
                [11, 3, 'rule', '9', '2026-01-04'],
            ],
            $first['states'],
            'A person stands for the change first, then a rule, then a link, at the oldest owner row\'s time.',
        );
        self::assertSame(
            [
                [5, 10, null, null, null, 0],
                [5, 11, null, 'add', 'waiting', 0],
                [6, 10, null, null, null, 0],
                [6, 11, null, 'remove', 'refused', 5],
                [7, 11, null, null, null, 0],
            ],
            $first['records'],
            'The satellite\'s pairs are unknown until the first read, and a refused send stays refused.',
        );
        self::assertSame([[1, 10, '110'], [1, 11, '111'], [2, 10, 'rk-10'], [2, 11, 'rk-11'], [2, 11, 'rk-11b']], $first['items']);
        self::assertSame([], $first['queue']);
        self::assertSame($first, $this->snapshot(), 'A second run changes nothing.');
    }

    /**
     * A library's labels are read once for all its links, not once for each link: a server with
     * hundreds of links and tens of thousands of titles, as the live server's Plex has 487 links
     * and 178,758 titles, records what each link holds in seconds rather than minutes.
     */
    public function testTheLabelsOfAServerWithManyLinksAreReadOnce(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex-3', 'Big Plex', 'plex')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
            SELECT 100 + value, 'tag-' || value, 'Tag ' || value, 'tag ' || value, '', '' FROM (WITH RECURSIVE n(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM n WHERE value < 300) SELECT value FROM n)");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            SELECT 100 + value, 'bidirectional', 3, 'Label ' || value, 'Label ' || value, 100 + value, '', '' FROM (WITH RECURSIVE n(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM n WHERE value < 300) SELECT value FROM n)");
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            SELECT 1000 + value, 'T' || value, 't' || value, '/m/t' || value, 'movie', '', '' FROM (WITH RECURSIVE n(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM n WHERE value < 40000) SELECT value FROM n)");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            SELECT 1000 + value, 3, 'plex', 'big-' || value, 'movie',
                   json_array('Label ' || (value % 300 + 1), 'label ' || ((value * 7 + 1) % 300 + 1), 'Unlinked'), '', ''
              FROM (WITH RECURSIVE n(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM n WHERE value < 40000) SELECT value FROM n)");

        $started = microtime(true);
        $this->apply();
        $seconds = microtime(true) - $started;

        self::assertSame([[80000]], $this->rows('SELECT COUNT(*) FROM tag_mapping_titles WHERE mapping_id > 100'));
        // 7.5 s in a check running four processes, against 25 s alone when the step read every row
        // once for each link.
        self::assertLessThan(12.0, $seconds, 'the step read every row of the server once for each link');
    }

    private function apply(): void
    {
        self::assertSucceeded((new V328TitleTagStates())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class)));
    }

    /** @return array{states: list<list<mixed>>, records: list<list<mixed>>, items: list<list<mixed>>, queue: list<list<mixed>>} */
    private function snapshot(): array
    {
        return [
            'states' => $this->rows('SELECT media_title_id, tag_id, source_kind, source_key, changed_at FROM media_title_tags ORDER BY 1, 2'),
            'records' => $this->rows('SELECT mapping_id, media_title_id, confirmed, send_operation, send_state, attempts FROM tag_mapping_titles ORDER BY 1, 2'),
            'items' => $this->rows('SELECT connection_id, media_title_id, remote_item_id FROM tag_connection_items ORDER BY 1, 2, 3'),
            'queue' => $this->rows("SELECT name FROM sqlite_master WHERE name IN ('tag_owed_pushes', 'tag_mapping_split_artists')"),
        ];
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
