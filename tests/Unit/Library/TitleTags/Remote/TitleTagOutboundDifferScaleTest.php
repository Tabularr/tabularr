<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingSqliteConnection;

/**
 * The comparison of what the links owe on a large library.
 *
 * A title owes a push only when it holds the link's tag here or its copy of the app holds the
 * link's tag there, so the comparison reads those titles and never every title of the library,
 * which took 44 seconds for 183 sending links on a copy of 69,556 titles. The differential test
 * holds the comparison to the slow and simple answer that asks every title one by one.
 */
final class TitleTagOutboundDifferScaleTest extends TestCase
{
    private const string NOW = '2026-01-01 00:00:00';

    private const int ROUNDS = 150;

    private RecordingSqliteConnection $db;

    private TitleTagOutboundDiffer $differ;

    protected function setUp(): void
    {
        $this->db = new RecordingSqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->differ = new TitleTagOutboundDiffer(
            $mainDatabase,
            $logger,
            $factory,
            new TitleTagOwedPushRepository($mainDatabase, $logger, $factory),
            new MediaWriteTransaction($mainDatabase, $logger, $factory),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * No statement of the comparison walks every title, so its time follows the titles that hold
     * a linked tag and not the size of the library.
     */
    public function testTheComparisonNeverWalksEveryTitle(): void
    {
        mt_srand(7);
        $this->writeLibrary($this->inventLibrary());
        $this->db->prepared = [];

        $compared = $this->differ->enqueueDifferences(true);

        self::assertTrue($compared->isSuccess(), $compared->getMessage());
        // The comparison drops its temporary tables when it ends, and a plan needs them.
        foreach (Cast::toList((new \ReflectionClassConstant(TitleTagOutboundDiffer::class, 'OWED_TABLES'))->getValue()) as $table) {
            $this->exec(Cast::toString($table));
        }
        $walks = [];
        foreach (array_unique($this->db->prepared) as $sql) {
            if (!preg_match('/^\s*(SELECT|INSERT|WITH)\b/i', $sql)) {
                continue;
            }
            $plan = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
            self::assertNotFalse($plan, $sql);
            while (is_array($row = $plan->fetchArray(SQLITE3_ASSOC))) {
                $detail = Cast::toString($row['detail'] ?? '');
                if (preg_match('/^SCAN (mt|media_titles)\b/', $detail) === 1) {
                    $walks[] = $detail . ' in ' . preg_replace('/\s+/', ' ', substr($sql, 0, 160));
                }
            }
        }
        self::assertSame([], $walks, 'A statement of the comparison walks every title.');
    }

    /**
     * Over random small libraries the comparison owes exactly what the slow and simple answer
     * owes, which asks every title the link reaches whether it holds the tag here and there.
     */
    public function testTheComparisonOwesWhatAskingEveryTitleOwes(): void
    {
        mt_srand(20261201);
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $this->clearLibrary();
            $this->writeLibrary($this->inventLibrary());

            $queued = $this->differ->enqueueDifferences();

            self::assertTrue($queued->isSuccess(), $queued->getMessage());
            self::assertSame($this->simpleAnswer(), $this->owedRows(), 'Round ' . $round);
        }
    }

    /**
     * A small library on two Sonarr connections and two Plex connections: titles, local tag rows of
     * every kind of owner, the tags and labels the apps hold, exclusions, and an app rule.
     *
     * @return array{titles: int, links: list<array{id: int, connection: int, key: string, tag: int, direction: string}>, owners: list<array{int, int, string, string}>, servarr: list<array{int, int, string}>, plex: list<array{int, int, string, string}>, hidden: list<array{int, int}>, appRules: list<array{int, string}>}
     */
    private function inventLibrary(): array
    {
        $titles = mt_rand(4, 30);
        $links = [];
        $id = 1;
        foreach ([[1, 'sonarr'], [2, 'sonarr'], [4, 'plex'], [5, 'plex']] as [$connection, $type]) {
            // A remote tag has one link on a connection.
            $keys = $type === 'plex' ? ['Sci-Fi', 'Kids', 'Drama', '7'] : ['200', '201', '202', '203', '204'];
            shuffle($keys);
            foreach (array_slice($keys, 0, mt_rand(1, 3)) as $key) {
                $links[] = [
                    'id' => $id++,
                    'connection' => $connection,
                    'key' => $key,
                    'tag' => mt_rand(1, 3),
                    'direction' => ['outbound', 'bidirectional', 'bidirectional', 'inbound'][mt_rand(0, 3)],
                ];
            }
        }
        $owners = [];
        $servarr = [];
        $plex = [];
        $hidden = [];
        for ($title = 1; $title <= $titles; $title++) {
            foreach ([1, 2] as $connection) {
                if (mt_rand(0, 3) !== 0) {
                    $servarr[] = [$title, $connection, json_encode(array_values(array_unique(array_map(static fn(): int => mt_rand(200, 205), range(0, mt_rand(0, 3))))), JSON_THROW_ON_ERROR)];
                }
            }
            foreach ([4, 5] as $connection) {
                foreach (range(1, mt_rand(0, 2)) as $section) {
                    $labels = array_values(array_unique(array_map(static fn(): string => ['Sci-Fi', 'Kids', 'Drama', 'sci-fi'][mt_rand(0, 3)], range(0, mt_rand(0, 2)))));
                    $plex[] = [$title, $connection, json_encode(mt_rand(0, 4) === 0 ? [] : $labels, JSON_THROW_ON_ERROR), mt_rand(0, 5) === 0 ? 'artist' : 'movie'];
                }
            }
            foreach (range(1, mt_rand(0, 3)) as $ignored) {
                $kind = ['manual', 'rule', 'integration', 'integration'][mt_rand(0, 3)];
                $key = match ($kind) {
                    'manual' => 'manual',
                    'rule' => (string) mt_rand(1, 2),
                    default => 'mapping:' . mt_rand(1, max(1, count($links))),
                };
                $owners[] = [$title, mt_rand(1, 3), $kind, $key];
            }
            if (mt_rand(0, 6) === 0) {
                $hidden[] = [$links[mt_rand(0, count($links) - 1)]['id'], $title];
            }
        }
        $appRules = mt_rand(0, 2) === 0 ? [[1, (string) mt_rand(200, 204)]] : [];

        return ['titles' => $titles, 'links' => $links, 'owners' => $owners, 'servarr' => $servarr, 'plex' => $plex, 'hidden' => $hidden, 'appRules' => $appRules];
    }

    /** @param array{titles: int, links: list<array{id: int, connection: int, key: string, tag: int, direction: string}>, owners: list<array{int, int, string, string}>, servarr: list<array{int, int, string}>, plex: list<array{int, int, string, string}>, hidden: list<array{int, int}>, appRules: list<array{int, string}>} $library */
    private function writeLibrary(array $library): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES
            (1, 'sonarr', 'Sonarr', 'sonarr', 1, '{$now}', '{$now}'), (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr', 1, '{$now}', '{$now}'),
            (4, 'plex', 'Plex', 'plex', 1, '{$now}', '{$now}'), (5, 'plex-kids', 'Plex Kids', 'plex', 1, '{$now}', '{$now}')");
        foreach ([1, 2, 3] as $tag) {
            $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at) VALUES ({$tag}, 'tag-{$tag}', 'Tag {$tag}', 'tag {$tag}', '', '{$now}', '{$now}')");
        }
        foreach ([[4, '7', 'Sci-Fi'], [4, '8', 'Kids'], [5, '9', 'Drama']] as [$connection, $remote, $name]) {
            $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES ({$connection}, 'plex', '{$remote}', '{$name}')");
        }
        for ($title = 1; $title <= $library['titles']; $title++) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$title}, 'Title {$title}', '/media/title-{$title}', 'series', '{$now}', '{$now}')");
        }
        foreach ($library['links'] as $link) {
            $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, tag_id, enabled, created_at, updated_at)
                VALUES ({$link['id']}, '{$link['direction']}', {$link['connection']}, '{$link['key']}', {$link['tag']}, 1, '{$now}', '{$now}')");
        }
        foreach ($library['servarr'] as $index => [$title, $connection, $tags]) {
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                VALUES ({$title}, {$connection}, 'sonarr', 's{$index}', '{$tags}', '{$now}', '{$now}')");
        }
        foreach ($library['plex'] as $index => [$title, $connection, $labels, $type]) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
                VALUES ({$title}, {$connection}, 'plex', 'p{$index}', '{$type}', '{$labels}', '{$now}', '{$now}')");
        }
        foreach ($library['owners'] as [$title, $tag, $kind, $key]) {
            $this->exec("INSERT OR IGNORE INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
                VALUES ({$title}, {$tag}, '{$kind}', '{$key}', '', '{$now}', '{$now}')");
        }
        foreach ($library['hidden'] as [$link, $title]) {
            $this->exec("INSERT OR IGNORE INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES ({$link}, {$title}, '{$now}')");
        }
        foreach ($library['appRules'] as [$connection, $tag]) {
            $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
                VALUES ({$connection}, 1, 'App rule', 1, '[{$tag}]')");
        }
    }

    private function clearLibrary(): void
    {
        foreach (['tag_owed_pushes', 'tag_mapping_exclusions', 'media_title_tags', 'mediaserver_titles', 'mediamanager_titles',
            'mediamanager_auto_tag_rules', 'mediaserver_labels', 'tag_mappings', 'media_titles', 'tags', 'connections'] as $table) {
            $this->exec("DELETE FROM {$table}");
        }
    }

    /**
     * What each sending link owes, asked of every title the link reaches one by one, with the
     * predicates the comparison is built from.
     *
     * @return list<string>
     */
    private function simpleAnswer(): array
    {
        $runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, self::createStub(LoggerInterface::class), SqliteRetryPolicy::defaultWrite());
        $matches = TitleTagRemoteMatchesFactory::create($runner);
        $owed = [];
        $links = $this->db->query("SELECT m.id, m.connection_id, m.remote_key, c.type FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
            WHERE m.enabled = 1 AND m.direction IN ('outbound', 'bidirectional') ORDER BY m.id");
        self::assertNotFalse($links);
        while (is_array($link = $links->fetchArray(SQLITE3_ASSOC))) {
            $mediaServer = MediaServerService::tryFrom(Cast::toString($link['type'])) !== null;
            $values = $matches->values(Cast::toInt($link['connection_id']), $mediaServer, Cast::toString($link['remote_key']));
            self::assertTrue($values->isSuccess(), $values->getMessage());
            $allocator = new SqlPlaceholderAllocator();
            $holds = TitleTagMappingScopeSql::remoteHoldsTag('mt.id', $mediaServer, $values->getValue(), $allocator);
            $lacks = TitleTagMappingScopeSql::remoteLacksTag('mt.id', $mediaServer, $values->getValue(), $allocator);
            $rows = $runner->fetchAll(
                'SELECT m.id AS mapping_id, mt.id AS media_title_id, ' . TitleTagMappingScopeSql::owedOperation('mt.id') . ' AS operation
                   FROM tag_mappings m JOIN media_titles mt ON ' . TitleTagMappingScopeSql::reachesTitle('mt.id') . '
                  WHERE m.id = :mapping_id AND ' . TitleTagMappingScopeSql::owedChangesRemote('mt.id', $holds, $lacks),
                [':mapping_id' => [Cast::toInt($link['id']), SQLITE3_INTEGER]] + $holds->bindings + $lacks->bindings,
                'every title one by one',
            );
            self::assertTrue($rows->isSuccess(), $rows->getMessage());
            foreach ($rows->getValue() as $row) {
                $owed[] = Cast::toInt($row['mapping_id']) . ':' . Cast::toInt($row['media_title_id']) . ':' . Cast::toString($row['operation']);
            }
        }
        sort($owed);

        return $owed;
    }

    /** @return list<string> */
    private function owedRows(): array
    {
        $rows = $this->db->query('SELECT mapping_id, media_title_id, operation FROM tag_owed_pushes');
        self::assertNotFalse($rows);
        $owed = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $owed[] = Cast::toInt($row['mapping_id']) . ':' . Cast::toInt($row['media_title_id']) . ':' . Cast::toString($row['operation']);
        }
        sort($owed);

        return $owed;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
