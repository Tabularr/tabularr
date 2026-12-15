<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Core\Models\Result;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use App\Library\TitleTags\Sync\TagFilterSet;
use App\Library\TitleTags\Sync\TagGroupJoinMatcher;
use App\Library\TitleTags\Sync\TagNameIndex;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagRemoteDeleteAction;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncScope;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use App\Library\TitleTags\Sync\TagSyncSnapshot;
use PHPUnit\Framework\TestCase;

/** The plan a snapshot gives, with no database: link matching, remote deletion, and filters. */
final class TagSyncPlannerTest extends TestCase
{
    private int $probes = 0;

    public function testAServarrLinkKeyedByNameAndAPlexLinkThatPushesAreNotJudgedDeleted(): void
    {
        $catalog = [['key' => '9', 'id' => '9', 'name' => 'other', 'titles' => 0]];
        $servarr = $this->plan('sonarr', self::settings(TagSyncMode::Review), $catalog, [
            self::link(1, 'pending-name', 5, 'bidirectional'),
            // The app deleted tag 3 and made "other" again under 9.
            self::link(2, '3', 6, 'bidirectional', 'other'),
        ]);
        $plexCatalog = [['key' => 'Other', 'id' => '900', 'name' => 'Other', 'titles' => 0]];
        $plex = $this->plan('plex', self::settings(TagSyncMode::Review), $plexCatalog, [
            self::link(3, 'Pending', 5, 'outbound'),
            self::link(4, 'Gone', 6, 'inbound'),
        ]);

        self::assertSame([2], self::deletedLinks($servarr));
        self::assertSame([4], self::deletedLinks($plex));
    }

    /**
     * A Servarr tag number that left the catalog may be a tag of another app at the same address,
     * so its link is held rather than taken as deleted. Only when the catalog shows the link's
     * own name under a new number did the app delete the tag and make it again, and the deletion
     * path moves the link to it.
     */
    public function testAServarrNumberThatLeftTheCatalogIsHeldUnlessItsNameCameBackUnderANewNumber(): void
    {
        $catalog = [['key' => '9', 'id' => '9', 'name' => 'kids', 'titles' => 0]];

        $plan = $this->plan('sonarr', self::settings(TagSyncMode::Review), $catalog, [
            self::link(1, '3', 5, remoteName: 'remux'),
            self::link(2, '4', 6, remoteName: 'KIDS'),
        ]);

        self::assertSame([2], self::deletedLinks($plan));
    }

    public function testAServarrLinkMatchesItsTagByIdOrByNameAndAPlexLinkByNameOrId(): void
    {
        $servarr = $this->plan('sonarr', self::settings(TagSyncMode::Review), [
            ['key' => '7', 'id' => '7', 'name' => 'kids', 'titles' => 1],
            ['key' => '8', 'id' => '8', 'name' => 'anime', 'titles' => 1],
        ], [self::link(1, '7', 5, remoteName: 'kids'), self::link(2, 'ANIME', 6, remoteName: 'anime')]);
        $plex = $this->plan('plex', self::settings(TagSyncMode::Review), [
            ['key' => 'Kids', 'id' => '900', 'name' => 'Kids', 'titles' => 1],
            ['key' => 'Anime', 'id' => '901', 'name' => 'Anime', 'titles' => 1],
        ], [self::link(1, 'kids', 5, remoteName: 'Kids'), self::link(2, '901', 6, remoteName: 'Anime')]);

        self::assertSame([], $servarr->rows);
        self::assertSame([], $plex->rows);
    }

    /**
     * A Plex link keyed by a label's number holds that label, and a label named by the same
     * digits, which an earlier send made, counts as the link's label too. Neither is a new label,
     * so automatic mode makes no second tag of it, and the link keeps the name it has, because a
     * second tag on the label would take every send of the first as an addition made in Plex.
     */
    public function testAPlexLinkKeyedByALabelNumberHoldsThatLabelAndALabelNamedByTheNumber(): void
    {
        $plan = $this->plan('plex', self::settings(TagSyncMode::Automatic), [
            ['key' => 'Lab Number', 'id' => '35614', 'name' => 'Lab Number', 'titles' => 4],
            ['key' => '35614', 'id' => '35615', 'name' => '35614', 'titles' => 2],
        ], [self::link(1, '35614', 5, 'bidirectional', 'Lab Number')]);

        self::assertSame([], $plan->rows);
    }

    public function testAPlexNameListedUnderTwoIdsIsOneRemoteTag(): void
    {
        // The live Plex Main lists "Newly Added Kids Shows" as labels 1460577 and 2816303.
        $plan = $this->plan('plex', self::settings(TagSyncMode::Automatic), [
            ['key' => 'Newly Added Kids Shows', 'id' => '1460577', 'name' => 'Newly Added Kids Shows', 'titles' => 1],
            ['key' => 'newly added kids shows', 'id' => '2816303', 'name' => 'newly added kids shows', 'titles' => 1],
        ], []);

        self::assertCount(1, $plan->rows);
        self::assertSame('Newly Added Kids Shows', $plan->rows[0]->remoteKey);

        $linked = $this->plan('plex', self::settings(TagSyncMode::Automatic), [
            ['key' => 'Newly Added Kids Shows', 'id' => '1460577', 'name' => 'Newly Added Kids Shows', 'titles' => 1],
            ['key' => 'newly added kids shows', 'id' => '2816303', 'name' => 'newly added kids shows', 'titles' => 1],
        ], [self::link(1, '2816303', 5, remoteName: 'Newly Added Kids Shows')]);
        self::assertSame([], $linked->rows, 'a link by either id holds the one remote tag');
    }

    public function testTwoGoneLinksOfOneTagDoNotHoldEachOther(): void
    {
        $catalog = [['key' => '9', 'id' => '9', 'name' => 'other', 'titles' => 0]];
        // Each gone number's name came back under 9, so each takes the deletion path.
        $links = [self::link(1, '3', 5, remoteName: 'other'), self::link(2, '4', 5, remoteName: 'other'), self::link(3, '6', 7, remoteName: 'other')];

        $plan = $this->plan('sonarr', self::settings(TagSyncMode::Review), $catalog, $links, [5 => [1, 2], 7 => [3, 40]]);

        self::assertSame(
            [TagRemoteDeleteOutcome::Archive, TagRemoteDeleteOutcome::Archive, TagRemoteDeleteOutcome::HeldByLink],
            array_map(static fn($row) => $row->deleteOutcome, $plan->rowsOf(TagSyncRowKind::RemoteDeleted)),
        );
    }

    public function testDeleteAsksWhetherTheTagIsUsedAndOnlyDeleteAsks(): void
    {
        $catalog = [['key' => '9', 'id' => '9', 'name' => 'other', 'titles' => 0]];
        $links = [self::link(1, '3', 5, remoteName: 'other'), self::link(2, '4', 6, remoteName: 'other', archived: true)];

        $archive = $this->plan('sonarr', self::settings(TagSyncMode::Review), $catalog, $links);
        self::assertSame(0, $this->probes);
        self::assertSame(TagRemoteDeleteOutcome::Keep, $archive->rowsOf(TagSyncRowKind::RemoteDeleted)[1]->deleteOutcome, 'an archived tag stays as it is');

        $delete = $this->plan('sonarr', self::settings(TagSyncMode::Review, remoteDelete: TagRemoteDeleteAction::Delete), $catalog, $links);
        self::assertSame(1, $this->probes);
        self::assertSame(TagRemoteDeleteOutcome::Delete, $delete->rowsOf(TagSyncRowKind::RemoteDeleted)[0]->deleteOutcome);
    }

    public function testAFailedUsageProbeFailsThePlan(): void
    {
        $planner = new TagSyncPlanner(new TagNameResolver(new TagNameSmartCaseConverter()), new TagAppearancePicker());

        $plan = $planner->plan(
            self::connection('sonarr'),
            self::settings(TagSyncMode::Review, remoteDelete: TagRemoteDeleteAction::Delete),
            TagSyncSnapshot::of([['key' => '9', 'id' => '9', 'name' => 'x', 'titles' => 0]], [self::link(1, '3', 5, remoteName: 'x')], [], [], new TagNameIndex([], [])),
            self::noGroups(),
            static fn(int $tagId, array $ids): Result => Result::databaseFailure('locked'),
        );

        self::assertTrue($plan->isFailure());
    }

    public function testAllExceptSkipsTheFirstMatchAndNamesItsNumber(): void
    {
        $filters = TagFilterSet::fromArray([
            ['field' => 'titles', 'operator' => 'less_than', 'value' => 2],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'group'],
        ]);
        self::assertTrue($filters->isSuccess());
        $catalog = [
            ['key' => '1', 'id' => '1', 'name' => 'rare', 'titles' => 1],
            ['key' => '2', 'id' => '2', 'name' => 'x-group', 'titles' => 9],
            ['key' => '3', 'id' => '3', 'name' => 'kept', 'titles' => 9],
        ];

        $plan = $this->plan('sonarr', self::settings(TagSyncMode::Automatic, TagSyncScope::Except, $filters->getValue()), $catalog, []);

        self::assertSame(
            ['filter:1', 'filter:2', 'import'],
            array_map(static fn($row) => $row->skipReason !== null ? $row->skipReason->value . ':' . $row->filterNumber : $row->kind->value, $plan->rows),
        );
    }

    public function testOffPlansNothingNew(): void
    {
        $plan = $this->plan('sonarr', self::settings(TagSyncMode::Off), [['key' => '1', 'id' => '1', 'name' => 'kids', 'titles' => 1]], []);

        self::assertSame([], $plan->rows);
        self::assertTrue($plan->catalogIndexed);
    }

    public function testNewTagsCanFollowMatchedGroupAppearance(): void
    {
        $defaults = self::settings(TagSyncMode::Automatic);
        $settings = $defaults->withSettings(
            $defaults->mode,
            $defaults->direction,
            $defaults->schedule,
            $defaults->intervalMinutes,
            $defaults->scope,
            $defaults->filters,
            $defaults->cleanSeparators,
            $defaults->smartCase,
            $defaults->keepShortUpper,
            false,
            false,
            $defaults->linkSameNames,
            $defaults->remoteDelete,
            groupColors: true,
            groupIcons: true,
        );
        $group = new TagGroup(
            4,
            'Anime',
            'anime',
            'style-green',
            0,
            '[{"field":"name","operator":"contains","value":"anime"}]',
            '',
            '',
            'fa-star',
        );
        $groups = TagGroupJoinMatcher::fromGroups([$group]);
        self::assertTrue($groups->isSuccess(), $groups->getMessage());
        $planner = new TagSyncPlanner(new TagNameResolver(new TagNameSmartCaseConverter()), new TagAppearancePicker());

        $planned = $planner->plan(
            self::connection('sonarr'),
            $settings,
            TagSyncSnapshot::of([
                ['key' => '1', 'id' => '1', 'name' => 'anime', 'titles' => 4],
                ['key' => '2', 'id' => '2', 'name' => 'other', 'titles' => 1],
            ], [], [], [], new TagNameIndex([], [])),
            $groups->getValue(),
            static fn(int $tagId, array $ids): Result => Result::successWithBool(false),
        );
        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        [$matched, $ungrouped] = $planned->getValue()->rows;
        self::assertSame(
            [4, 'style-green', 'fa-star', true, true],
            [$matched->groupId, $matched->color, $matched->icon, $matched->followGroupColor, $matched->followGroupIcon],
        );
        self::assertSame(
            [null, null, null, true, true],
            [$ungrouped->groupId, $ungrouped->color, $ungrouped->icon, $ungrouped->followGroupColor, $ungrouped->followGroupIcon],
        );
    }

    public function testSpecificAppearanceIsUsedForEveryNewTagInThePlan(): void
    {
        $settings = self::settings(TagSyncMode::Automatic, color: '#12ab34', icon: 'fa-star');
        $plan = $this->plan('sonarr', $settings, [
            ['key' => '1', 'id' => '1', 'name' => 'kids', 'titles' => 1],
            ['key' => '2', 'id' => '2', 'name' => 'anime', 'titles' => 2],
        ], []);
        self::assertCount(2, $plan->rows);
        foreach ($plan->rows as $row) {
            self::assertSame('#12ab34', $row->color);
            self::assertSame('fa-star', $row->icon);
            self::assertFalse($row->followGroupColor);
            self::assertFalse($row->followGroupIcon);
        }
    }

    public function testAnUnlinkedSkipBeatsAFilter(): void
    {
        $plan = $this->plan(
            'sonarr',
            self::settings(TagSyncMode::Automatic),
            [['key' => '1', 'id' => '1', 'name' => 'kids', 'titles' => 1]],
            [],
            skips: ['1' => 'unlinked'],
        );

        self::assertSame(TagSyncSkipReason::Unlinked, $plan->rows[0]->skipReason);
    }

    /**
     * A Servarr id wins when the alternate identity points at another catalog row. A Plex key of
     * digits names the label it numbers, as the sends do, and the label named by those digits is
     * the link's label too, so neither is listed as new.
     */
    public function testConflictingCatalogIdentitiesChooseTheAppsPrimaryKey(): void
    {
        $catalog = [
            ['key' => '7', 'id' => '7', 'name' => 'kids', 'titles' => 2],
            ['key' => '8', 'id' => '8', 'name' => '7', 'titles' => 3],
        ];
        $servarr = $this->plan('sonarr', self::settings(TagSyncMode::Review), $catalog, [self::link(1, '7', 5, remoteName: 'old')]);
        $plex = $this->plan('plex', self::settings(TagSyncMode::Review), [
            ['key' => 'kids', 'id' => '7', 'name' => 'kids', 'titles' => 2],
            ['key' => '7', 'id' => '8', 'name' => '7', 'titles' => 3],
        ], [self::link(1, '7', 5, remoteName: 'old')]);

        self::assertSame([], $servarr->rowsOf(TagSyncRowKind::Rename));
        self::assertSame('8', $servarr->rowsOf(TagSyncRowKind::Review)[0]->remoteKey);
        self::assertSame('kids', $plex->rowsOf(TagSyncRowKind::Rename)[0]->remoteName);
        self::assertSame(2, $plex->rowsOf(TagSyncRowKind::Rename)[0]->titles);
        self::assertSame([], $plex->rowsOf(TagSyncRowKind::Review));
    }

    /** Proposed Servarr names use the first catalog match. */
    public function testRepeatedCatalogNameKeepsItsFirstMatch(): void
    {
        $plan = $this->plan('sonarr', self::settings(TagSyncMode::Review), [
            ['key' => '7', 'id' => '7', 'name' => 'kids', 'titles' => 2],
            ['key' => '8', 'id' => '8', 'name' => 'Kids', 'titles' => 3],
        ], [self::link(1, 'KIDS', 5, remoteName: 'kids')]);

        self::assertSame([], $plan->rowsOf(TagSyncRowKind::Rename));
        self::assertSame('8', $plan->rowsOf(TagSyncRowKind::Review)[0]->remoteKey);
    }

    /** Unicode catalog keys deduplicate without case and retain numeric list indexes. */
    public function testUnicodePlexCatalogKeysMatchLinksAndRememberedSkips(): void
    {
        $plan = $this->plan('plex', self::settings(TagSyncMode::Review), [
            ['key' => 'ÉTÉ', 'id' => '10', 'name' => 'ÉTÉ', 'titles' => 2],
            ['key' => 'été', 'id' => '11', 'name' => 'été', 'titles' => 3],
            ['key' => 'ÉCOLE', 'id' => '12', 'name' => 'ÉCOLE', 'titles' => 4],
        ], [self::link(1, 'Été', 5, remoteName: 'ÉTÉ')], skips: ['école' => 'skipped']);

        self::assertCount(1, $plan->rows);
        self::assertSame(TagSyncSkipReason::Skipped, $plan->rows[0]->skipReason);
        self::assertSame('ÉCOLE', $plan->rows[0]->remoteKey);
    }

    /** A preview's chosen tag cannot be reused by the next remote name through its local label. */
    public function testChosenLandingKeepsItsAppearanceAndReservesTheTag(): void
    {
        $choices = \App\Library\TitleTags\Sync\TagSyncChoices::fromArray([['key' => '1', 'link' => 5]]);
        self::assertTrue($choices->isSuccess(), $choices->getMessage());
        $planner = new TagSyncPlanner(new TagNameResolver(new TagNameSmartCaseConverter()), new TagAppearancePicker());
        $settings = self::settings(TagSyncMode::Automatic);
        $planned = $planner->plan(
            self::connection('sonarr'),
            $settings,
            TagSyncSnapshot::of([
                ['key' => '1', 'id' => '1', 'name' => 'other', 'titles' => 2],
                ['key' => '2', 'id' => '2', 'name' => 'Kids', 'titles' => 3],
            ], [], [], [], new TagNameIndex([
                ['id' => 5, 'label' => 'Kids', 'label_normalized' => 'kids', 'is_archived' => 0, 'archive_kind' => null],
            ], [])),
            self::noGroups(),
            static fn(int $tagId, array $ids): Result => Result::successWithBool(false),
            $choices->getValue(),
        );
        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        $rows = $planned->getValue()->rows;
        self::assertSame(5, $rows[0]->tagId);
        self::assertNull($rows[0]->color);
        self::assertNull($rows[0]->icon);
        self::assertNull($rows[0]->groupId);
        self::assertNull($rows[1]->tagId);
        self::assertSame('Kids (Main)', $rows[1]->tagLabel);
    }

    /**
     * @param list<array{key: string, id: string, name: string, titles: int}> $catalog
     * @param list<array{id: int, remote_key: string, remote_name: string, tag_id: int, direction: string, label: string, archived: bool}> $links
     * @param array<int, list<int>> $linkIdsByTag
     * @param array<array-key, string> $skips
     */
    private function plan(
        string $type,
        TagSyncSettings $settings,
        array $catalog,
        array $links,
        array $linkIdsByTag = [],
        array $skips = [],
    ): TagSyncPlan {
        if ($linkIdsByTag === []) {
            foreach ($links as $link) {
                $linkIdsByTag[$link['tag_id']][] = $link['id'];
            }
        }
        $planner = new TagSyncPlanner(new TagNameResolver(new TagNameSmartCaseConverter()), new TagAppearancePicker());
        $plan = $planner->plan(
            self::connection($type),
            $settings,
            TagSyncSnapshot::of($catalog, $links, $skips, $linkIdsByTag, new TagNameIndex([], [])),
            self::noGroups(),
            function (int $tagId, array $ids): Result {
                $this->probes++;

                return Result::successWithBool(false);
            },
        );
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    /** @return list<int> */
    private static function deletedLinks(TagSyncPlan $plan): array
    {
        return array_map(static fn($row): int => (int) $row->mappingId, $plan->rowsOf(TagSyncRowKind::RemoteDeleted));
    }

    /** @return array{id: int, remote_key: string, remote_name: string, tag_id: int, direction: string, label: string, archived: bool} */
    private static function link(int $id, string $key, int $tagId, string $direction = 'inbound', string $remoteName = '', bool $archived = false): array
    {
        return [
            'id' => $id,
            'remote_key' => $key,
            'remote_name' => $remoteName !== '' ? $remoteName : $key,
            'tag_id' => $tagId,
            'direction' => $direction,
            'label' => 'Tag ' . $tagId,
            'archived' => $archived,
        ];
    }

    private static function connection(string $type): TagSyncConnection
    {
        return TagSyncConnection::fromRow(['id' => 1, 'name' => 'Main', 'type' => $type], TagSyncSettings::defaults(1));
    }

    private static function settings(
        TagSyncMode $mode,
        TagSyncScope $scope = TagSyncScope::All,
        ?TagFilterSet $filters = null,
        TagRemoteDeleteAction $remoteDelete = TagRemoteDeleteAction::Archive,
        ?string $color = null,
        ?string $icon = null,
    ): TagSyncSettings {
        $defaults = TagSyncSettings::defaults(1);

        return $defaults->withSettings(
            $mode,
            $defaults->direction,
            $defaults->schedule,
            $defaults->intervalMinutes,
            $scope,
            $filters ?? TagFilterSet::empty(),
            false,
            false,
            true,
            false,
            false,
            true,
            $remoteDelete,
            color: $color,
            icon: $icon,
        );
    }

    private static function noGroups(): TagGroupJoinMatcher
    {
        $matcher = TagGroupJoinMatcher::fromGroups([]);
        self::assertTrue($matcher->isSuccess());

        return $matcher->getValue();
    }
}
