<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Pins link writes, reads, and a clear refused by storage, and their rollback. */
final class TitleTagIntegrationStorageTest extends TitleTagStorageTest
{
    /** @return iterable<string, array{'saveNew'|'insertLink'|'saveExisting'|'saveRetagged'|'delete'|'clear'|'readAdd'|'readRemove', string, string}> */
    public static function refusedWrites(): iterable
    {
        yield 'save insert' => ['saveNew', 'tag_mappings', 'INSERT'];
        yield 'insert link' => ['insertLink', 'tag_mappings', 'INSERT'];
        yield 'save update' => ['saveExisting', 'tag_mappings', 'UPDATE'];
        yield 'forget the records of a link given another tag' => ['saveRetagged', 'tag_mapping_titles', 'DELETE'];
        yield 'remember former link' => ['delete', 'tag_former_links', 'INSERT'];
        yield 'delete link records' => ['delete', 'tag_mapping_titles', 'DELETE'];
        yield 'delete mapping' => ['delete', 'tag_mappings', 'DELETE'];
        yield 'owe the removals of a clear' => ['clear', 'tag_mapping_titles', 'INSERT'];
        yield 'read an addition' => ['readAdd', 'media_title_tags', 'INSERT'];
        yield 'read a removal' => ['readRemove', 'media_title_tags', 'DELETE'];
    }

    /**
     * A refused write returns failure and rolls back earlier writes.
     * @param 'saveNew'|'insertLink'|'saveExisting'|'saveRetagged'|'delete'|'clear'|'readAdd'|'readRemove' $write
     */
    #[DataProvider('refusedWrites')]
    public function testARefusedWriteReturnsFailureAndRollsBackEarlierWrites(string $write, string $table, string $operation): void
    {
        if ($write === 'readAdd') {
            // Sonarr holds the tag on title 10, which no read answered before and nothing here has.
            $this->exec('DELETE FROM media_title_tags');
            $this->exec('DELETE FROM tag_mapping_titles');
        }
        if ($write === 'readRemove') {
            // Sonarr's last read held the tag on title 10, and it is gone now.
            $this->exec('DELETE FROM tag_mapping_titles');
            $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at) VALUES (1, 10, 1, '2026-01-01')");
            $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (1, 10, '10', '2026-01-01')");
            $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 10");
        }
        $before = $this->snapshot();
        $this->refuseWrite($table, $operation);
        $service = $this->fixture->integration;
        $result = match ($write) {
            'saveNew' => $service->saveMapping(null, 'sonarr', 'outbound', 1, '3', 1, true),
            'insertLink' => $service->insertLink(1, '3', 'Third', 1, 'inbound'),
            'saveExisting' => $service->saveMapping(1, 'sonarr', 'outbound', 1, '1', 1, true),
            'saveRetagged' => $service->saveMapping(1, 'sonarr', 'outbound', 1, '1', 2, true),
            'delete' => $service->deleteMapping(1),
            'clear' => $this->stack->remoteClear->clear([1]),
            'readAdd', 'readRemove' => $this->stack->reads->record(1, [10], true),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedReadStatements(): iterable
    {
        foreach (['read_links', 'read_titles', 'read_pairs', 'link_values', 'link_items', 'link_item_held', 'link_scope'] as $table) {
            yield 'initial drop ' . $table => ['DROP TABLE IF EXISTS temp.' . $table, 1];
            yield 'create ' . $table => ['CREATE TEMP TABLE ' . $table, 1];
        }
        yield 'links read' => ['INSERT INTO temp.read_links', 1];
        yield 'titles read' => ['INSERT INTO temp.read_titles', 1];
        yield 'pairs read' => ['INSERT INTO temp.read_pairs', 1];
        yield 'link values' => ['INSERT OR IGNORE INTO temp.link_values', 1];
        yield 'title scope' => ['INSERT OR IGNORE INTO temp.link_scope', 1];
        yield 'items' => ['INSERT OR IGNORE INTO temp.link_items', 1];
        yield 'items that hold the tag' => ['INSERT OR IGNORE INTO temp.link_item_held', 1];
    }

    /** A refused statement of a read returns a database failure and changes no title. */
    #[DataProvider('refusedReadStatements')]
    public function testARefusedReadStatementReturnsADatabaseFailure(string $prefix, int $occurrence): void
    {
        $this->exec('DELETE FROM media_title_tags');
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->db->refuseStatement($prefix, $occurrence);

        $result = $this->stack->reads->record(1, [10], true);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()], $result->getMessage());
        self::assertSame([], $this->rows('SELECT * FROM media_title_tags'));
    }

    /** A read refused after its first write rolls back the tags it turned on. */
    public function testARefusedReadTeardownRollsBackItsChanges(): void
    {
        $this->exec('DELETE FROM media_title_tags');
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->db->refuseWritesAfter('INSERT INTO media_title_tags');
        try {
            $result = $this->stack->reads->record(1, [10], true);
            self::assertTrue($result->isFailure());
            self::assertSame([], $this->rows('SELECT * FROM media_title_tags'));
        } finally {
            $this->exec('PRAGMA query_only = OFF');
        }
    }

    /** Deleting a link forgets what it confirmed and owes and leaves every other link's sends. */
    public function testDeletingAMappingWithOwedSendsPreservesOtherMappings(): void
    {
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (2, 11, 1, 'remove', 'waiting', '2000-01-01')");

        self::assertSame(1, self::assertSucceeded($this->fixture->integration->deleteMapping(1)));
        self::assertSame([
            'mappings' => [['id' => 2]],
            'assignments' => [['media_title_id' => 10, 'tag_id' => 1]],
            'pushes' => [['mapping_id' => 2]],
            'former' => [['remote_name' => 'Remote 1', 'tag_id' => 1]],
        ], [
            'mappings' => $this->rows('SELECT id FROM tag_mappings'),
            'assignments' => $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'),
            'pushes' => $this->rows('SELECT mapping_id FROM tag_mapping_titles WHERE send_state IS NOT NULL'),
            'former' => $this->rows("SELECT remote_name, tag_id FROM tag_former_links WHERE remote_name = 'Remote 1'"),
        ]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach (['tag_mappings', 'media_title_tags', 'title_tag_removals', 'tag_mapping_titles', 'tag_connection_items', 'runtime.title_tag_changes', 'tag_former_links'] as $table) {
            $out[$table] = $this->rows('SELECT * FROM ' . $table . ' ORDER BY 1, 2, 3');
        }

        return $out;
    }
}
