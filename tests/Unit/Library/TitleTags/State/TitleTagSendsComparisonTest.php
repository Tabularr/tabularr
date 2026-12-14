<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\TitleTags\State\TitleTagSends;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingSqliteConnection;

/**
 * The comparison of what each link owes, on a large library and against a slow model.
 *
 * A title is compared only when its tag is on here or a link confirmed or owes it, so the
 * comparison reads those titles and never every title of the library. The differential test
 * holds the comparison to a model in PHP that asks every link and every title one by one what
 * the design says a link owes: an addition where the tag is on and no item of the link's title
 * was confirmed holding it, and a removal where the tag is off and some item was.
 */
final class TitleTagSendsComparisonTest extends TestCase
{
    private const string NOW = '2026-01-01 00:00:00';

    private const int ROUNDS = 150;

    /** Sonarr connections 1 and 2, Plex connections 4 and 5. */
    private const array CONNECTIONS = [1 => 'sonarr', 2 => 'sonarr', 4 => 'plex', 5 => 'plex'];

    private RecordingSqliteConnection $db;

    private TitleTagSends $sends;

    protected function setUp(): void
    {
        $this->db = new RecordingSqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->sends = new TitleTagSends($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * No statement of the comparison walks every title, so its time follows the titles whose
     * tags are on or recorded and not the size of the library.
     */
    public function testTheComparisonNeverWalksEveryTitle(): void
    {
        mt_srand(7);
        $this->writeLibrary($this->inventLibrary());
        $this->db->prepared = [];

        $compared = $this->sends->oweAll();

        self::assertTrue($compared->isSuccess(), $compared->getMessage());
        // The comparison drops its temporary tables when it ends, and a plan needs them.
        foreach (Cast::toList((new \ReflectionClassConstant(TitleTagSends::class, 'OWE_SETUP'))->getValue()) as $table) {
            $this->exec(Cast::toString($table));
        }
        foreach (Cast::toList((new \ReflectionClassConstant(\App\Library\TitleTags\State\TitleTagLinkMatch::class, 'TABLES'))->getValue()) as $table) {
            $this->exec(Cast::toString($table));
        }
        $walks = [];
        foreach (array_unique($this->db->prepared) as $sql) {
            if (!preg_match('/^\s*(SELECT|INSERT|WITH|UPDATE)\b/i', $sql)) {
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
     * Over random small libraries the comparison owes exactly what the slow model owes, which
     * asks every link that sends and every title it reaches whether the tag is on here and what
     * the link confirmed.
     */
    public function testTheComparisonOwesWhatAskingEveryTitleOwes(): void
    {
        mt_srand(20261214);
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $this->clearLibrary();
            $library = $this->inventLibrary();
            $this->writeLibrary($library);

            $owed = $this->sends->oweAll();

            self::assertTrue($owed->isSuccess(), $owed->getMessage());
            self::assertSame($this->model($library), $this->owedRows(), 'Round ' . $round);
        }
    }

    /**
     * A small library on two Sonarr connections and two Plex connections: titles, the tags on for
     * them and who turned each on, each connection's items and whether it read them, what each
     * link confirmed, the links hidden on a title, and an app rule.
     *
     * @return array{titles: int, links: list<array{id: int, connection: int, key: string, tag: int, direction: string}>, on: array<string, string>, items: list<array{int, int, string, bool, list<string>}>, confirmed: array<string, int|null>, hidden: array<string, true>, appRules: list<array{int, string}>}
     */
    private function inventLibrary(): array
    {
        $titles = mt_rand(4, 30);
        $links = [];
        $id = 1;
        foreach (self::CONNECTIONS as $connection => $type) {
            $keys = $type === 'plex' ? ['Sci-Fi', 'Kids', 'Drama'] : ['200', '201', '202', '203'];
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
        $on = [];
        $items = [];
        $confirmed = [];
        $hidden = [];
        for ($title = 1; $title <= $titles; $title++) {
            foreach ([1, 2, 3] as $tag) {
                if (mt_rand(0, 2) === 0) {
                    $on[$title . ':' . $tag] = ['person', 'rule', 'connection', 'tabularr'][mt_rand(0, 3)];
                }
            }
            foreach (self::CONNECTIONS as $connection => $type) {
                $count = $type === 'plex' ? mt_rand(0, 2) : mt_rand(0, 1);
                for ($item = 1; $item <= $count; $item++) {
                    // A Plex row of a library type no item of which takes labels is never reached.
                    $kind = $type === 'plex' && mt_rand(0, 5) === 0 ? 'photo' : 'series';
                    // What the satellite stored of the item's tags, which an unread item is compared with.
                    $stored = array_values(array_filter($type === 'plex' ? ['Sci-Fi', 'Kids', 'Drama'] : ['200', '201', '202', '203'], static fn(): bool => mt_rand(0, 2) === 0));
                    $items[] = [$title, $connection, $kind, mt_rand(0, 3) !== 0, $stored];
                }
            }
            foreach ($links as $link) {
                if (mt_rand(0, 2) === 0) {
                    $confirmed[$link['id'] . ':' . $title] = [null, 0, 1, 2][mt_rand(0, 3)];
                }
                if (mt_rand(0, 12) === 0) {
                    $hidden[$link['id'] . ':' . $title] = true;
                }
            }
        }
        $appRules = mt_rand(0, 2) === 0 ? [[1, (string) mt_rand(200, 203)]] : [];

        return ['titles' => $titles, 'links' => $links, 'on' => $on, 'items' => $items, 'confirmed' => $confirmed, 'hidden' => $hidden, 'appRules' => $appRules];
    }

    /** @param array{titles: int, links: list<array{id: int, connection: int, key: string, tag: int, direction: string}>, on: array<string, string>, items: list<array{int, int, string, bool, list<string>}>, confirmed: array<string, int|null>, hidden: array<string, true>, appRules: list<array{int, string}>} $library */
    private function writeLibrary(array $library): void
    {
        $now = self::NOW;
        foreach (self::CONNECTIONS as $connection => $type) {
            $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES ({$connection}, '{$type}-{$connection}', 'Connection {$connection}', '{$type}', 1, '{$now}', '{$now}')");
        }
        foreach ([1, 2, 3] as $tag) {
            $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at) VALUES ({$tag}, 'tag-{$tag}', 'Tag {$tag}', 'tag {$tag}', '', '{$now}', '{$now}')");
        }
        for ($title = 1; $title <= $library['titles']; $title++) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$title}, 'Title {$title}', '/media/title-{$title}', 'series', '{$now}', '{$now}')");
        }
        foreach ($library['links'] as $link) {
            $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, tag_id, enabled, created_at, updated_at)
                VALUES ({$link['id']}, '{$link['direction']}', {$link['connection']}, '{$link['key']}', {$link['tag']}, 1, '{$now}', '{$now}')");
        }
        foreach ($library['on'] as $pair => $kind) {
            [$title, $tag] = array_map(intval(...), explode(':', $pair));
            $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES ({$title}, {$tag}, '{$kind}', '1', '{$now}')");
        }
        foreach ($library['items'] as $index => [$title, $connection, $kind, $read, $stored]) {
            if (self::CONNECTIONS[$connection] === 'plex') {
                $labels = Json::encodeValue($stored);
                $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
                    VALUES ({$title}, {$connection}, 'plex', 'p{$index}', '{$kind}', '{$labels}', '{$now}', '{$now}')");
            } else {
                $tags = Json::encodeValue(array_map(intval(...), $stored));
                $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
                    VALUES ({$title}, {$connection}, 'sonarr', 's{$index}', '{$tags}', '{$now}', '{$now}')");
            }
            $readAt = $read ? "'{$now}'" : 'NULL';
            $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES ({$connection}, {$title}, 'i{$index}', {$readAt})");
        }
        foreach ($library['confirmed'] as $pair => $confirmed) {
            [$link, $title] = array_map(intval(...), explode(':', $pair));
            $value = $confirmed === null ? 'NULL' : (string) $confirmed;
            $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at) VALUES ({$link}, {$title}, {$value}, '{$now}')");
        }
        foreach (array_keys($library['hidden']) as $pair) {
            [$link, $title] = array_map(intval(...), explode(':', $pair));
            $this->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES ({$link}, {$title}, '{$now}')");
        }
        foreach ($library['appRules'] as [$connection, $tag]) {
            $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
                VALUES ({$connection}, 1, 'App rule', 1, '[{$tag}]')");
        }
    }

    private function clearLibrary(): void
    {
        foreach (['tag_mapping_titles', 'tag_connection_items', 'tag_mapping_exclusions', 'media_title_tags', 'mediaserver_titles', 'mediamanager_titles',
            'mediamanager_auto_tag_rules', 'tag_mappings', 'media_titles', 'tags', 'connections'] as $table) {
            $this->exec("DELETE FROM {$table}");
        }
    }

    /**
     * What each link that sends owes, asked of every title one by one. A link reaches a title
     * its connection has an item of that takes tags, a hidden pair owes nothing, a title the
     * connection has not read since the update is compared with what the satellite stored of its
     * items, and a tag only an Auto Tagging rule turned on is no reason to send to an app whose
     * own rule adds it.
     *
     * @param array{titles: int, links: list<array{id: int, connection: int, key: string, tag: int, direction: string}>, on: array<string, string>, items: list<array{int, int, string, bool, list<string>}>, confirmed: array<string, int|null>, hidden: array<string, true>, appRules: list<array{int, string}>} $library
     * @return list<string>
     */
    private function model(array $library): array
    {
        $owed = [];
        foreach ($library['links'] as $link) {
            if (!in_array($link['direction'], ['outbound', 'bidirectional'], true)) {
                continue;
            }
            $plex = self::CONNECTIONS[$link['connection']] === 'plex';
            for ($title = 1; $title <= $library['titles']; $title++) {
                $reached = false;
                $read = false;
                $items = 0;
                $holding = 0;
                foreach ($library['items'] as [$itemTitle, $connection, $kind, $itemRead, $stored]) {
                    if ($itemTitle === $title && $connection === $link['connection']) {
                        $reached = $reached || !$plex || $kind !== 'photo';
                        $read = $read || $itemRead;
                        if (!$plex || $kind !== 'photo') {
                            $items++;
                            $holding += in_array($link['key'], $stored, true) ? 1 : 0;
                        }
                    }
                }
                if (!$reached || isset($library['hidden'][$link['id'] . ':' . $title])) {
                    continue;
                }
                $source = $library['on'][$title . ':' . $link['tag']] ?? null;
                // A title and tag are compared when the tag is on, or a record of a link of the tag
                // says its connection holds it or held it before the update.
                $named = false;
                foreach ($library['links'] as $other) {
                    $key = $other['id'] . ':' . $title;
                    $named = $named || ($other['tag'] === $link['tag'] && array_key_exists($key, $library['confirmed'])
                        && in_array($library['confirmed'][$key], [null, 1, 2], true));
                }
                if ($source === null && !$named) {
                    continue;
                }
                $confirmed = $read
                    ? $library['confirmed'][$link['id'] . ':' . $title] ?? null
                    : ($holding === 0 ? 0 : ($holding === $items ? 1 : 2));
                $ruleHold = !$plex && $source === 'rule' && in_array([$link['connection'], $link['key']], $library['appRules'], true);
                if ($ruleHold) {
                    continue;
                }
                if ($source !== null && ($confirmed ?? 0) === 0) {
                    $owed[] = $link['id'] . ':' . $title . ':add';
                } elseif ($source === null && in_array($confirmed, [1, 2], true)) {
                    $owed[] = $link['id'] . ':' . $title . ':remove';
                }
            }
        }
        sort($owed);

        return $owed;
    }

    /** @return list<string> */
    private function owedRows(): array
    {
        $rows = $this->db->query("SELECT mapping_id, media_title_id, send_operation FROM tag_mapping_titles WHERE send_state = 'waiting'");
        self::assertNotFalse($rows);
        $owed = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $owed[] = Cast::toInt($row['mapping_id']) . ':' . Cast::toInt($row['media_title_id']) . ':' . Cast::toString($row['send_operation']);
        }
        sort($owed);

        return $owed;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
