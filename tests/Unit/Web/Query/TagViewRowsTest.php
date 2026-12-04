<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Library\TitleTags\Sync\TagFilter;
use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use App\Web\Query\TagViewDefinitionRow;
use App\Web\Query\TagViewLink;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;
use App\Web\Query\TagViewTagRow;
use PHPUnit\Framework\TestCase;

/** Keeps each view row's database and preview fields typed. */
final class TagViewRowsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testLocalRowKeepsGroupArchiveAndLinkData(): void
    {
        $link = TagViewLink::fromRow([
            'id' => '4', 'connection_id' => '2', 'connection_name' => 'Plex',
            'connection_type' => 'plex', 'remote_key' => 'Netflix', 'remote_name' => 'NETFLIX',
            'direction' => 'inbound', 'title_count' => '1743',
        ]);
        $row = TagViewTagRow::fromRow([
            'id' => '7', 'tag_key' => 'netflix', 'label' => 'Netflix', 'label_normalized' => 'netflix',
            'description' => '', 'is_archived' => '1', 'group_id' => '3',
            'archive_kind' => 'remote_deleted', 'archive_connection_id' => '2',
            'archived_at' => '2026-09-22 00:00:00', 'sort_order' => '0',
            'created_at' => '2026-09-20 00:00:00', 'updated_at' => '2026-09-22 00:00:00',
            'group_name' => 'Streaming services', 'archive_connection_name' => 'Plex', 'archive_connection_type' => 'plex',
            'title_count' => '1743', 'manual_assignment_count' => '0', 'rule_assignment_count' => '0',
        ], [$link]);
        self::assertSame(3, $row->tag->groupId);
        self::assertSame('remote_deleted', $row->tag->archiveKind);
        self::assertSame('Plex', $row->archiveConnectionName);
        self::assertSame('plex', $row->archiveConnectionType);
        self::assertSame('Streaming services', $row->groupName);
        self::assertSame(1743, $row->links[0]->titleCount);
        self::assertSame('NETFLIX', $row->links[0]->remoteName);
        self::assertSame(1743, $row->titleCount);
    }

    public function testRemoteRowKeepsThePreviewSkipReasonAndFilter(): void
    {
        $filter = TagFilter::fromArray(['field' => 'name', 'operator' => 'starts_with', 'value' => '-'])->getValue();
        $plan = TagSyncPlanRow::skip('7', '-rawr', 188, TagSyncSkipReason::Filter, 1, $filter);
        $row = TagViewRemoteRow::fromPlan(2, 'Radarr', 'radarr', $plan, 'skipped');
        self::assertSame('filter', $row->skipReason);
        self::assertSame(1, $row->filterNumber);
        self::assertSame($filter->toArray(), $row->filter);
        self::assertSame(188, $row->titleCount);
        self::assertSame(2, $row->connectionId);

        $page = new TagViewPage([$row], 3, 1, 25);
        self::assertSame(3, $page->total);
        self::assertSame($row, $page->rows[0]);
    }

    public function testALandingRowCarriesItsResolutionAndTheAppearanceOfItsTag(): void
    {
        $former = TagSyncPlanRow::landing(
            TagSyncRowKind::Review,
            '3',
            'waiting_for_subs',
            12,
            TagNameResolution::formerLink(5, 'Waiting For Subs', 'Sonarr Main', true),
            'style-red',
            'fa-solid fa-star',
            null,
            null,
            null,
        );
        $row = TagViewRemoteRow::fromPlan(1, 'Sonarr Main', 'sonarr', $former, 'review', null, 'style-teal', 'fa-solid fa-clock');
        // An existing tag shows its own color and icon, not the random ones planned for a new tag.
        self::assertSame(['former_link', 'Sonarr Main', true, 'style-teal', 'fa-solid fa-clock'], [
            $row->resolution, $row->resolutionConnectionName, $row->restoresTag, $row->tagColor, $row->tagIcon,
        ]);

        $created = TagSyncPlanRow::landing(
            TagSyncRowKind::Review,
            '4',
            'kids',
            3,
            TagNameResolution::created('Kids (Sonarr Main)', true, 9),
            'style-red',
            null,
            null,
            null,
            null,
        );
        $row = TagViewRemoteRow::fromPlan(1, 'Sonarr Main', 'sonarr', $created, 'review', null, 'style-teal', 'fa-solid fa-clock');
        self::assertSame(['created', true, 'style-red', null], [$row->resolution, $row->nameTaken, $row->tagColor, $row->tagIcon]);
    }

    public function testASkippedRowNamesTheActionThatBringsItIn(): void
    {
        $actions = [];
        foreach (TagSyncSkipReason::cases() as $reason) {
            $plan = TagSyncPlanRow::skip('7', 'kids', 1, $reason);
            $actions[$reason->value] = TagViewRemoteRow::fromPlan(1, 'Sonarr', 'sonarr', $plan, 'skipped', '2026-09-20 10:00:00')->skipAction();
        }

        self::assertSame([
            'unlinked' => 'restore',
            'skipped' => 'restore',
            'filter' => 'import',
            'no_filter_match' => 'import',
            'filter_failed' => 'import',
            'archived_here' => null,
            'invalid_name' => null,
        ], $actions);
    }

    public function testAFailedConnectionRowCarriesItsReasonAlone(): void
    {
        $row = TagViewRemoteRow::failed(4, 'Plex Main', 'plex', 'Plex did not answer.');

        self::assertSame(['error', 'Plex Main', 'Plex did not answer.', null], [$row->state, $row->connectionName, $row->error, $row->skipAction()]);
        self::assertSame(3, (new TagViewPage([], 51, 1, 25))->pageCount());
        self::assertSame(1, (new TagViewPage([], 0, 1, 25))->pageCount());
    }

    public function testDefinitionRowCastsTheRuleFields(): void
    {
        $row = self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => '4', 'kind' => 'rule', 'name' => '4K HDR', 'enabled' => '1',
            'config_json' => '{}', 'stats_json' => '{}', 'updated_at' => '2026-09-27 00:00:00',
        ]));
        self::assertSame(4, $row->id);
        self::assertTrue($row->enabled);
        self::assertSame('4K HDR', $row->name);
        self::assertNotNull($row->rule);
        self::assertSame('', $row->policyType);
        self::assertSame([], $row->tags);
    }

    public function testDefinitionRowCastsThePolicyFieldsAndItsTags(): void
    {
        $row = self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => '5', 'kind' => 'policy', 'name' => 'Guard', 'enabled' => '0',
            'config_json' => '{"policy_type":"require_dry_run"}', 'stats_json' => '', 'updated_at' => '',
        ], [[
            'id' => '9', 'tag_key' => 'keep', 'label' => 'Keep', 'label_normalized' => 'keep',
            'is_archived' => '0', 'sort_order' => '0', 'created_at' => '', 'updated_at' => '',
        ]]));

        self::assertNull($row->rule);
        self::assertSame('require_dry_run', $row->policyType);
        self::assertSame([9], $row->tagIds());
        self::assertSame('Keep', $row->tags[0]->label);
    }
}
