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
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the group service over the production schema and a real write transaction. */
final class TagGroupServiceTest extends TestCase
{
    private SqliteConnection $db;
    private TagGroupService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->service = new TagGroupService(
            new TagGroupRepository($mainDatabase, $logger, $runnerFactory),
            new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory),
        );
    }

    public function testSaveCreatesAGroupWithItsNormalizedFilters(): void
    {
        $saved = $this->service->save(null, '  Release groups ', 'style-slate', [
            ['field' => 'name', 'operator' => 'starts_with', 'value' => ' - '],
            ['field' => 'titles', 'operator' => 'more_than', 'value' => '10'],
        ]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $group = $saved->getValue();
        self::assertSame('Release groups', $group->name);
        self::assertSame('release groups', $group->nameNormalized);
        self::assertSame('style-slate', $group->color);
        self::assertSame(0, $group->sortOrder);
        self::assertSame(
            '[{"field":"name","operator":"starts_with","value":"-"},{"field":"titles","operator":"more_than","value":10}]',
            $group->joinFiltersJson,
        );
    }

    public function testSaveRenamesRecolorsAndRefiltersAGroup(): void
    {
        $id = $this->createGroup('Release groups');

        $saved = $this->service->save($id, 'Encoders', '#336699', []);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame($id, $saved->getValue()->id);
        self::assertSame('Encoders', $saved->getValue()->name);
        self::assertSame('#336699', $saved->getValue()->color);
        self::assertSame('[]', $saved->getValue()->joinFiltersJson);
    }

    public function testSaveKeepsAGroupsOwnNameWhenOnlyTheCaseChanges(): void
    {
        $id = $this->createGroup('Release groups');

        $saved = $this->service->save($id, 'Release Groups', null, []);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertNull($saved->getValue()->color);
    }

    /** @param array<int|string, mixed> $filters */
    #[DataProvider('invalidSaves')]
    public function testSaveRefusesAnInvalidGroup(string $name, ?string $color, array $filters, string $message): void
    {
        $this->createGroup('Release groups');

        $saved = $this->service->save(null, $name, $color, $filters);

        self::assertTrue($saved->isFailure());
        self::assertSame($message, $saved->getMessage());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tag_groups'));
    }

    /** @return iterable<string, array{string, ?string, array<int|string, mixed>, string}> */
    public static function invalidSaves(): iterable
    {
        yield 'blank name' => ['  ', null, [], 'Group name is required.'];
        yield 'long name' => [
            str_repeat('a', SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH + 1),
            null,
            [],
            'Group names must be ' . SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH . ' characters or fewer.',
        ];
        yield 'not UTF-8' => ["Caf\xe9", null, [], 'Group names must be valid UTF-8 text.'];
        yield 'control character beside a byte that is not UTF-8' => ["Caf\t\xe9", null, [], 'Group names must be valid UTF-8 text.'];
        yield 'control character' => ["Release\tgroups", null, [], 'Group names cannot contain control characters.'];
        yield 'same name another case' => ['RELEASE   groups', null, [], 'A group with that name already exists.'];
        yield 'unknown color' => ['Encoders', 'not-a-color', [], 'Group color must be a palette color, CSS color name, or six-digit hex.'];
        yield 'filter named by position' => [
            'Encoders',
            null,
            [
                ['field' => 'name', 'operator' => 'contains', 'value' => 'x265'],
                ['field' => 'name', 'operator' => 'matches', 'value' => '(unclosed'],
            ],
            'Filter 2 has an invalid regular expression.',
        ];
        yield 'filters not a list' => ['Encoders', null, ['first' => []], 'Filters must be a list.'];
    }

    public function testSaveRefusesAGroupThatNoLongerExists(): void
    {
        $saved = $this->service->save(999, 'Encoders', null, []);

        self::assertTrue($saved->isFailure());
        self::assertSame('The group no longer exists.', $saved->getMessage());
    }

    public function testDeleteLeavesItsTagsUngrouped(): void
    {
        $groupId = $this->createGroup('Release groups');
        [$active, $archived] = $this->createTags(2);
        $this->db->exec('UPDATE tags SET is_archived = 1 WHERE id = ' . $archived);
        self::assertTrue($this->service->setGroup([$active, $archived], $groupId)->isSuccess());

        $deleted = $this->service->delete($groupId);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(2, $deleted->getValue());
        self::assertSame('Group deleted. 2 tags now ungrouped.', $deleted->getMessage());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_groups'));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id IS NULL'));
    }

    public function testDeleteOfAMissingGroupChangesNothing(): void
    {
        $groupId = $this->createGroup('Release groups');
        [$tagId] = $this->createTags(1);
        self::assertTrue($this->service->setGroup([$tagId], $groupId)->isSuccess());

        $deleted = $this->service->delete($groupId + 1);

        self::assertTrue($deleted->isFailure());
        self::assertSame('The group no longer exists.', $deleted->getMessage());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id = ' . $groupId));
    }

    public function testSetGroupMovesTagsAndNoneClearsThem(): void
    {
        $release = $this->createGroup('Release groups');
        $users = $this->createGroup('Request users');
        [$a, $b, $c] = $this->createTags(3);

        $first = $this->service->setGroup([$a, $b, $b, 0], $release);
        $moved = $this->service->setGroup([$b, $c], $users);
        $cleared = $this->service->setGroup([$a], null);

        self::assertTrue($first->isSuccess());
        self::assertSame(2, $first->getValue());
        self::assertSame('2 tags moved to the group.', $first->getMessage());
        self::assertTrue($moved->isSuccess());
        self::assertSame(2, $moved->getValue());
        self::assertTrue($cleared->isSuccess());
        self::assertSame('1 tag moved to Ungrouped.', $cleared->getMessage());
        $counts = $this->service->counts();
        self::assertTrue($counts->isSuccess());
        self::assertSame(0, $counts->getValue()->tagCount($release));
        self::assertSame(2, $counts->getValue()->tagCount($users));
        self::assertSame(1, $counts->getValue()->ungroupedTagCount);
    }

    public function testSetGroupRefusesAMissingGroupOrNoTags(): void
    {
        [$tagId] = $this->createTags(1);

        $missing = $this->service->setGroup([$tagId], 999);
        $empty = $this->service->setGroup([0, -3], null);

        self::assertTrue($missing->isFailure());
        self::assertSame('The group no longer exists.', $missing->getMessage());
        self::assertTrue($empty->isFailure());
        self::assertSame('Choose at least one tag.', $empty->getMessage());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM tags WHERE group_id IS NULL'));
    }

    #[DataProvider('appearanceFollowFlags')]
    public function testUngroupingKeepsAppearanceAndClearsFollowFlags(int $colorFlag, int $iconFlag): void
    {
        $tagId = $this->createFollowingTag($colorFlag, $iconFlag);
        $before = $this->db->querySingle('SELECT color, icon FROM tags WHERE id = ' . $tagId, true);

        $changed = $this->service->setGroup([$tagId], null);

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame(1, $changed->getValue());
        self::assertSame($before, $this->db->querySingle('SELECT color, icon FROM tags WHERE id = ' . $tagId, true));
        self::assertSame(
            ['group_id' => null, 'follow_group_color' => 0, 'follow_group_icon' => 0],
            $this->db->querySingle('SELECT group_id, follow_group_color, follow_group_icon FROM tags WHERE id = ' . $tagId, true),
        );
    }

    #[DataProvider('appearanceFollowFlags')]
    public function testDeletingAGroupKeepsAppearanceAndClearsFollowFlags(int $colorFlag, int $iconFlag): void
    {
        $tagId = $this->createFollowingTag($colorFlag, $iconFlag);
        $before = $this->db->querySingle('SELECT color, icon FROM tags WHERE id = ' . $tagId, true);
        self::assertTrue($this->db->exec('UPDATE tags SET is_archived = 1 WHERE id = ' . $tagId));

        $deleted = $this->service->delete(1);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame($before, $this->db->querySingle('SELECT color, icon FROM tags WHERE id = ' . $tagId, true));
        self::assertSame(
            ['group_id' => null, 'follow_group_color' => 0, 'follow_group_icon' => 0],
            $this->db->querySingle('SELECT group_id, follow_group_color, follow_group_icon FROM tags WHERE id = ' . $tagId, true),
        );
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_groups'));
    }

    public function testMovingToAnotherGroupStillFollowsItsAppearance(): void
    {
        $tagId = $this->createFollowingTag(1, 1);
        $group = $this->service->save(null, 'Another group', 'style-teal', [], 'fa-heart');
        self::assertTrue($group->isSuccess());
        self::assertTrue($this->service->setGroup([$tagId], $group->getValue()->id)->isSuccess());
        self::assertSame(
            ['color' => 'style-teal', 'icon' => 'fa-heart', 'follow_group_color' => 1, 'follow_group_icon' => 1],
            $this->db->querySingle('SELECT color, icon, follow_group_color, follow_group_icon FROM tags WHERE id = ' . $tagId, true),
        );
    }

    /** @return iterable<string, array{int, int}> */
    public static function appearanceFollowFlags(): iterable
    {
        yield 'both' => [1, 1];
        yield 'color' => [1, 0];
        yield 'icon' => [0, 1];
        yield 'neither' => [0, 0];
    }

    /** Creates a tag with independent appearance and the requested inheritance flags. */
    private function createFollowingTag(int $colorFlag, int $iconFlag): int
    {
        $group = $this->service->save(null, 'Following group', 'style-slate', [], 'fa-star');
        self::assertTrue($group->isSuccess());
        [$id] = $this->createTags(1);
        self::assertTrue($this->db->exec(sprintf(
            "UPDATE tags SET color = '#336699', icon = 'fa-heart', follow_group_color = %d, follow_group_icon = %d, group_id = %d WHERE id = %d",
            $colorFlag,
            $iconFlag,
            $group->getValue()->id,
            $id,
        )));

        return $id;
    }

    public function testReorderPutsTheGroupsInTheGivenOrder(): void
    {
        $a = $this->createGroup('Release groups');
        $b = $this->createGroup('Request users');
        $c = $this->createGroup('Kometa');

        $reordered = $this->service->reorder([$c, $a, $b]);

        self::assertTrue($reordered->isSuccess(), $reordered->getMessage());
        self::assertSame(3, $reordered->getValue());
        self::assertSame([$c, $a, $b], $this->groupIds());
    }

    /** @param list<int> $order */
    #[DataProvider('incompleteOrders')]
    public function testReorderRefusesAnOrderThatDoesNotNameEveryGroupOnce(array $order): void
    {
        $this->createGroup('Release groups');
        $this->createGroup('Request users');
        $this->createGroup('Kometa');

        $reordered = $this->service->reorder($order);

        self::assertTrue($reordered->isFailure());
        self::assertSame([1, 2, 3], $this->groupIds());
    }

    /** @return iterable<string, array{list<int>}> */
    public static function incompleteOrders(): iterable
    {
        yield 'missing a group' => [[3, 1]];
        yield 'a group twice' => [[3, 1, 1, 2]];
        yield 'an unknown group' => [[3, 1, 4]];
    }

    public function testJoinMatcherPicksTheFirstMatchingGroupInGroupOrder(): void
    {
        $dash = $this->createGroup('Release groups', [['field' => 'name', 'operator' => 'starts_with', 'value' => '-']]);
        $x265 = $this->createGroup('Download control', [['field' => 'name', 'operator' => 'contains', 'value' => 'x265']]);
        $this->createGroup('Kometa');

        $first = $this->service->joinMatcher();
        self::assertTrue($first->isSuccess());
        $before = $first->getValue()->groupFor('-x265', 12);
        $other = $first->getValue()->groupFor('dont-dl-x265', 8375);
        $none = $first->getValue()->groupFor('amzn', 324);

        self::assertTrue($this->service->reorder([$x265, $dash, 3])->isSuccess());
        $second = $this->service->joinMatcher();
        self::assertTrue($second->isSuccess());
        $after = $second->getValue()->groupFor('-x265', 12);

        self::assertTrue($before->isSuccess() && $other->isSuccess() && $none->isSuccess() && $after->isSuccess());
        self::assertSame($dash, $before->getValue()?->id);
        self::assertSame($x265, $other->getValue()?->id);
        self::assertNull($none->getValue());
        self::assertSame($x265, $after->getValue()?->id);
    }

    /** @param list<array<string, mixed>> $filters */
    private function createGroup(string $name, array $filters = []): int
    {
        $saved = $this->service->save(null, $name, null, $filters);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue()->id;
    }

    /** @return list<int> */
    private function groupIds(): array
    {
        $groups = $this->service->listGroups();
        self::assertTrue($groups->isSuccess());

        return array_map(static fn(TagGroup $group): int => $group->id, $groups->getValue());
    }

    /** @return list<int> */
    private function createTags(int $count): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            self::assertTrue($this->db->exec(
                "INSERT INTO tags (tag_key, label, label_normalized, created_at, updated_at)
                 VALUES ('tag-{$i}', 'tag-{$i}', 'tag-{$i}', '2026-09-27 00:00:00', '2026-09-27 00:00:00')",
            ));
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
