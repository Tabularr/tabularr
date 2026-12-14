<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\Library\TitleTags\TitleTagMappingExclusionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Verifies hides and restores against the real pull, differ and storage schema. */
final class TitleTagMappingExclusionServiceTest extends TitleTagStorageTest
{
    private TitleTagMappingExclusionService $service;
    private TitleTagMappingExclusionRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new TitleTagMappingExclusionRepository($this->main, $this->logger, $this->factory);
        $this->service = new TitleTagMappingExclusionService($this->repository, $this->owedPushes, $this->transaction, $this->fixture->integration);
    }

    /** @param list<int>|null $scope */
    #[DataProvider('pullScopes')]
    public function testHiddenPairsSurvivePullsAndShowRestoresOnlyTheRequestedPair(?array $scope): void
    {
        self::assertSame(1, self::assertSucceeded($this->service->setExclusion(1, 10, true)));
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSucceeded($this->fixture->integration->syncInbound($scope));
        self::assertSame([['media_title_id' => 11], ['media_title_id' => 12]], $this->rows('SELECT media_title_id FROM media_title_tags ORDER BY media_title_id'));
        self::assertSame([['tags_json' => '[1]']], $this->rows('SELECT tags_json FROM mediamanager_titles WHERE media_title_id = 10'));

        $this->exec("DELETE FROM media_title_tags WHERE media_title_id = 11");
        self::assertSame(1, self::assertSucceeded($this->service->setExclusion(1, 10, false)));
        self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame([['media_title_id' => 10], ['media_title_id' => 12]], $this->rows('SELECT media_title_id FROM media_title_tags ORDER BY media_title_id'));
    }

    /** @return iterable<string, array{list<int>|null}> */
    public static function pullScopes(): iterable
    {
        yield 'whole' => [null];
        yield 'scoped' => [[10, 11, 12]];
    }

    public function testBothWaysHideSuppressesAddsAndRemovesInTheEnqueuerAndDifferencePass(): void
    {
        $this->exec('UPDATE tag_mapping_titles SET send_operation = NULL, send_state = NULL, attempts = 0');
        $this->exec('UPDATE tag_mappings SET enabled = 0 WHERE id = 2');
        self::assertSucceeded($this->fixture->integration->syncInbound());
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSucceeded($this->service->setExclusion(1, 11, true));
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
            VALUES (11, 1, 'person', '', '2026-01-01')");
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 11");
        $enqueuer = new TitleTagPushEnqueuer($this->main, $this->logger, $this->factory, $this->owedPushes);
        $differ = new TitleTagOutboundDiffer($this->main, $this->logger, $this->factory, $this->owedPushes, $this->transaction);

        self::assertSame(0, self::assertSucceeded($enqueuer->enqueueForTitles([10, 11], [1])));
        self::assertSame(['add' => 0, 'remove' => 0], self::assertSucceeded($differ->enqueueDifferences()));
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    #[DataProvider('pushStates')]
    public function testHideDeletesEveryOwedPushStateForOnlyItsPair(int $attempts): void
    {
        $this->exec("UPDATE tag_owed_pushes SET send_operation = 'remove', attempts = {$attempts}");
        $this->exec("INSERT INTO tag_owed_pushes (mapping_id, media_title_id, send_operation, available_at, created_at, updated_at) VALUES
            (1, 11, 'add', '2000-01-01', '2000-01-01', '2000-01-01'),
            (2, 10, 'remove', '2000-01-01', '2000-01-01', '2000-01-01')");

        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSame([
            ['mapping_id' => 1, 'media_title_id' => 11],
            ['mapping_id' => 2, 'media_title_id' => 10],
        ], $this->rows('SELECT mapping_id, media_title_id FROM tag_mapping_titles WHERE send_state IS NOT NULL ORDER BY mapping_id'));
    }

    /** @return iterable<string, array{int}> */
    public static function pushStates(): iterable
    {
        yield 'queued' => [0];
        yield 'failed' => [2];
        yield 'exhausted' => [5];
        yield 'refused' => [6];
    }

    public function testADifferencePassDeletesARefusedHiddenPair(): void
    {
        self::assertSucceeded($this->repository->setExcluded(1, 10, true));
        $this->exec("UPDATE tag_owed_pushes SET send_operation = 'remove', attempts = 6");
        $this->exec('UPDATE tag_mappings SET enabled = 0 WHERE id = 2');
        self::assertSucceeded($this->fixture->integration->syncInbound());
        $differ = new TitleTagOutboundDiffer($this->main, $this->logger, $this->factory, $this->owedPushes, $this->transaction);

        self::assertSame(['add' => 0, 'remove' => 0], self::assertSucceeded($differ->enqueueDifferences()));
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    public function testUnlinkCascadesTheExclusion(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSucceeded($this->service->setExclusion(2, 10, true));

        self::assertSame(1, self::assertSucceeded($this->fixture->integration->deleteMapping(1)));
        self::assertSame([2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
    }

    public function testAPlexHidePreservesTheSameLocalTagFromAnotherLink(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("UPDATE tag_mappings SET connection_id = 2, remote_key = 'Kids', tag_id = 1 WHERE id = 2");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, labels_json, created_at, updated_at)
            VALUES (10, 2, 'plex', '10', '[\"Kids\"]', '2026-01-01', '2026-01-01')");
        self::assertSucceeded($this->fixture->integration->syncInbound());
        self::assertSame(1, self::assertSucceeded($this->service->setExclusion(2, 10, true)));
        self::assertSucceeded($this->fixture->integration->syncInbound());

        self::assertSame([['source_key' => 'mapping:1']], $this->rows('SELECT source_key FROM media_title_tags WHERE media_title_id = 10'));
        self::assertSame([2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame([['labels_json' => '["Kids"]']], $this->rows('SELECT labels_json FROM mediaserver_titles'));
        self::assertSame(1, self::assertSucceeded($this->service->setExclusion(2, 10, false)));
        self::assertCount(2, $this->rows('SELECT source_key FROM media_title_tags WHERE media_title_id = 10'));
    }

    public function testAFailedPairReadLeavesAllStateAlone(): void
    {
        $this->db->refuseStatement('SELECT 1 FROM (SELECT 1 FROM tag_mappings');
        $result = $this->service->setExclusion(1, 10, true);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_exclusions'));
        self::assertCount(1, $this->rows('SELECT * FROM media_title_tags'));
        self::assertCount(1, $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    #[DataProvider('hideFailures')]
    public function testHideRollsBackEveryWriteOnFailure(string $table, string $operation): void
    {
        $this->refuseWrite($table, $operation);
        $before = $this->rows('SELECT * FROM media_title_tags');
        $queued = $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL');

        $result = $this->service->setExclusion(1, 10, true);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame($before, $this->rows('SELECT * FROM media_title_tags'));
        self::assertSame($queued, $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hideFailures(): iterable
    {
        yield 'exclusion' => ['tag_mapping_exclusions', 'INSERT'];
        yield 'assignment' => ['media_title_tags', 'DELETE'];
        yield 'owed push' => ['tag_owed_pushes', 'DELETE'];
    }

    #[DataProvider('invalidPairs')]
    public function testInvalidPairsChangeNothing(int $mappingId, int $titleId): void
    {
        foreach ([true, false] as $excluded) {
            $result = $this->service->setExclusion($mappingId, $titleId, $excluded);
            self::assertSame([true, ResultSubtype::InvalidArgumentFailure], [$result->isFailure(), $result->getSubtype()]);
        }
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_exclusions'));
        self::assertCount(1, $this->rows('SELECT * FROM media_title_tags'));
        self::assertCount(1, $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
    }

    /** @return iterable<string, array{int, int}> */
    public static function invalidPairs(): iterable
    {
        yield 'missing mapping' => [0, 10];
        yield 'missing title' => [1, 0];
        yield 'unknown mapping' => [99, 10];
        yield 'unknown title' => [1, 99];
    }

    public function testFailedShowDeletionKeepsTheHideAndSkipsThePull(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        $this->refuseWrite('tag_mapping_exclusions', 'DELETE');
        $inbound = self::createMock(TitleTagInboundSync::class);
        $inbound->expects(self::never())->method('syncInbound');
        $service = new TitleTagMappingExclusionService($this->repository, $this->owedPushes, $this->transaction, $inbound);

        self::assertTrue($service->setExclusion(1, 10, false)->isFailure());
        self::assertSame([1], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
    }

    public function testShowReportsAPullFailureAfterRemovingTheHide(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        $inbound = self::createMock(TitleTagInboundSync::class);
        $inbound->expects(self::once())->method('syncInbound')->with([10], [1], null)
            ->willReturnCallback(function (): Result {
                self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
                return Result::databaseFailure('Pull failed.');
            });
        $service = new TitleTagMappingExclusionService($this->repository, $this->owedPushes, $this->transaction, $inbound);

        $result = $service->setExclusion(1, 10, false);
        self::assertSame([true, 'Pull failed.'], [$result->isFailure(), $result->getMessage()]);
    }
}
