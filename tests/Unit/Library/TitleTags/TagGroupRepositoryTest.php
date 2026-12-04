<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\TagGroupRepository;
use PHPUnit\Framework\TestCase;

/** Runs the group SQL against the production schema in memory. */
final class TagGroupRepositoryTest extends TestCase
{
    private WriteCountingSqliteForTagGroups $db;
    private TagGroupRepository $repository;

    protected function setUp(): void
    {
        $this->db = new WriteCountingSqliteForTagGroups(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->repository = new TagGroupRepository($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    public function testCreateAppendsEachGroupAfterTheLast(): void
    {
        $first = $this->createGroup('Release groups');
        $second = $this->createGroup('Request users');
        $this->db->exec('UPDATE tag_groups SET sort_order = 7 WHERE id = ' . $second);
        $third = $this->createGroup('Kometa');

        $groups = $this->repository->listGroups();

        self::assertTrue($groups->isSuccess());
        self::assertSame([$first, $second, $third], array_map(static fn(TagGroup $g): int => $g->id, $groups->getValue()));
        self::assertSame([0, 7, 8], array_map(static fn(TagGroup $g): int => $g->sortOrder, $groups->getValue()));
    }

    public function testGroupOrderBreaksASortOrderTieById(): void
    {
        $first = $this->createGroup('Release groups');
        $second = $this->createGroup('Request users');
        $this->db->exec('UPDATE tag_groups SET sort_order = 0');

        $groups = $this->repository->listGroups();

        self::assertTrue($groups->isSuccess());
        self::assertSame([$first, $second], array_map(static fn(TagGroup $g): int => $g->id, $groups->getValue()));
    }

    public function testFindByIdReadsEveryColumn(): void
    {
        $created = $this->repository->create('Release groups', 'release groups', 'style-slate', '[{"field":"name","operator":"starts_with","value":"-"}]');
        self::assertTrue($created->isSuccess());

        $found = $this->repository->findById($created->getValue());
        $missing = $this->repository->findById(999);

        self::assertTrue($found->isSuccess());
        $group = $found->getValue();
        self::assertInstanceOf(TagGroup::class, $group);
        self::assertSame('Release groups', $group->name);
        self::assertSame('release groups', $group->nameNormalized);
        self::assertSame('style-slate', $group->color);
        self::assertSame('[{"field":"name","operator":"starts_with","value":"-"}]', $group->joinFiltersJson);
        self::assertTrue($missing->isSuccess());
        self::assertNull($missing->getValue());
    }

    public function testNameTakenIgnoresTheGroupBeingSaved(): void
    {
        $id = $this->createGroup('Release groups');

        $other = $this->repository->nameTaken('release groups', null);
        $self = $this->repository->nameTaken('release groups', $id);

        self::assertTrue($other->isSuccess() && $other->getValue());
        self::assertTrue($self->isSuccess());
        self::assertFalse($self->getValue());
    }

    public function testSetGroupForManyTagsRunsOneStatementPerChunk(): void
    {
        $groupId = $this->createGroup('Release groups');
        $tagIds = $this->createTags(2 * SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE + 1);

        $this->db->writeCount = 0;
        $assigned = $this->repository->assignTags($tagIds, $groupId);

        self::assertTrue($assigned->isSuccess());
        self::assertSame(count($tagIds), $assigned->getValue());
        self::assertSame(3, $this->db->writeCount);
        self::assertSame(count($tagIds), $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id = ' . $groupId));
    }

    public function testSetGroupCountsOnlyTagsWhoseGroupChanged(): void
    {
        $groupId = $this->createGroup('Release groups');
        $tagIds = $this->createTags(3);
        self::assertTrue($this->repository->assignTags([$tagIds[0]], $groupId)->isSuccess());

        $again = $this->repository->assignTags($tagIds, $groupId);
        $cleared = $this->repository->assignTags([$tagIds[0], $tagIds[1]], null);

        self::assertTrue($again->isSuccess());
        self::assertSame(2, $again->getValue());
        self::assertTrue($cleared->isSuccess());
        self::assertSame(2, $cleared->getValue());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id = ' . $groupId));
    }

    public function testUngroupTagsClearsArchivedTagsToo(): void
    {
        $groupId = $this->createGroup('Release groups');
        $keptGroupId = $this->createGroup('Request users');
        [$active, $archived, $elsewhere] = $this->createTags(3);
        $this->db->exec('UPDATE tags SET is_archived = 1 WHERE id = ' . $archived);
        self::assertTrue($this->repository->assignTags([$active, $archived], $groupId)->isSuccess());
        self::assertTrue($this->repository->assignTags([$elsewhere], $keptGroupId)->isSuccess());

        $ungrouped = $this->repository->ungroupTags($groupId);
        $deleted = $this->repository->delete($groupId);

        self::assertTrue($ungrouped->isSuccess());
        self::assertSame(2, $ungrouped->getValue());
        self::assertTrue($deleted->isSuccess());
        self::assertSame(1, $deleted->getValue());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id = ' . $keptGroupId));
    }

    public function testTheForeignKeyRefusesToDeleteAGroupThatStillHoldsTags(): void
    {
        $groupId = $this->createGroup('Release groups');
        self::assertTrue($this->repository->assignTags($this->createTags(1), $groupId)->isSuccess());

        $deleted = $this->repository->delete($groupId);

        self::assertTrue($deleted->isFailure());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tag_groups'));
    }

    public function testCountTagsLeavesArchivedTagsOut(): void
    {
        $release = $this->createGroup('Release groups');
        $empty = $this->createGroup('Kometa');
        [$a, $b, $archived, , $looseArchived] = $this->createTags(5);
        $this->db->exec("UPDATE tags SET is_archived = 1 WHERE id IN ({$archived}, {$looseArchived})");
        self::assertTrue($this->repository->assignTags([$a, $b, $archived], $release)->isSuccess());

        $counts = $this->repository->countTags();

        self::assertTrue($counts->isSuccess());
        $value = $counts->getValue();
        self::assertSame([$release, $empty], array_map(static fn(TagGroup $g): int => $g->id, $value->groups));
        self::assertSame(2, $value->tagCount($release));
        self::assertSame(0, $value->tagCount($empty));
        self::assertSame(1, $value->ungroupedTagCount);
    }

    public function testSetSortOrderSkipsAGroupAlreadyInPlace(): void
    {
        $id = $this->createGroup('Release groups');

        $same = $this->repository->setSortOrder($id, 0);
        $moved = $this->repository->setSortOrder($id, 3);

        self::assertTrue($same->isSuccess());
        self::assertSame(0, $same->getValue());
        self::assertTrue($moved->isSuccess());
        self::assertSame(1, $moved->getValue());
    }

    private function createGroup(string $name): int
    {
        $created = $this->repository->create($name, mb_strtolower($name), null, '[]');
        self::assertTrue($created->isSuccess());

        return $created->getValue();
    }

    /** @return list<int> */
    private function createTags(int $count): array
    {
        $statement = $this->db->prepare(
            "INSERT INTO tags (tag_key, label, label_normalized, created_at, updated_at)
             VALUES (:key, :key, :key, '2026-09-27 00:00:00', '2026-09-27 00:00:00')",
        );
        self::assertNotFalse($statement);
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $statement->bindValue(':key', 'tag-' . $i);
            self::assertNotFalse($statement->execute());
            $statement->reset();
            $ids[] = $this->db->lastInsertRowID();
        }

        return $ids;
    }

    private function scalar(string $sql): int
    {
        $value = $this->db->querySingle($sql);
        self::assertIsInt($value);

        return $value;
    }
}

/** Counts writes, since the statement runner reads `changes()` once after each one. */
final class WriteCountingSqliteForTagGroups extends SqliteConnection
{
    public int $writeCount = 0;

    public function changes(): int
    {
        $this->writeCount++;

        return parent::changes();
    }
}
