<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Config\SettingsRegistry;
use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Pins owed push ordering, retry state and database refusals. */
final class TitleTagOwedPushRepositoryTest extends TitleTagStorageTest
{
    public function testRefusedRowsForOneTitleExcludeQueuedRowsAndOtherTitles(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Remove],
            ['mapping_id' => 2, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Remove],
        ]));
        $this->exec('UPDATE tag_owed_pushes SET attempts = ' . \App\Library\TitleTags\Remote\TitleTagOwedPushRepository::REFUSED_ATTEMPTS . ' WHERE mapping_id = 1');
        self::assertSame([['mapping_id' => 1, 'operation' => 'add', 'copy' => false, 'reason' => '']], self::assertSucceeded($this->owedPushes->refusedForTitle(10)));
        self::assertSame([['mapping_id' => 1, 'operation' => 'remove', 'copy' => false, 'reason' => '']], self::assertSucceeded($this->owedPushes->refusedForTitle(11)));
        self::assertSame([], self::assertSucceeded($this->owedPushes->refusedForTitle(12)));
        $this->exec('DROP TABLE tag_owed_pushes');
        self::assertTrue($this->owedPushes->refusedForTitle(10)->isFailure());
    }

    /**
     * The row of a copy reads as refused, is never claimed and keeps its intent, and says it
     * belongs to a copy with the stored reason.
     */
    public function testACopysRowIsRefusedAndSaysSo(): void
    {
        self::assertSame(1, self::assertSucceeded($this->owedPushes->markRefused([1], 'Title 10 is a copy.', copy: true)));

        self::assertSame([
            [['mapping_id' => 1, 'operation' => 'add', 'copy' => true, 'reason' => 'Title 10 is a copy.']],
            [],
            [10 => ['id' => 1, 'operation' => 'add']],
            0,
        ], [
            self::assertSucceeded($this->owedPushes->refusedForTitle(10)),
            self::assertSucceeded($this->owedPushes->claimReady(10)),
            self::assertSucceeded($this->owedPushes->refusedForMapping(1)),
            self::assertSucceeded($this->owedPushes->enqueue([['mapping_id' => 1, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Add]])),
        ]);
    }

    /** Empty input leaves the queued intent unchanged. */
    public function testEmptyEnqueuesWriteNothing(): void
    {
        self::assertSame(0, self::assertSucceeded($this->owedPushes->enqueue([])));
        self::assertSame(0, self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 0, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Add],
        ])));
        self::assertSame(1, self::assertSucceeded($this->owedPushes->pendingForMapping(1)));
    }

    /** Distinct mapping and title pairs retain separate intents. */
    public function testMappingAndTitleDigitsDoNotCollide(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            VALUES (1, 'One', 'one', '/one', 'series', '2026-01-01', '2026-01-01'),
                   (2, 'Two', 'two', '/two', 'series', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES (11, 'outbound', 1, '11', 'Eleven', 1, '2026-01-01', '2026-01-01')");
        self::assertSame(5, self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 12, 'operation' => RemoteTagOperation::Remove],
            ['mapping_id' => 11, 'media_title_id' => 2, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 1, 'media_title_id' => 2, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 2, 'media_title_id' => 2, 'operation' => RemoteTagOperation::Remove],
            ['mapping_id' => 1, 'media_title_id' => 1, 'operation' => RemoteTagOperation::Add],
        ])));
        self::assertSame([
            ['mapping_id' => 1, 'media_title_id' => 1, 'operation' => 'add'],
            ['mapping_id' => 1, 'media_title_id' => 2, 'operation' => 'add'],
            ['mapping_id' => 1, 'media_title_id' => 10, 'operation' => 'add'],
            ['mapping_id' => 1, 'media_title_id' => 12, 'operation' => 'remove'],
            ['mapping_id' => 2, 'media_title_id' => 2, 'operation' => 'remove'],
            ['mapping_id' => 11, 'media_title_id' => 2, 'operation' => 'add'],
        ], $this->rows('SELECT mapping_id, media_title_id, operation FROM tag_owed_pushes ORDER BY mapping_id, media_title_id'));
    }

    /** Counts include every insert and delete chunk. */
    public function testCountsAccumulateAcrossStorageChunks(): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 600)
            INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            SELECT id, 'Title ' || id, 'title ' || id, '/title/' || id, 'series', '2026-01-01', '2026-01-01' FROM ids");
        $rows = [];
        foreach (range(100, 600) as $id) {
            $rows[] = ['mapping_id' => 1, 'media_title_id' => $id, 'operation' => RemoteTagOperation::Add];
        }
        self::assertSame(501, self::assertSucceeded($this->owedPushes->enqueue($rows)));
        $ids = array_column(self::assertSucceeded($this->owedPushes->claimReady(1000)), 'id');
        self::assertCount(502, $ids);
        self::assertSame(502, self::assertSucceeded($this->owedPushes->markFailed([...$ids, 1], 'Remote refused.')));
        self::assertSame([['attempts' => 1, 'queued' => 502]], $this->rows('SELECT MAX(attempts) AS attempts, COUNT(*) AS queued FROM tag_owed_pushes'));
        self::assertSame(502, self::assertSucceeded($this->owedPushes->delete($ids)));
        self::assertSame([], self::assertSucceeded($this->owedPushes->statusByMapping()));
    }

    /** Ready rows sort by mapping operation and id and respect the limit. */
    public function testReadyRowsSortByMappingOperationAndIdAndRespectTheLimit(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO tag_owed_pushes (id, mapping_id, media_title_id, operation, available_at, attempts, created_at, updated_at) VALUES
            (4, 1, 12, 'remove', '2000-01-01', 0, '2000-01-01', '2000-01-01'),
            (3, 1, 11, 'add', '2000-01-01', 0, '2000-01-01', '2000-01-01'),
            (2, 2, 10, 'add', '2000-01-01', 0, '2000-01-01', '2000-01-01'),
            (1, 1, 10, 'add', '2000-01-01', 0, '2000-01-01', '2000-01-01'),
            (5, 2, 11, 'remove', '2999-01-01', 0, '2000-01-01', '2000-01-01'),
            (6, 2, 12, 'remove', '2000-01-01', 5, '2000-01-01', '2000-01-01')");

        self::assertSame([1, 3, 4], array_column(self::assertSucceeded($this->owedPushes->claimReady(3)), 'id'));
        self::assertSame([1], array_column(self::assertSucceeded($this->owedPushes->claimReady(0)), 'id'));
        self::assertSame([2, 5, 1], array_column(self::assertSucceeded($this->owedPushes->claimReady(3, [2])), 'id'), 'The links named first go first, and the rest keep their order.');
        self::assertSame([1, 3, 4, 2, 5], array_column(self::assertSucceeded($this->owedPushes->claimReady(9, [7])), 'id'));
    }

    /**
     * A push held back farther than every attempt's delay together was held while the clock ran
     * ahead, and it is ready now. One within the delays still waits.
     */
    public function testAPushHeldFartherAheadThanAnyDelayIsReadyAfterTheClockIsSetBack(): void
    {
        self::assertSucceeded($this->owedPushes->markFailed([1], 'refused'));
        self::assertSame([], self::assertSucceeded($this->owedPushes->claimReady(10)));

        $this->exec("UPDATE tag_owed_pushes SET available_at = datetime('now', '+1 year')");

        self::assertSame([1], array_column(self::assertSucceeded($this->owedPushes->claimReady(10)), 'id'));
    }

    /** Each failure spends one attempt and delays the next try until exhausted. */
    public function testEachFailureSpendsOneAttemptAndDelaysTheNextTryUntilExhausted(): void
    {
        $error = str_repeat('拒', 501);
        for ($attempt = 1; $attempt <= SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS; $attempt++) {
            self::assertSame(1, self::assertSucceeded($this->owedPushes->markFailed([1, 1, 0, -1], $error)));
            self::assertSame([
                ['attempts' => $attempt, 'last_error' => str_repeat('拒', 500), 'delay' => $attempt * SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS],
            ], $this->rows("SELECT attempts, last_error, unixepoch(available_at) - unixepoch(updated_at) AS delay FROM tag_owed_pushes"));
            self::assertSame([], self::assertSucceeded($this->owedPushes->claimReady(10)));
            $this->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01'");
            self::assertSame(
                $attempt < SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS ? [1] : [],
                array_column(self::assertSucceeded($this->owedPushes->claimReady(10)), 'id'),
            );
        }
        self::assertSame(
            [1 => ['pending' => 1, 'failed' => 1, 'stuck' => 1, 'refused' => 0, 'last_error' => str_repeat('拒', 500), 'waiting' => 0, 'waiting_reason' => '']],
            self::assertSucceeded($this->owedPushes->statusByMapping()),
        );
        self::assertSame(1, self::assertSucceeded($this->owedPushes->pendingForMapping(1)));
    }

    /** Status counts deferred and exhausted refusals without counting untouched rows. */
    public function testStatusCountsRefusedRowsWithinTheChosenConnections(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr')");
        $this->exec('UPDATE tag_mappings SET connection_id = 2 WHERE id = 2');
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at) VALUES
            (1, 10, 'add', 1, 'refused', '2999-01-01', '2000-01-01', '2000-01-01'),
            (1, 11, 'add', 0, NULL, '2999-01-01', '2000-01-01', '2000-01-01'),
            (1, 12, 'add', 0, '', '2999-01-01', '2000-01-01', '2000-01-01'),
            (2, 10, 'add', 5, 'exhausted', '2000-01-01', '2000-01-01', '2000-01-01'),
            (2, 12, 'add', 6, 'taken back', '2000-01-01', '2000-01-01', '2999-01-01')");
        $first = [1 => ['pending' => 3, 'failed' => 1, 'stuck' => 0, 'refused' => 0, 'last_error' => 'refused', 'waiting' => 0, 'waiting_reason' => '']];
        $second = [2 => ['pending' => 1, 'failed' => 1, 'stuck' => 1, 'refused' => 1, 'last_error' => 'exhausted', 'waiting' => 0, 'waiting_reason' => '']];

        self::assertSame($first + $second, self::assertSucceeded($this->owedPushes->statusByMapping()));
        self::assertSame($first, self::assertSucceeded($this->owedPushes->statusByMapping([1])));
        self::assertSame($second, self::assertSucceeded($this->owedPushes->statusByMapping([2])));
        self::assertSame([], self::assertSucceeded($this->owedPushes->statusByMapping([999])));
        self::assertSame([], self::assertSucceeded($this->owedPushes->statusByMapping([])));
    }

    /** A status read refusal remains a database failure rather than an empty queue. */
    public function testARefusedStatusReadReturnsADatabaseFailure(): void
    {
        $this->db->refuseStatement('SELECT p.mapping_id,');

        $result = $this->owedPushes->statusByMapping([1]);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** A duplicate uses the last intent and revives an exhausted row. */
    public function testADuplicateUsesTheLastIntentAndRevivesAnExhaustedRow(): void
    {
        $this->exec("UPDATE tag_owed_pushes SET attempts = 5, last_error = 'permanent refusal', available_at = '2999-01-01',
            created_at = '2001-01-01', updated_at = '2001-01-01'");
        $written = $this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 0, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 1, 'media_title_id' => 0, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 1, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Remove],
        ]);

        self::assertSame(1, self::assertSucceeded($written));
        self::assertSame([
            ['id' => 1, 'operation' => 'remove', 'attempts' => 0, 'last_error' => null, 'created_at' => '2001-01-01', 'ready' => 1],
        ], $this->rows('SELECT id, operation, attempts, last_error, created_at, available_at = updated_at AS ready FROM tag_owed_pushes'));
        self::assertSame([1], array_column(self::assertSucceeded($this->owedPushes->claimReady(1)), 'id'));
    }

    /** A refused row is never claimed or pending, survives the same intent and yields to a different one. */
    public function testARefusedRowSurvivesTheSameIntentAndYieldsToADifferentOne(): void
    {
        self::assertSame(1, self::assertSucceeded($this->owedPushes->markRefused([1, 1, 0], str_repeat('拒', 501))));
        $stored = $this->rows('SELECT attempts, last_error FROM tag_owed_pushes');
        $claimed = self::assertSucceeded($this->owedPushes->claimReady(10));
        $pending = self::assertSucceeded($this->owedPushes->pendingForMapping(1));
        $refused = self::assertSucceeded($this->owedPushes->refusedForMapping(1));
        $same = self::assertSucceeded($this->owedPushes->enqueue([['mapping_id' => 1, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Add]]));
        $afterSame = $this->rows('SELECT operation, attempts FROM tag_owed_pushes');
        $different = self::assertSucceeded($this->owedPushes->enqueue([['mapping_id' => 1, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Remove]]));

        self::assertSame([
            [['attempts' => SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS + 1, 'last_error' => str_repeat('拒', 500)]],
            [], 0, [10 => ['id' => 1, 'operation' => 'add']],
            0, [['operation' => 'add', 'attempts' => SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS + 1]],
            1, [['operation' => 'remove', 'attempts' => 0, 'last_error' => null]], [1], [],
        ], [
            $stored, $claimed, $pending, $refused,
            $same, $afterSame,
            $different, $this->rows('SELECT operation, attempts, last_error FROM tag_owed_pushes'),
            array_column(self::assertSucceeded($this->owedPushes->claimReady(10)), 'id'),
            self::assertSucceeded($this->owedPushes->refusedForMapping(1)),
        ]);
    }

    /** A title's queued rows are read for the named mappings only, with refused rows left out. */
    public function testQueuedRowsForATitleLeaveOutOtherMappingsTitlesAndRefusedRows(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 2, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Remove],
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
        ]));
        $both = self::assertSucceeded($this->owedPushes->queuedForTitle(10, [1, 2]));
        $one = self::assertSucceeded($this->owedPushes->queuedForTitle(10, [2]));
        self::assertSucceeded($this->owedPushes->markRefused([1], 'Taken back.'));

        self::assertSame([
            [['id' => 1, 'mapping_id' => 1, 'operation' => 'add'], ['id' => 2, 'mapping_id' => 2, 'operation' => 'remove']],
            [['id' => 2, 'mapping_id' => 2, 'operation' => 'remove']],
            [['id' => 2, 'mapping_id' => 2, 'operation' => 'remove']],
            [],
        ], [
            $both,
            $one,
            self::assertSucceeded($this->owedPushes->queuedForTitle(10, [1, 2])),
            self::assertSucceeded($this->owedPushes->queuedForTitle(10, [])),
        ]);
    }

    /** Deleting named rows and mappings leaves other mappings queued. */
    public function testDeletingNamedRowsAndMappingsLeavesOtherMappingsQueued(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 2, 'media_title_id' => 12, 'operation' => RemoteTagOperation::Remove],
        ]));

        self::assertSame(1, self::assertSucceeded($this->owedPushes->delete([1, 1, 0, -1])));
        self::assertSame(1, self::assertSucceeded($this->owedPushes->deleteForMapping(1)));
        self::assertSame([['mapping_id' => 2, 'media_title_id' => 12]], $this->rows('SELECT mapping_id, media_title_id FROM tag_owed_pushes'));
    }

    public function testDeletingOnePairPreservesItsOtherTitlesAndMappings(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 2, 'media_title_id' => 10, 'operation' => RemoteTagOperation::Remove],
        ]));

        self::assertSame(1, self::assertSucceeded($this->owedPushes->deleteForPair(1, 10)));
        self::assertSame(0, self::assertSucceeded($this->owedPushes->deleteForPair(1, 10)));
        self::assertSame([
            ['mapping_id' => 1, 'media_title_id' => 11],
            ['mapping_id' => 2, 'media_title_id' => 10],
        ], $this->rows('SELECT mapping_id, media_title_id FROM tag_owed_pushes ORDER BY mapping_id'));
    }

    /** @return iterable<string, array{'enqueue'|'markFailed'|'delete'|'deleteForMapping'|'deleteForPair', string}> */
    public static function refusedWrites(): iterable
    {
        yield 'enqueue' => ['enqueue', 'INSERT'];
        yield 'failure' => ['markFailed', 'UPDATE'];
        yield 'delete ids' => ['delete', 'DELETE'];
        yield 'delete mapping' => ['deleteForMapping', 'DELETE'];
        yield 'delete pair' => ['deleteForPair', 'DELETE'];
    }

    /**
     * A refused write returns a database failure.
     * @param 'enqueue'|'markFailed'|'delete'|'deleteForMapping'|'deleteForPair' $write
     */
    #[DataProvider('refusedWrites')]
    public function testARefusedWriteReturnsADatabaseFailure(string $write, string $operation): void
    {
        $this->refuseWrite('tag_owed_pushes', $operation);
        $result = match ($write) {
            'enqueue' => $this->owedPushes->enqueue([['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add]]),
            'markFailed' => $this->owedPushes->markFailed([1], 'remote refusal'),
            'delete' => $this->owedPushes->delete([1]),
            'deleteForMapping' => $this->owedPushes->deleteForMapping(1),
            'deleteForPair' => $this->owedPushes->deleteForPair(1, 10),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }
}
