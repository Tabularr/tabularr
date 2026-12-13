<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagStorageTest;

/** Pins partial remote refusal and drainer read failures using a fake gateway. */
final class TitleTagPushStorageTest extends TitleTagStorageTest
{
    private RecordingRemoteTagGateway $gateway;
    private TitleTagPushDrainer $drainer;

    /** An empty bounded drain does not need a mapping read. */
    public function testAnEmptyDrainDoesNotReadMappings(): void
    {
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->db->refuseStatement('SELECT m.id, c.type AS provider');
        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));
        self::assertSame([], $this->gateway->applied);
    }

    /** Failed counts include both operations and every drain batch. */
    public function testFailedCountsAccumulateAcrossOperationsAndBatches(): void
    {
        $this->gateway->refuseTitleIds = [10, 11, 12];
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Remove],
            ['mapping_id' => 1, 'media_title_id' => 12, 'operation' => RemoteTagOperation::Add],
        ]));
        self::assertSame(['sent' => 0, 'failed' => 3, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));
        $this->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01', attempts = 0");
        $batches = [];
        self::assertSame(['sent' => 0, 'failed' => 3, 'held' => 0], self::assertSucceeded($this->drainer->drainAll(
            1,
            static function (int $sent, int $failed) use (&$batches): void {
                $batches[] = [$sent, $failed];
            },
        )));
        self::assertSame([[0, 1], [0, 1], [0, 1]], $batches);
        self::assertSame([1, 1, 1], array_column($this->rows('SELECT attempts FROM tag_owed_pushes ORDER BY id'), 'attempts'));
    }

    /** A missing holder clears without counting as sent and leaves the next title reachable. */
    public function testMissingHoldersDoNotStopTheRemainingTitles(): void
    {
        $this->exec('DELETE FROM mediamanager_titles WHERE media_title_id = 10');
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
        ]));
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
        self::assertSame([11], $this->gateway->applied[0]['title_ids']);
    }

    /** All sections holding a Plex title must accept before its intent clears. */
    public function testPlexTitlesCountAsSentOnceAfterEverySectionAccepts(): void
    {
        $this->exec("UPDATE connections SET type = 'plex', config_key = 'plex'");
        $this->exec("UPDATE tag_mappings SET remote_key = 'Keep', remote_name = 'Keep' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 1, 'plex', 'a', '1', 'series', '[]', '2026-01-01', '2026-01-01'),
                   (10, 1, 'plex', 'b', '2', 'series', '[]', '2026-01-01', '2026-01-01')");
        $drainer = RemoteTagPushFixture::drainer(
            $this->main,
            $this->logger,
            $this->factory,
            $this->transaction,
            $this->owedPushes,
            $this->gateway,
            StubConnectionRegistry::withTypes('plex'),
        );
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($drainer->drain(10)));
        self::assertSame([10, 10], $this->gateway->applied[0]['title_ids']);
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
        self::assertSame(['["Keep"]', '["Keep"]'], array_column($this->rows('SELECT labels_json FROM mediaserver_titles ORDER BY remote_id'), 'labels_json'));
    }

    /** A queued Plex push for a music album is sent to the album, which takes labels as a movie does. */
    public function testAQueuedPlexPushForAMusicAlbumIsSentToTheAlbum(): void
    {
        $this->exec("UPDATE connections SET type = 'plex', config_key = 'plex'");
        $this->exec("UPDATE tag_mappings SET remote_key = 'Keep', remote_name = 'Keep' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 1, 'plex', 'a', '1', 'album', '[]', '2026-01-01', '2026-01-01')");
        $drainer = RemoteTagPushFixture::drainer(
            $this->main,
            $this->logger,
            $this->factory,
            $this->transaction,
            $this->owedPushes,
            $this->gateway,
            StubConnectionRegistry::withTypes('plex'),
        );
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($drainer->drain(10)));
        self::assertSame([10], $this->gateway->applied[0]['title_ids']);
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
        self::assertSame([['labels_json' => '["Keep"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
    }

    /** @return iterable<string, array{string}> */
    public static function chunkRefusals(): iterable
    {
        yield 'empty accepted set' => ['empty'];
        yield 'transport failure' => ['transport'];
        yield 'mirror failure' => ['mirror'];
    }

    /** A refused chunk does not prevent the next chunk from landing. */
    #[DataProvider('chunkRefusals')]
    public function testARefusedChunkDoesNotStopLaterChunks(string $refusal): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 350)
            INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
            SELECT id, 'Title ' || id, 'title ' || id, '/title/' || id, 'series', '2026-01-01', '2026-01-01' FROM ids");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            SELECT id, 1, 'sonarr', id, '[]', '2026-01-01', '2026-01-01' FROM media_titles WHERE id >= 100");
        $this->exec('DELETE FROM tag_owed_pushes');
        $rows = [];
        foreach (range(100, 350) as $id) {
            $rows[] = ['mapping_id' => 1, 'media_title_id' => $id, 'operation' => RemoteTagOperation::Add];
        }
        self::assertSucceeded($this->owedPushes->enqueue($rows));
        $gateway = $this->gateway;
        $transaction = $this->transaction;
        if ($refusal === 'empty') {
            $this->gateway->refuseTitleIds = range(100, 349);
        }
        if ($refusal === 'transport') {
            $gateway = self::createMock(RemoteTagGateway::class);
            $gateway->method('types')->willReturn(['sonarr']);
            $gateway->method('ensureRemoteTag')->willReturn(Result::successWithObject(new RemoteTagIdentity('1', 'Remote 1')));
            $gateway->expects(self::exactly(2))->method('apply')->willReturnOnConsecutiveCalls(
                Result::commandFailure('Remote unavailable.'),
                Result::successWithObject(RemoteTagApplyOutcome::allAccepted([350])),
            );
        }
        if ($refusal === 'mirror') {
            $transaction = self::createMock(MediaWriteTransaction::class);
            $transaction->expects(self::exactly(2))->method('run')->willReturnOnConsecutiveCalls(
                Result::databaseFailure('Mirror refused.'),
                Result::successWithInt(1),
            );
        }
        $drainer = new TitleTagPushDrainer(
            $this->main,
            $this->logger,
            $this->factory,
            $this->owedPushes,
            RemoteTagPushFixture::registry($gateway),
            new RemoteTagConnectionResolver($this->main, $this->logger, $this->factory, StubConnectionRegistry::withTypes('sonarr')),
            new TitleTagSatelliteMirror($this->main, $this->logger, $this->factory),
            $transaction,
            new ResultHandler($this->logger),
            new \Tests\Support\StubMediaServerPause(),
            RemoteTagPushFixture::satellites($this->main, $this->logger),
        );
        self::assertSame(['sent' => 1, 'failed' => 250, 'held' => 0], self::assertSucceeded($drainer->drain(1000)));
        if ($refusal !== 'transport') {
            self::assertCount(2, $this->gateway->applied);
            self::assertSame([350], $this->gateway->applied[1]['title_ids']);
        }
        self::assertSame([['queued' => 250, 'attempts' => 1]], $this->rows('SELECT COUNT(*) AS queued, MIN(attempts) AS attempts FROM tag_owed_pushes'));
    }

    /** A refused delete stops repeated claims without sending the same intent twice. */
    public function testARefusedDeleteStopsRepeatedClaims(): void
    {
        $this->refuseWrite('tag_owed_pushes', 'DELETE');
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drainAll(1)));
        self::assertCount(1, $this->gateway->applied);
        self::assertSame([['media_title_id' => 10]], $this->rows('SELECT media_title_id FROM tag_owed_pushes'));
    }


    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new RecordingRemoteTagGateway();
        $this->drainer = RemoteTagPushFixture::drainer(
            $this->main,
            $this->logger,
            $this->factory,
            $this->transaction,
            $this->owedPushes,
            $this->gateway,
            StubConnectionRegistry::withTypes('sonarr'),
        );
    }

    /** One refusal among three titles keeps only the refused title for retry. */
    public function testOneRefusalAmongThreeTitlesKeepsOnlyTheRefusedTitleForRetry(): void
    {
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]'");
        $this->gateway->refuseTitleIds = [11];
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Add],
            ['mapping_id' => 1, 'media_title_id' => 12, 'operation' => RemoteTagOperation::Add],
        ]));

        self::assertSame(['sent' => 2, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));
        self::assertSame([
            ['media_title_id' => 11, 'attempts' => 1, 'last_error' => '1 item(s) were refused.'],
        ], $this->rows('SELECT media_title_id, attempts, last_error FROM tag_owed_pushes'));
        self::assertSame([
            ['media_title_id' => 10, 'tags_json' => '[1]'],
            ['media_title_id' => 11, 'tags_json' => '[]'],
            ['media_title_id' => 12, 'tags_json' => '[1]'],
        ], $this->rows('SELECT media_title_id, tags_json FROM mediamanager_titles ORDER BY media_title_id'));
        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));

        $this->gateway->refuseTitleIds = [];
        $this->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01'");
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
    }

    /** Removes precede adds within one mapping. */
    public function testRemovesPrecedeAddsWithinOneMapping(): void
    {
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => RemoteTagOperation::Remove],
        ]));

        self::assertSame(['sent' => 2, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        self::assertSame(['remove', 'add'], array_column($this->gateway->applied, 'operation'));
    }

    /** An unresolved remote tag keeps the intent and records the refusal. */
    public function testAnUnresolvedRemoteTagKeepsTheIntentAndRecordsTheRefusal(): void
    {
        $this->gateway->failEnsure = true;

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        self::assertSame([
            ['media_title_id' => 10, 'attempts' => 1, 'last_error' => 'The remote refused to resolve the tag.'],
        ], $this->rows('SELECT media_title_id, attempts, last_error FROM tag_owed_pushes'));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedReads(): iterable
    {
        yield 'claim' => ['SELECT id, mapping_id, media_title_id, operation'];
        yield 'mappings' => ['SELECT m.id, c.type AS provider'];
    }

    /** A refused read returns a database failure. */
    #[DataProvider('refusedReads')]
    public function testARefusedReadReturnsADatabaseFailure(string $prefix): void
    {
        $this->db->refuseStatement($prefix);
        $result = $this->drainer->drain(10);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** A refused satellite read keeps the intent for retry. */
    public function testARefusedSatelliteReadKeepsTheIntentForRetry(): void
    {
        $this->db->refuseStatement('SELECT mm.media_title_id, mm.remote_id AS remote_id,');

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        self::assertSame(
            [['media_title_id' => 10, 'attempts' => 1]],
            $this->rows('SELECT media_title_id, attempts FROM tag_owed_pushes'),
        );
    }

    /** @return iterable<string, array{RemoteTagOperation}> */
    public static function mirrorOperations(): iterable
    {
        yield 'add' => [RemoteTagOperation::Add];
        yield 'remove' => [RemoteTagOperation::Remove];
    }

    /** A refused mirror keeps every accepted title owed until the retry mirrors it. */
    #[DataProvider('mirrorOperations')]
    public function testARefusedMirrorKeepsAcceptedTitlesOwed(RemoteTagOperation $operation): void
    {
        $before = $operation === RemoteTagOperation::Add ? '[]' : '[1]';
        $after = $operation === RemoteTagOperation::Add ? '[1]' : '[]';
        $this->exec("UPDATE mediamanager_titles SET tags_json = '{$before}'");
        $this->exec('DELETE FROM tag_owed_pushes');
        self::assertSucceeded($this->owedPushes->enqueue([
            ['mapping_id' => 1, 'media_title_id' => 10, 'operation' => $operation],
            ['mapping_id' => 1, 'media_title_id' => 11, 'operation' => $operation],
        ]));
        $this->refuseWrite('mediamanager_titles', 'UPDATE');

        self::assertSame(['sent' => 0, 'failed' => 2, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        $pending = $this->rows('SELECT media_title_id, attempts, last_error, available_at > CURRENT_TIMESTAMP AS deferred
            FROM tag_owed_pushes ORDER BY media_title_id');
        self::assertSame([10, 11], array_column($pending, 'media_title_id'));
        self::assertSame([1, 1], array_column($pending, 'attempts'));
        self::assertSame([1, 1], array_column($pending, 'deferred'));
        foreach ($pending as $row) {
            self::assertSame(ReaderMessage::DATABASE_ERROR, $row['last_error']);
        }
        self::assertSame([$before, $before, $before], array_column(
            $this->rows('SELECT tags_json FROM mediamanager_titles ORDER BY media_title_id'),
            'tags_json',
        ));
        self::assertCount(1, $this->gateway->applied);
        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drain(10)));
        self::assertCount(1, $this->gateway->applied);

        $this->exec('DROP TRIGGER refuse_write');
        $this->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01'");
        self::assertSame(['sent' => 2, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->drainer->drainAll()));
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
        self::assertSame([$after, $after, $before], array_column(
            $this->rows('SELECT tags_json FROM mediamanager_titles ORDER BY media_title_id'),
            'tags_json',
        ));
        self::assertCount(2, $this->gateway->applied);
        self::assertSame($this->gateway->applied[0], $this->gateway->applied[1]);
    }

    /** A transaction failure without a result keeps the accepted title owed. */
    public function testAMirrorTransactionFailureKeepsTheIntentForRetry(): void
    {
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturn(null);
        $drainer = RemoteTagPushFixture::drainer(
            $this->main,
            $this->logger,
            $this->factory,
            $transaction,
            $this->owedPushes,
            $this->gateway,
            StubConnectionRegistry::withTypes('sonarr'),
        );

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($drainer->drain(10)));
        self::assertSame([
            ['media_title_id' => 10, 'attempts' => 1, 'last_error' => ReaderMessage::DATABASE_ERROR],
        ], $this->rows('SELECT media_title_id, attempts, last_error FROM tag_owed_pushes'));
    }
}
