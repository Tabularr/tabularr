<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterMembership;
use App\Web\Query\MediaTableIndexHints;
use App\Web\Query\MediaTableWhereBuilder;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\TestCase;

/**
 * {@see FilterMembership} seeks its rows until it is broad enough that walking the sort index
 * wins, and the index hints follow it.
 */
final class FilterMembershipTest extends TestCase
{
    public function testAMembershipSeeksUntilItsCountPassesTheLimit(): void
    {
        $membership = new FilterMembership(AdditionalFiles::WholeTitle, 'tbr_additional_files_groups', 'tbr_additional_files_items');

        self::assertTrue($membership->seeksItsRows(), 'An unknown size seeks.');
        self::assertTrue($membership->withShownRows(SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS)->seeksItsRows());
        self::assertFalse($membership->withShownRows(SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1)->seeksItsRows());
    }

    public function testWithShownRowsKeepsEveryOtherField(): void
    {
        $membership = new FilterMembership(AdditionalFiles::WholeTitle, 'groups', 'items', false);

        self::assertEquals(new FilterMembership(AdditionalFiles::WholeTitle, 'groups', 'items', false, 7), $membership->withShownRows(7));
    }

    public function testTheFlatSortHintStepsAsideForASeekAndReturnsForAWalk(): void
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->sort = 'filename';
        $state->perPage = 50;
        self::assertSame(' INDEXED BY idx_media_files_sort_filename', MediaTableIndexHints::buildIndexHint($state));

        $state->filterMembership = new FilterMembership(AdditionalFiles::WholeFolder, 'tbr_additional_files_groups');
        self::assertSame('', MediaTableIndexHints::buildIndexHint($state));

        $state->filterMembership = $state->filterMembership->withShownRows(SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);
        self::assertSame(' INDEXED BY idx_media_files_sort_filename', MediaTableIndexHints::buildIndexHint($state));
    }

    public function testTheScopeSeekStepsAsideForASeekingMembership(): void
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->activeLibraryIds = [2];
        self::assertSame('idx_media_files_library_live', MediaTableIndexHints::scopeSeekIndex($state, ''));

        $state->filterMembership = new FilterMembership(AdditionalFiles::WholeTitle, 'tbr_additional_files_groups');
        self::assertNull(MediaTableIndexHints::scopeSeekIndex($state, ''));

        $state->filterMembership = $state->filterMembership->withShownRows(SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);
        self::assertSame('idx_media_files_library_live', MediaTableIndexHints::scopeSeekIndex($state, ''));
    }

    /**
     * Whole title tests its items with the same `mf.media_item_id IN (` a title filter's
     * semi-join compiles to, and the membership's size still decides the hint.
     */
    public function testAWholeTitleMembershipWalksThroughItsItemSemiJoin(): void
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->sort = 'filename';
        $state->perPage = 50;
        $membership = new FilterMembership(AdditionalFiles::WholeTitle, 'tbr_additional_files_groups_1', 'tbr_additional_files_items_1', false);
        $where = (new MediaTableWhereBuilder())->membershipCondition($membership, MediaQueryState::forFilterRules([]), new SqlPlaceholderAllocator())->sql;
        self::assertStringContainsString(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $where);

        $state->filterMembership = $membership;
        self::assertSame('', MediaTableIndexHints::buildIndexHint($state, $where));
        $state->filterMembership = $membership->withShownRows(SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);
        self::assertSame(' INDEXED BY idx_media_files_sort_filename', MediaTableIndexHints::buildIndexHint($state, $where));

        $state->activeLibraryIds = [2];
        self::assertSame('idx_media_files_library_live', MediaTableIndexHints::scopeSeekIndex($state, $where));
        $state->filterMembership = $membership;
        self::assertNull(MediaTableIndexHints::scopeSeekIndex($state, $where));
    }
}
