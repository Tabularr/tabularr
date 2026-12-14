<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Query\TagEditorQuery;
use App\Web\Query\TagEditorTag;
use App\Web\Query\TagViewLink;
use PHPUnit\Framework\TestCase;

/**
 * The tag editor's reads, with two Sonarr instances whose tag 7 is a different tag on each
 * and a link on a deleted connection.
 */
final class TagEditorQueryTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TagEditorQuery $query;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->query = new TagEditorQuery($main, $logger, new SqliteRunnerFactory());

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, deleted_at) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr', NULL), (2, 'sb', 'Sonarr B', 'sonarr', NULL),
            (3, 'gone', 'Gone', 'radarr', '{$now}'), (4, 'px', 'Plex', 'plex', NULL)");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'anime', 'Anime', 'anime', 0, '{$now}', '{$now}'),
            (2, 'kids', 'Kids', 'kids', 0, '{$now}', '{$now}'),
            (3, 'old', 'Old', 'old', 1, '{$now}', '{$now}')");
        foreach ([10, 11, 12, 13] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'T{$id}', 't{$id}', '/m/{$id}', 'series', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'anime', 2), (1, 'sonarr', '8', 'dual', 5),
            (2, 'sonarr', '7', 'kids', 9), (2, 'sonarr', '8', 'anime', 1)");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES
            (4, 'plex', '1', 'Anime', 3), (4, 'plex', '2', 'Comedy', 7), (4, 'plex', '3', 'comedy', 7)");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at) VALUES
            (20, 'inbound', 2, '8', 'anime', 1, 1, '{$now}', '{$now}'),
            (21, 'bidirectional', 1, '7', 'anime', 1, 1, '{$now}', '{$now}'),
            (22, 'inbound', 3, '5', 'anime', 1, 1, '{$now}', '{$now}'),
            (23, 'inbound', 4, 'anime', 'Anime', 1, 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            (10, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 21), ''), '{$now}'),
            (11, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 21), ''), '{$now}'),
            (11, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 20), ''), '{$now}'),
            (12, 1, 'person', '', '{$now}'),
            (13, 1, 'rule', '1', '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testATagCarriesEachLinkWithTheTitlesItPulledAndItsSources(): void
    {
        $loaded = $this->query->tag(1);

        self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
        $editor = $loaded->getValue();
        self::assertInstanceOf(TagEditorTag::class, $editor);
        self::assertSame('Anime', $editor->tag->label);
        self::assertSame(4, $editor->titleCount);
        self::assertSame(1, $editor->manualTitleCount);
        self::assertSame(1, $editor->ruleTitleCount);
        self::assertSame(
            [['Plex', 'Anime', 0], ['Sonarr A', 'anime', 2], ['Sonarr B', 'anime', 1]],
            array_map(static fn(TagViewLink $link): array => [$link->connectionName, $link->remoteName, $link->titleCount], $editor->links),
        );
        self::assertTrue(TagEditorTag::pushes($editor->links[1]));
        self::assertFalse(TagEditorTag::pushes($editor->links[2]));
    }

    public function testAMissingTagIsNull(): void
    {
        $loaded = $this->query->tag(99);

        self::assertTrue($loaded->isSuccess());
        self::assertNull($loaded->getValue());
    }

    public function testLinkChoicesAreEachConnectionsOwnUnlinkedTags(): void
    {
        self::assertSame([['name' => 'dual', 'titles' => 5]], $this->query->linkChoices(1, 'sonarr')->getValue());
        self::assertSame([['name' => 'kids', 'titles' => 9]], $this->query->linkChoices(2, 'sonarr')->getValue());
        // Plex lists Comedy under two ids, and a label is one remote tag whatever its case.
        self::assertSame([['name' => 'Comedy', 'titles' => 7]], $this->query->linkChoices(4, 'plex')->getValue());
    }

    public function testMergeTargetsLeaveOutTheTagAndArchivedTags(): void
    {
        self::assertSame([['id' => 2, 'label' => 'Kids']], $this->query->mergeTargets(1)->getValue());
    }

    public function testTitlesAreCappedAndSortedWithoutDuplicatingAssignmentSources(): void
    {
        $now = self::NOW;
        $limit = SettingsRegistry::TITLE_TAG_TITLES_DIALOG_LIMIT;
        for ($number = $limit + 3; $number >= 1; $number--) {
            $id = 100 + $number;
            $label = sprintf('A%04d', $number);
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, '{$label}', '{$label}', '/m/{$id}', 'series', '{$now}', '{$now}')");
            $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
                VALUES ({$id}, 1, 'person', '', '{$now}'), ({$id}, 1, 'rule', '1', '{$now}')");
        }
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (100, 101, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, created_at) VALUES
            (100, 100, '/m/101/one.mkv', 'one.mkv', 'mkv', 100, 1, NULL, '{$now}'),
            (101, 100, '/m/101/two.mkv', 'two.mkv', 'mkv', 100, 1, NULL, '{$now}'),
            (102, 100, '/m/101/gone.mkv', 'gone.mkv', 'mkv', 100, 1, '{$now}', '{$now}')");

        $titles = $this->query->titles(1);
        self::assertTrue($titles->isSuccess(), $titles->getMessage());
        self::assertCount($limit, $titles->getValue());
        self::assertSame(['id' => 101, 'title' => 'A0001', 'year' => null, 'files' => 2], $titles->getValue()[0]);
        self::assertSame(100 + $limit, $titles->getValue()[$limit - 1]['id']);
        $tag = $this->query->tag(1);
        self::assertTrue($tag->isSuccess());
        self::assertSame($limit + 7, $tag->getValue()?->titleCount);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
