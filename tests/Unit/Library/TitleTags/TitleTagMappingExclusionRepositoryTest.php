<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Pins exclusion storage, pair boundaries and database failures. */
final class TitleTagMappingExclusionRepositoryTest extends TitleTagStorageTest
{
    private TitleTagMappingExclusionRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new TitleTagMappingExclusionRepository($this->main, $this->logger, $this->factory);
    }

    public function testExclusionsAreIdempotentAndListedForOneTitle(): void
    {
        self::assertTrue(self::assertSucceeded($this->repository->pairExists(1, 10)));
        self::assertFalse(self::assertSucceeded($this->repository->pairExists(99, 10)));
        self::assertFalse(self::assertSucceeded($this->repository->pairExists(1, 99)));
        self::assertSame(1, self::assertSucceeded($this->repository->setExcluded(1, 10, true)));
        self::assertSame(0, self::assertSucceeded($this->repository->setExcluded(1, 10, true)));
        self::assertSame(1, self::assertSucceeded($this->repository->setExcluded(2, 10, true)));
        self::assertSame(1, self::assertSucceeded($this->repository->setExcluded(1, 11, true)));
        self::assertSame([1, 2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame([], self::assertSucceeded($this->repository->mappingIdsForTitle(12)));
        self::assertSame(1, self::assertSucceeded($this->repository->setExcluded(1, 10, false)));
        self::assertSame(0, self::assertSucceeded($this->repository->setExcluded(1, 10, false)));
        self::assertSame([2], self::assertSucceeded($this->repository->mappingIdsForTitle(10)));
        self::assertSame([1], self::assertSucceeded($this->repository->mappingIdsForTitle(11)));
        $createdAt = $this->rows('SELECT created_at FROM tag_mapping_exclusions')[0]['created_at'];
        self::assertIsString($createdAt);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt);
    }

    public function testRemovingAnIntegrationAssignmentPreservesEveryOtherOwnerAndTitle(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES
            (10, 1, 'person', '', '2026-01-01'),
            (10, 1, 'rule', '1', '2026-01-01'),
            (10, 2, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 2), ''), '2026-01-01'),
            (11, 1, 'connection', COALESCE((SELECT CAST(connection_id AS TEXT) FROM tag_mappings WHERE id = 1), ''), '2026-01-01')");

        self::assertSame(1, self::assertSucceeded($this->repository->removeIntegrationAssignment(1, 10)));
        self::assertSame([
            ['media_title_id' => 10, 'source_key' => 'mapping:2'],
            ['media_title_id' => 10, 'source_key' => 'manual'],
            ['media_title_id' => 10, 'source_key' => '1'],
            ['media_title_id' => 11, 'source_key' => 'mapping:1'],
        ], $this->rows('SELECT media_title_id, source_key FROM media_title_tags ORDER BY media_title_id, source_kind'));
    }

    /** @param 'pairExists'|'insert'|'delete'|'assignment'|'list' $method */
    #[DataProvider('failedOperations')]
    public function testDatabaseFailuresSurface(string $method, string $prefix): void
    {
        $this->db->refuseStatement($prefix);
        $result = match ($method) {
            'pairExists' => $this->repository->pairExists(1, 10),
            'insert' => $this->repository->setExcluded(1, 10, true),
            'delete' => $this->repository->setExcluded(1, 10, false),
            'assignment' => $this->repository->removeIntegrationAssignment(1, 10),
            'list' => $this->repository->mappingIdsForTitle(10),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failedOperations(): iterable
    {
        yield 'existence' => ['pairExists', 'SELECT 1 FROM (SELECT 1 FROM tag_mappings'];
        yield 'insert' => ['insert', 'INSERT INTO tag_mapping_exclusions'];
        yield 'delete' => ['delete', 'DELETE FROM tag_mapping_exclusions'];
        yield 'assignment' => ['assignment', 'DELETE FROM media_title_tags'];
        yield 'list' => ['list', 'SELECT mapping_id FROM tag_mapping_exclusions'];
    }
}
