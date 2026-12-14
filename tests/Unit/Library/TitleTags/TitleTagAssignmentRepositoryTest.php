<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\State\TitleTagChangeOutcome;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/**
 * Pins a person's operations on the tags of many titles, who each change names, the counts, and
 * storage failures. The fixture gives title 10 tag 1 from connection 1.
 */
final class TitleTagAssignmentRepositoryTest extends TitleTagStorageTest
{
    private TitleTagAssignmentRepository $assignments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assignments = new TitleTagAssignmentRepository($this->main, $this->logger, $this->factory, $this->stack->changes);
    }

    /** A removal turns the tag off for the title named and leaves every other title and tag. */
    public function testRemovalTurnsOffOnlyTheTagAndTitleNamed(): void
    {
        self::assertSame(3, $this->outcome($this->assignments->applyPersonOperation([10, 11], [1, 2], 'add'))->added, 'Title 10 already had tag 1.');
        self::assertSame(1, $this->outcome($this->assignments->applyPersonOperation([10], [1], 'remove'))->removed);
        self::assertSame([
            ['media_title_id' => 10, 'tag_id' => 2, 'source_kind' => 'person'],
            ['media_title_id' => 11, 'tag_id' => 1, 'source_kind' => 'person'],
            ['media_title_id' => 11, 'tag_id' => 2, 'source_kind' => 'person'],
        ], $this->rows('SELECT media_title_id, tag_id, source_kind FROM media_title_tags ORDER BY media_title_id, tag_id'));
        self::assertSame([['media_title_id' => 10, 'tag_id' => 1, 'source_kind' => 'person']], $this->rows('SELECT media_title_id, tag_id, source_kind FROM title_tag_removals'));
    }

    /** Clear ignores the tags supplied and turns every tag of the title off, whoever turned it on. */
    public function testClearTurnsEveryTagOffAndAddsNoneBack(): void
    {
        self::assertSame(1, $this->outcome($this->assignments->applyPersonOperation([10], [1, 2], 'add'))->added);
        self::assertSame(2, $this->outcome($this->assignments->applyPersonOperation([10], [2], 'clear'))->removed);
        self::assertSame([], $this->rows('SELECT tag_id FROM media_title_tags'));
    }

    /** A person signed in is named as the one who made the change, in the state and its history. */
    public function testTheChangeNamesTheUser(): void
    {
        $this->exec("INSERT INTO users (id, username, password_hash) VALUES (7, 'owner', 'fixture')");
        self::assertSame(1, $this->outcome($this->assignments->applyPersonOperation([11], [2], 'add', 7))->added);
        self::assertSame([['source_key' => '7']], $this->rows("SELECT source_key FROM media_title_tags WHERE source_kind = 'person'"));
        self::assertSame([['source_key' => '7']], $this->rows("SELECT source_key FROM runtime.title_tag_changes WHERE source_kind = 'person'"));
    }

    /** Counts include each tag and each title, across the chunks of a large selection. */
    public function testChunkedReplacementAndClearReportEveryChange(): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 600)
            INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
            SELECT id, '/retained/' || id, 'movie', '2026-01-01', '2026-01-01' FROM ids");
        $ids = range(100, 600);
        self::assertSame(1002, $this->outcome($this->assignments->applyPersonOperation($ids, [1, 2], 'add'))->added);
        self::assertSame(501, $this->outcome($this->assignments->applyPersonOperation($ids, [2], 'replace'))->removed);
        self::assertSame(501, $this->outcome($this->assignments->applyPersonOperation($ids, [], 'clear'))->removed);
        self::assertSame([], $this->rows('SELECT * FROM media_title_tags WHERE media_title_id >= 100'));
    }

    /** A merge carries every title of the tag to the kept tag as Tabularr's own change. */
    public function testMoveCarriesEveryTitleAsTabularrsChange(): void
    {
        self::assertSame(2, $this->outcome($this->assignments->applyPersonOperation([11, 12], [1], 'add'))->added);
        self::assertSame(3, $this->outcome($this->assignments->moveAssignments(1, 2))->added);
        self::assertSame([
            ['media_title_id' => 10, 'source_kind' => 'tabularr'],
            ['media_title_id' => 11, 'source_kind' => 'tabularr'],
            ['media_title_id' => 12, 'source_kind' => 'tabularr'],
        ], $this->rows('SELECT media_title_id, source_kind FROM media_title_tags WHERE tag_id = 2 ORDER BY media_title_id'));
    }

    /** @return iterable<string, array{string}> */
    public static function deletionOperations(): iterable
    {
        yield 'remove' => ['remove'];
        yield 'replace' => ['replace'];
        yield 'clear' => ['clear'];
    }

    /** A refused write returns a database failure and keeps the tag on. */
    #[DataProvider('deletionOperations')]
    public function testARefusedRemovalKeepsTheTagOn(string $operation): void
    {
        self::assertSame(1, $this->outcome($this->assignments->applyPersonOperation([11], [2], 'add'))->added);
        $this->refuseWrite('media_title_tags', 'DELETE');
        $result = $this->assignments->applyPersonOperation([11], $operation === 'replace' ? [1] : [2], $operation);
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([['tag_id' => 2]], $this->rows('SELECT tag_id FROM media_title_tags WHERE media_title_id = 11'));
    }

    /** A refused write of the kept tag refuses the merge and changes nothing. */
    public function testARefusedMoveReturnsFailure(): void
    {
        $this->refuseWrite('media_title_tags', 'INSERT');
        $result = $this->assignments->moveAssignments(1, 2);
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([['tag_id' => 1]], $this->rows('SELECT tag_id FROM media_title_tags WHERE media_title_id = 10'));
    }

    /** @param \App\Core\Models\Result<TitleTagChangeOutcome> $result */
    private function outcome(\App\Core\Models\Result $result): TitleTagChangeOutcome
    {
        $outcome = self::assertSucceeded($result);
        self::assertInstanceOf(TitleTagChangeOutcome::class, $outcome);

        return $outcome;
    }
}
