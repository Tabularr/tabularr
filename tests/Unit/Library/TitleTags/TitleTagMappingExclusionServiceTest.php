<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\Library\TitleTags\TitleTagMappingExclusionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/**
 * Hide on This Title and Show Here against the real reads, comparison, and storage schema. A
 * hidden pair is neither read nor sent, hiding changes no tag of the title, and Show Here reads
 * the pair again as a first read.
 *
 * The fixture is one Sonarr connection with tags 1 and 2 linked Both Ways as links 1 and 2,
 * titles 10, 11, and 12 whose items hold Sonarr tag 1, tag 1 on for title 10 from Sonarr, and
 * link 1 owing an add on title 10.
 */
final class TitleTagMappingExclusionServiceTest extends TitleTagStorageTest
{
    private TitleTagMappingExclusionService $service;
    private TitleTagMappingExclusionRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new TitleTagMappingExclusionRepository($this->main, $this->logger, $this->factory);
        $this->service = new TitleTagMappingExclusionService($this->repository, $this->stack->sends, $this->transaction, $this->stack->reads);
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
            VALUES (1, 10, '10', '2026-01-01'), (1, 11, '11', '2026-01-01'), (1, 12, '12', '2026-01-01')");
    }

    /**
     * A hidden pair is not read, so the read turns the tag on only for the other titles, and
     * hiding changed no tag. Show Here reads the pair again, where nothing held is no removal.
     *
     * @param list<int>|null $scope
     */
    #[DataProvider('readScopes')]
    public function testAHiddenPairIsNotReadAndShowHereReadsOnlyThatPair(?array $scope): void
    {
        self::assertSame(0, self::assertSucceeded($this->service->setExclusion(1, 10, true)));
        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id = 10'), 'Hiding forgets what the pair confirmed and owes.');
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 10");
        self::assertSucceeded($this->stack->reads->readTags($scope, null, null, true));
        self::assertSame([['media_title_id' => 10], ['media_title_id' => 11], ['media_title_id' => 12]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'));

        self::assertSame(0, self::assertSucceeded($this->service->setExclusion(1, 10, false)));
        self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame([['confirmed' => 0]], $this->rows('SELECT confirmed FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id = 10'));
        self::assertSame([['media_title_id' => 10], ['media_title_id' => 11], ['media_title_id' => 12]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'));
    }

    /** @return iterable<string, array{list<int>|null}> */
    public static function readScopes(): iterable
    {
        yield 'whole' => [null];
        yield 'scoped' => [[10, 11, 12]];
    }

    /** A Both Ways link hidden on a title sends it neither an addition nor a removal. */
    public function testABothWaysHideOwesNeitherAnAdditionNorARemoval(): void
    {
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at) VALUES (1, 10, 1, '2026-01-01')");
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSucceeded($this->service->setExclusion(1, 11, true));
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (11, 1, 'person', '', '2026-01-01')");
        $this->exec('DELETE FROM media_title_tags WHERE media_title_id = 10');

        self::assertSucceeded($this->stack->sends->owe([[10, 1], [11, 1]]));
        self::assertSucceeded($this->stack->sends->oweAll());

        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id IN (10, 11) AND send_state IS NOT NULL'));
    }

    #[DataProvider('sendStates')]
    public function testHideForgetsEverySendOfOnlyItsPair(string $state, int $attempts): void
    {
        $this->exec("UPDATE tag_mapping_titles SET send_operation = 'remove', send_state = '{$state}', attempts = {$attempts}");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES
            (1, 11, 0, 'add', 'waiting', '2000-01-01'),
            (2, 10, 1, 'remove', 'waiting', '2000-01-01')");

        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSame([
            ['mapping_id' => 1, 'media_title_id' => 11],
            ['mapping_id' => 2, 'media_title_id' => 10],
        ], $this->rows('SELECT mapping_id, media_title_id FROM tag_mapping_titles ORDER BY mapping_id'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function sendStates(): iterable
    {
        yield 'waiting' => ['waiting', 0];
        yield 'failed' => ['waiting', 2];
        yield 'sent' => ['sent', 1];
        yield 'refused' => ['refused', 5];
    }

    /** A pair hidden while it held a refused send keeps that record, and the comparison owes it nothing more. */
    public function testTheComparisonOwesAHiddenPairNothing(): void
    {
        self::assertSucceeded($this->repository->setExcluded(1, 10, true));
        $this->exec("UPDATE tag_mapping_titles SET send_operation = 'remove', send_state = 'refused', attempts = 5");
        $this->exec('DELETE FROM media_title_tags');

        self::assertSucceeded($this->stack->sends->oweAll());

        self::assertSame([['send_state' => 'refused']], $this->rows('SELECT send_state FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id = 10'));
        self::assertSame([], $this->rows("SELECT * FROM tag_mapping_titles WHERE send_state = 'waiting'"));
    }

    public function testUnlinkCascadesTheExclusion(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        self::assertSucceeded($this->service->setExclusion(2, 10, true));

        self::assertSame(1, self::assertSucceeded($this->fixture->integration->deleteMapping(1)));
        self::assertSame([2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
    }

    /** A Plex link hidden on a title leaves the title's tag on and the label in Plex, and Show Here reads the pair again. */
    public function testAPlexHideLeavesTheTagAndShowHereReadsThePairAgain(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("UPDATE tag_mappings SET connection_id = 2, remote_key = 'Kids', tag_id = 1 WHERE id = 2");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 2, 'plex', '10', 'movie', '[\"Kids\"]', '2026-01-01', '2026-01-01')");
        self::assertSucceeded($this->stack->reads->readTags(null, null, [2], true));
        self::assertSame(1, $this->confirmed(2, 10));
        self::assertSame(0, self::assertSucceeded($this->service->setExclusion(2, 10, true)));
        $this->exec("UPDATE mediaserver_titles SET labels_json = '[]'");
        self::assertSucceeded($this->stack->reads->readTags(null, null, [2], true));

        self::assertSame([['source_kind' => 'connection', 'source_key' => '1']], $this->rows('SELECT source_kind, source_key FROM media_title_tags WHERE media_title_id = 10'), 'The hidden pair\'s read is no removal.');
        self::assertSame([2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame(0, self::assertSucceeded($this->service->setExclusion(2, 10, false)));
        self::assertSame(0, $this->confirmed(2, 10));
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
        $records = $this->rows('SELECT * FROM tag_mapping_titles');

        $result = $this->service->setExclusion(1, 10, true);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame($before, $this->rows('SELECT * FROM media_title_tags'));
        self::assertSame($records, $this->rows('SELECT * FROM tag_mapping_titles'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hideFailures(): iterable
    {
        yield 'exclusion' => ['tag_mapping_exclusions', 'INSERT'];
        yield 'link record' => ['tag_mapping_titles', 'DELETE'];
    }

    /** Hiding writes no tag and no history, whatever the pair held. */
    public function testHidingChangesNoTagAndWritesNoHistory(): void
    {
        $before = $this->rows('SELECT * FROM media_title_tags ORDER BY media_title_id, tag_id');

        self::assertSucceeded($this->service->setExclusion(1, 10, true));

        self::assertSame($before, $this->rows('SELECT * FROM media_title_tags ORDER BY media_title_id, tag_id'));
        self::assertSame([], $this->rows('SELECT * FROM runtime.title_tag_changes'));
        self::assertSame([], $this->rows('SELECT * FROM title_tag_removals'));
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

    public function testFailedShowDeletionKeepsTheHideAndSkipsTheRead(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        $this->refuseWrite('tag_mapping_exclusions', 'DELETE');
        $inbound = self::createMock(TitleTagInboundSync::class);
        $inbound->expects(self::never())->method('readTags');
        $service = new TitleTagMappingExclusionService($this->repository, $this->stack->sends, $this->transaction, $inbound);

        self::assertTrue($service->setExclusion(1, 10, false)->isFailure());
        self::assertSame([1], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
    }

    public function testShowReportsAReadFailureAfterRemovingTheHide(): void
    {
        self::assertSucceeded($this->service->setExclusion(1, 10, true));
        $inbound = self::createMock(TitleTagInboundSync::class);
        $inbound->expects(self::once())->method('readTags')->with([10], [1])
            ->willReturnCallback(function (): Result {
                self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
                return Result::databaseFailure('Read failed.');
            });
        $service = new TitleTagMappingExclusionService($this->repository, $this->stack->sends, $this->transaction, $inbound);

        $result = $service->setExclusion(1, 10, false);
        self::assertSame([true, 'Read failed.'], [$result->isFailure(), $result->getMessage()]);
    }

    private function confirmed(int $mappingId, int $titleId): ?int
    {
        $row = $this->rows("SELECT confirmed FROM tag_mapping_titles WHERE mapping_id = {$mappingId} AND media_title_id = {$titleId}")[0] ?? null;

        return $row === null ? null : \App\Core\Utils\RowCast::nullableInt($row['confirmed'] ?? null);
    }
}
