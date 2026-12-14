<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Pins mapping write refusals and transaction rollback. */
final class TitleTagIntegrationStorageTest extends TitleTagStorageTest
{
    /** @return iterable<string, array{'saveNew'|'insertLink'|'saveExisting'|'delete'|'clear'|'sync'|'syncRemove', string, string}> */
    public static function refusedWrites(): iterable
    {
        yield 'save insert' => ['saveNew', 'tag_mappings', 'INSERT'];
        yield 'insert link' => ['insertLink', 'tag_mappings', 'INSERT'];
        yield 'save update' => ['saveExisting', 'tag_mappings', 'UPDATE'];
        yield 'retire assignments' => ['saveExisting', 'media_title_tags', 'DELETE'];
        yield 'remember former link' => ['delete', 'tag_former_links', 'INSERT'];
        yield 'delete assignments' => ['delete', 'media_title_tags', 'DELETE'];
        yield 'delete pushes' => ['delete', 'tag_owed_pushes', 'DELETE'];
        yield 'delete mapping' => ['delete', 'tag_mappings', 'DELETE'];
        yield 'queue clear' => ['clear', 'tag_owed_pushes', 'INSERT'];
        yield 'inbound add' => ['sync', 'media_title_tags', 'INSERT'];
        yield 'inbound remove' => ['syncRemove', 'media_title_tags', 'DELETE'];
    }

    /**
     * A refused write returns failure and rolls back earlier writes.
     * @param 'saveNew'|'insertLink'|'saveExisting'|'delete'|'clear'|'sync'|'syncRemove' $write
     */
    #[DataProvider('refusedWrites')]
    public function testARefusedWriteReturnsFailureAndRollsBackEarlierWrites(string $write, string $table, string $operation): void
    {
        if ($write === 'sync') {
            $this->exec('DELETE FROM media_title_tags');
        }
        if ($write === 'syncRemove') {
            $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 10");
        }
        $before = $this->snapshot();
        $this->refuseWrite($table, $operation);
        $service = $this->fixture->integration;
        $result = match ($write) {
            'saveNew' => $service->saveMapping(null, 'sonarr', 'outbound', 1, '3', 1, true),
            'insertLink' => $service->insertLink(1, '3', 'Third', 1, 'inbound'),
            'saveExisting' => $service->saveMapping(1, 'sonarr', 'outbound', 1, '1', 1, true),
            'delete' => $service->deleteMapping(1),
            'clear' => $service->queueRemoteClear(1),
            'sync', 'syncRemove' => $service->syncInbound([10]),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedPullStatements(): iterable
    {
        foreach (['pull_links', 'pull_values', 'pull_scope', 'pull_matched'] as $table) {
            yield 'initial drop ' . $table => ['DROP TABLE IF EXISTS temp.' . $table, 1];
            yield 'create ' . $table => ['CREATE TEMP TABLE ' . $table, 1];
        }
        yield 'link scope' => ['INSERT INTO temp.pull_links', 1];
        yield 'remote values' => ['INSERT OR IGNORE INTO temp.pull_values', 1];
        yield 'title scope' => ['INSERT OR IGNORE INTO temp.pull_scope', 1];
        yield 'matched titles' => ['INSERT OR IGNORE INTO temp.pull_matched', 1];
    }

    /** A refused pull statement returns a database failure. */
    #[DataProvider('refusedPullStatements')]
    public function testARefusedPullStatementReturnsADatabaseFailure(string $prefix, int $occurrence): void
    {
        $this->exec('DELETE FROM media_title_tags');
        $this->db->refuseStatement($prefix, $occurrence);

        $result = $this->fixture->integration->syncInbound([10]);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** A refused pull teardown rolls back assignments. */
    public function testARefusedPullTeardownRollsBackAssignments(): void
    {
        $this->exec('DELETE FROM media_title_tags');
        $this->db->refuseWritesAfter('DELETE FROM media_title_tags WHERE rowid IN');
        try {
            $result = $this->fixture->integration->syncInbound([10]);
            self::assertSame([true, ResultSubtype::DatabaseReadOnlyFailure], [$result->isFailure(), $result->getSubtype()]);
            self::assertSame([], $this->rows('SELECT * FROM media_title_tags'));
        } finally {
            $this->exec('PRAGMA query_only = OFF');
        }
    }

    /** Deleting a mapping with queued pushes preserves other mappings. */
    public function testDeletingAMappingWithQueuedPushesPreservesOtherMappings(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 2, 'media_title_id' => 11, 'operation' => \App\Library\TitleTags\Remote\RemoteTagOperation::Remove],
        ]));

        self::assertSame(1, self::assertSucceeded($this->fixture->integration->deleteMapping(1)));
        self::assertSame([
            'mappings' => [['id' => 2]],
            'assignments' => [],
            'pushes' => [['mapping_id' => 2]],
            'former' => [['remote_name' => 'Remote 1', 'tag_id' => 1]],
        ], [
            'mappings' => $this->rows('SELECT id FROM tag_mappings'),
            'assignments' => $this->rows('SELECT * FROM media_title_tags'),
            'pushes' => $this->rows('SELECT mapping_id FROM tag_mapping_titles WHERE send_state IS NOT NULL'),
            'former' => $this->rows("SELECT remote_name, tag_id FROM tag_former_links WHERE remote_name = 'Remote 1'"),
        ]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach (['tag_mappings', 'media_title_tags', 'tag_owed_pushes', 'tag_former_links'] as $table) {
            $out[$table] = $this->rows('SELECT * FROM ' . $table . ' ORDER BY rowid');
        }

        return $out;
    }
}
