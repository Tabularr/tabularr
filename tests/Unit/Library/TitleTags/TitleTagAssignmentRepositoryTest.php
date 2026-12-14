<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;
use Tests\Support\TitleTagStack;

/** Pins manual ownership, attribution, counts, and storage failures. */
final class TitleTagAssignmentRepositoryTest extends TitleTagStorageTest
{
    private TitleTagAssignmentRepository $assignments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assignments = new TitleTagAssignmentRepository($this->main, $this->logger, $this->factory, TitleTagStack::over($this->main, $this->logger, $this->factory)->changes);
    }

    /** Removal reports deleted rows and preserves every other owner and title. */
    public function testRemovalDoesNotReinsertTheSelectedTag(): void
    {
        self::assertSame(4, self::assertSucceeded($this->assignments->applyManualOperation([10, 11], [1, 2], 'add')));
        self::assertSame(1, self::assertSucceeded($this->assignments->applyManualOperation([10], [1], 'remove')));
        self::assertSame([
            ['media_title_id' => 10, 'tag_id' => 1, 'source_kind' => 'integration'],
            ['media_title_id' => 10, 'tag_id' => 2, 'source_kind' => 'manual'],
            ['media_title_id' => 11, 'tag_id' => 1, 'source_kind' => 'manual'],
            ['media_title_id' => 11, 'tag_id' => 2, 'source_kind' => 'manual'],
        ], $this->rows('SELECT media_title_id, tag_id, source_kind FROM media_title_tags ORDER BY media_title_id, tag_id, source_kind'));
    }

    /** Clear ignores supplied tags and removes only manual owners. */
    public function testClearWithSelectedTagsDoesNotAddThemBack(): void
    {
        self::assertSame(2, self::assertSucceeded($this->assignments->applyManualOperation([10], [1, 2], 'add')));
        self::assertSame(2, self::assertSucceeded($this->assignments->applyManualOperation([10], [2], 'clear')));
        self::assertSame([['tag_id' => 1, 'source_kind' => 'integration']], $this->rows('SELECT tag_id, source_kind FROM media_title_tags'));
    }

    /** A supplied user remains the assignment's owner. */
    public function testAssignmentKeepsTheUserId(): void
    {
        $this->exec("INSERT INTO users (id, username, password_hash) VALUES (7, 'owner', 'fixture')");
        self::assertSame(1, self::assertSucceeded($this->assignments->applyManualOperation([11], [2], 'add', 7)));
        self::assertSame([['assigned_by_user_id' => 7]], $this->rows("SELECT assigned_by_user_id FROM media_title_tags WHERE source_kind = 'manual'"));
    }

    /** Counts include each tag and each title chunk without requiring files. */
    public function testChunkedReplacementAndClearReportEveryChangedRow(): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 600)
            INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
            SELECT id, '/retained/' || id, 'movie', '2026-01-01', '2026-01-01' FROM ids");
        $ids = range(100, 600);
        self::assertSame(1002, self::assertSucceeded($this->assignments->applyManualOperation($ids, [1, 2], 'add')));
        self::assertSame(1503, self::assertSucceeded($this->assignments->applyManualOperation($ids, [2], 'replace')));
        self::assertSame(501, self::assertSucceeded($this->assignments->applyManualOperation($ids, [], 'clear')));
        self::assertSame([], $this->rows("SELECT * FROM media_title_tags WHERE source_kind = 'manual'"));
    }

    /** A merge counts inserted and removed provenance rows. */
    public function testMoveCountsBothSidesAndPreservesAttribution(): void
    {
        self::assertSame(2, self::assertSucceeded($this->assignments->applyManualOperation([10, 11], [1], 'add')));
        self::assertSame(6, self::assertSucceeded($this->assignments->moveAssignments(1, 2)));
        self::assertSame([
            ['media_title_id' => 10, 'tag_id' => 2, 'source_kind' => 'integration', 'source_key' => 'mapping:1'],
            ['media_title_id' => 10, 'tag_id' => 2, 'source_kind' => 'manual', 'source_key' => 'manual'],
            ['media_title_id' => 11, 'tag_id' => 2, 'source_kind' => 'manual', 'source_key' => 'manual'],
        ], $this->rows('SELECT media_title_id, tag_id, source_kind, source_key FROM media_title_tags ORDER BY media_title_id, source_kind'));
    }

    /** @return iterable<string, array{string}> */
    public static function deletionOperations(): iterable
    {
        yield 'remove' => ['remove'];
        yield 'replace' => ['replace'];
        yield 'clear' => ['clear'];
    }

    /** A refused deletion returns failure and keeps the previous assignment. */
    #[DataProvider('deletionOperations')]
    public function testARefusedDeletionKeepsThePreviousAssignment(string $operation): void
    {
        self::assertSame(1, self::assertSucceeded($this->assignments->applyManualOperation([11], [2], 'add')));
        $this->refuseWrite('media_title_tags', 'DELETE');
        $result = $this->assignments->applyManualOperation([11], [2], $operation);
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([['tag_id' => 2]], $this->rows('SELECT tag_id FROM media_title_tags WHERE media_title_id = 11'));
    }

    /** A failed source deletion refuses the merge after its insert. */
    public function testARefusedMoveDeletionReturnsFailure(): void
    {
        $this->refuseWrite('media_title_tags', 'DELETE');
        $result = $this->assignments->moveAssignments(1, 2);
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }
}
