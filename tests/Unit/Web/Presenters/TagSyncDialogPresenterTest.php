<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\TitleTags\Sync\TagFilter;
use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSyncChoices;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use App\Web\Presenters\TagSyncDialogPresenter;
use PHPUnit\Framework\TestCase;

/**
 * The sync dialogs' summary, name preview and preview rows, from a plan built by hand.
 *
 * @phpstan-import-type PreviewRow from TagSyncDialogPresenter
 */
final class TagSyncDialogPresenterTest extends TestCase
{
    private TagSyncDialogPresenter $presenter;

    protected function setUp(): void
    {
        $this->presenter = new TagSyncDialogPresenter(new TagNameSmartCaseConverter());
    }

    public function testNewHiddenTagsAreMarkedInTheSyncPreview(): void
    {
        $row = TagSyncPlanRow::landing(
            TagSyncRowKind::Import,
            '1',
            'operational',
            2,
            TagNameResolution::created('Operational', false, null),
            null,
            null,
            null,
            null,
            null,
            showInMediaPanel: false,
        );
        $rows = $this->presenter->rows(self::plan(TagSyncMode::Automatic, [$row]), TagSyncChoices::none(), [], 'all', '');

        self::assertContains('Hidden in panel', array_column($rows[0]['pills'], 'text'));
    }

    public function testTheSummarySaysWhatImportsAndWhyTheRestIsSkipped(): void
    {
        $plan = self::plan(TagSyncMode::Automatic);

        $first = $this->presenter->summary($plan, 7, 0);
        $later = $this->presenter->summary($plan, 20, 13);

        self::assertSame('Imports 4 of 7 tags.', $first['lead']);
        self::assertSame('Imports 4 new tags, and 13 of 20 tags are linked already.', $later['lead']);
        self::assertSame('1 matches a filter, 1 was unlinked by you, and 1 is archived here.', $first['skipped']);
        self::assertSame(3, $first['skippedCount']);
    }

    /**
     * A link whose tag the app no longer has, or has not made yet, still syncs but is not one of
     * the app's tags, so the linked count says how many of the app's own tags are linked.
     */
    public function testTheLinkedCountLeavesOutLinksWhoseTagTheCatalogLacks(): void
    {
        $automatic = $this->presenter->summary(self::plan(TagSyncMode::Automatic), 2, 3, 1);
        $review = $this->presenter->summary(self::plan(TagSyncMode::Review), 7, 3, 0);
        $off = $this->presenter->summary(self::plan(TagSyncMode::Off, rows: []), 2, 3, 1);

        self::assertSame('Imports 4 new tags, and 1 of 2 tags is linked already.', $automatic['lead']);
        self::assertSame('Lists 4 of 7 tags for review.', $review['lead']);
        self::assertSame('Off imports nothing new, and the 3 tags linked keep syncing.', $off['lead']);
    }

    public function testTheSummaryOfReviewAndOffImportsNothing(): void
    {
        $review = $this->presenter->summary(self::plan(TagSyncMode::Review), 7, 0);
        $reviewLater = $this->presenter->summary(self::plan(TagSyncMode::Review), 8, 1);
        $off = $this->presenter->summary(self::plan(TagSyncMode::Off, rows: []), 46, 4);
        $offLinked = $this->presenter->summary(self::plan(TagSyncMode::Off, rows: []), 46, 0);

        self::assertSame('Lists 4 of 7 tags for review.', $review['lead']);
        self::assertSame('Lists 4 new tags for review, and 1 of 8 tags is linked already.', $reviewLater['lead']);
        self::assertSame('Off imports nothing new, and the 4 tags linked keep syncing.', $off['lead']);
        self::assertSame('Off imports nothing.', $offLinked['lead']);
    }

    public function testTheNamePreviewPicksNamesTheCleanupChanges(): void
    {
        $names = [
            ['name' => 'anime', 'titles' => 90],
            ['name' => 'dont-dl-x265', 'titles' => 40],
            ['name' => 'Kids', 'titles' => 30],
            ['name' => 'huntarr_missing', 'titles' => 2],
        ];
        $settings = TagSyncSettings::defaults(2)->withSettings(
            TagSyncMode::Automatic,
            TagSyncSettings::defaults(2)->direction,
            TagSyncSettings::defaults(2)->schedule,
            360,
            TagSyncSettings::defaults(2)->scope,
            TagSyncSettings::defaults(2)->filters,
            true,
            true,
            true,
            false,
            false,
            true,
            TagSyncSettings::defaults(2)->remoteDelete,
        );

        self::assertSame(
            [['name' => 'anime', 'label' => 'Anime'], ['name' => 'dont-dl-x265', 'label' => 'Dont DL x265'], ['name' => 'huntarr_missing', 'label' => 'Huntarr Missing']],
            $this->presenter->nameSamples($names, $settings),
        );
        self::assertSame(
            [['name' => 'anime', 'label' => 'anime']],
            $this->presenter->nameSamples($names, TagSyncSettings::defaults(2), 1),
            'with every switch off a name stays as the app spells it',
        );
    }

    public function testRowsOfferTheActionsTheirStateAllows(): void
    {
        $rows = $this->byName($this->presenter->rows(self::plan(TagSyncMode::Automatic), TagSyncChoices::none(), [9 => ['label' => 'Kids', 'color' => 'style-teal', 'icon' => null]], 'all', ''));

        self::assertSame(['rename', 'link'], $rows['waiting-for-subs']['actions']);
        self::assertSame(3, $rows['waiting-for-subs']['linkTagId']);
        self::assertSame(['New', 'Name taken'], array_column($rows['waiting-for-subs']['pills'], 'text'));
        self::assertSame(['rename'], $rows['cutoff-met']['actions']);
        self::assertSame('Joins Release Groups', $rows['cutoff-met']['note']);
        self::assertSame([], $rows['kids']['actions']);
        self::assertSame(['Linked in Sonarr A'], array_column($rows['kids']['pills'], 'text'));
        self::assertSame('style-teal', $rows['kids']['tag']['color'] ?? null, 'a tag here shows its own color');
        self::assertSame(['import'], $rows['-mark']['actions']);
        self::assertSame('Skipped by filter 1', $rows['-mark']['note']);
        self::assertSame(['field' => 'name', 'operator' => 'starts_with', 'value' => '-'], $rows['-mark']['noteFilter']);
        self::assertNull($rows['gone']['noteFilter']);
        self::assertSame(['import'], $rows['gone']['actions']);
        self::assertSame('Unlinked by you', $rows['gone']['note']);
        self::assertSame('Kids is archived here', $rows['old']['note']);
        self::assertSame('Joins Release Groups', $rows['cutoff-met']['note']);
        self::assertSame(['Deleted in Sonarr'], array_column($rows['dropped']['pills'], 'text'));
        self::assertSame('The tag is archived.', $rows['dropped']['note']);
        self::assertSame('Was old-name', $rows['new-name']['note']);
    }

    public function testNamePreviewShowsSmartCaseBrandsAndReleaseAbbreviations(): void
    {
        $defaults = TagSyncSettings::defaults(2);
        $settings = $defaults->withSettings(
            $defaults->mode,
            $defaults->direction,
            $defaults->schedule,
            $defaults->intervalMinutes,
            $defaults->scope,
            $defaults->filters,
            true,
            true,
            false,
            false,
            false,
            true,
            $defaults->remoteDelete,
        );
        self::assertSame(
            [['name' => 'iphone_youtube', 'label' => 'iPhone YouTube'],
                ['name' => 'hulu-dts-hmax-iqiyi-max-pcok', 'label' => 'HULU DTS HMAX IQIYI MAX PCOK'],
                ['name' => 'mcdonald’s_dvd', 'label' => 'McDonald’s DVD']],
            $this->presenter->nameSamples([
                ['name' => 'iphone_youtube', 'titles' => 10],
                ['name' => 'hulu-dts-hmax-iqiyi-max-pcok', 'titles' => 9],
                ['name' => 'mcdonald’s_dvd', 'titles' => 8],
            ], $settings),
        );
    }

    public function testAChoiceOffersUndoAndReviewCanRestoreAnUnlinkedTag(): void
    {
        $choices = TagSyncChoices::fromArray([['key' => '5', 'import' => '1'], ['key' => '1', 'label' => 'Cutoff']])->getValue();

        $automatic = $this->byName($this->presenter->rows(self::plan(TagSyncMode::Automatic), $choices, [], 'all', ''));
        $review = $this->presenter->rows(self::plan(TagSyncMode::Review), TagSyncChoices::none(), [], 'all', '');

        self::assertSame(['import', 'undo'], $automatic['-mark']['actions']);
        self::assertSame(['undo'], $automatic['cutoff-met']['actions']);
        self::assertSame('Cutoff', $automatic['cutoff-met']['chosenLabel']);
        $reviewByName = $this->byName($review);
        self::assertSame(['import'], $reviewByName['gone']['actions']);
        self::assertSame([], $reviewByName['kids']['actions']);
    }

    public function testRowsFollowTheListFilterAndTheSearchAndSortByTitles(): void
    {
        $plan = self::plan(TagSyncMode::Automatic);

        $new = array_column($this->presenter->rows($plan, TagSyncChoices::none(), [], 'new', ''), 'name');
        $skipped = array_column($this->presenter->rows($plan, TagSyncChoices::none(), [], 'skipped', ''), 'name');
        $search = array_column($this->presenter->rows($plan, TagSyncChoices::none(), [], 'all', 'WAIT'), 'name');

        self::assertSame(['cutoff-met', 'waiting-for-subs'], $new);
        self::assertSame(['-mark', 'gone', 'old'], $skipped);
        self::assertSame(['waiting-for-subs'], $search);
        self::assertSame(['all' => 9, 'new' => 2, 'linked' => 2, 'skipped' => 3, 'changed' => 2], $this->presenter->showCounts($plan));
    }

    public function testTheSameNameExampleIsTheFirstImportLinkedByName(): void
    {
        self::assertSame(['name' => 'kids', 'connection' => 'Sonarr A', 'tagId' => 9], $this->presenter->sameNameExample(self::plan(TagSyncMode::Automatic)));
        self::assertNull($this->presenter->sameNameExample(self::plan(TagSyncMode::Automatic, rows: [])));
    }

    public function testTheFormControlsEscapeWhatTheyCarry(): void
    {
        $toggle = TagSyncDialogPresenter::toggleHtml('random_icons', true, 'label-id');
        $post = TagSyncDialogPresenter::postBackAttributes('/api/x', '#layer', ['choices[ab][key]' => 'a"b']);

        self::assertStringContainsString('<input type="hidden" name="random_icons" value="0"><input type="checkbox" role="switch" name="random_icons" value="1" aria-labelledby="label-id" checked>', $toggle);
        self::assertStringContainsString('hx-vals="{&quot;choices[ab][key]&quot;:&quot;a\&quot;b&quot;}"', $post);
        self::assertStringContainsString('hx-target="#layer" hx-swap="innerHTML"', $post);
    }

    /**
     * @param list<PreviewRow> $rows
     * @return array<string, PreviewRow>
     */
    private function byName(array $rows): array
    {
        $byName = [];
        foreach ($rows as $row) {
            $byName[$row['name']] = $row;
        }

        return $byName;
    }

    /** @param list<TagSyncPlanRow>|null $rows */
    private static function plan(TagSyncMode $mode, ?array $rows = null): TagSyncPlan
    {
        $defaults = TagSyncSettings::defaults(2);
        $settings = $defaults->withSettings(
            $mode,
            $defaults->direction,
            $defaults->schedule,
            360,
            $defaults->scope,
            $defaults->filters,
            true,
            true,
            true,
            false,
            false,
            true,
            $defaults->remoteDelete,
        );
        $kind = $mode === TagSyncMode::Automatic ? TagSyncRowKind::Import : TagSyncRowKind::Review;
        $filter = TagFilter::fromArray(['field' => 'name', 'operator' => 'starts_with', 'value' => '-'])->getValue();
        $rows ??= [
            TagSyncPlanRow::landing($kind, '1', 'cutoff-met', 20, TagNameResolution::created('Cutoff Met', false, null), 'style-teal', null, 4, 'Release Groups', null),
            TagSyncPlanRow::landing($kind, '2', 'waiting-for-subs', 2, TagNameResolution::created('Waiting For Subs (Sonarr B)', true, 3), null, null, null, null, null),
            TagSyncPlanRow::landing($kind, '3', 'kids', 7, TagNameResolution::linkedName(9, 'Kids', 'Sonarr A', false), null, null, null, null, null),
            TagSyncPlanRow::landing($kind, '4', 'anime', 1, TagNameResolution::label(8, 'Anime', false), null, null, null, null, null),
            TagSyncPlanRow::skip('5', '-mark', 212, TagSyncSkipReason::Filter, 1, $filter),
            TagSyncPlanRow::skip('6', 'gone', 3, TagSyncSkipReason::Unlinked),
            TagSyncPlanRow::skip('7', 'old', 1, TagSyncSkipReason::ArchivedHere, tagId: 9, tagLabel: 'Kids'),
            TagSyncPlanRow::rename(20, '8', 'new-name', 4, 'old-name', 9, 'Kids'),
            TagSyncPlanRow::remoteDeleted(21, '9', 'dropped', 9, 'Kids', TagRemoteDeleteOutcome::Archive),
        ];

        return TagSyncPlan::of(
            TagSyncConnection::fromRow(['id' => 2, 'name' => 'Sonarr B', 'type' => 'sonarr'], $settings),
            $settings,
            true,
            $mode === TagSyncMode::Off ? [] : $rows,
        );
    }

    public function testEverySkipReasonKeepsItsNoteActionsAndPluralSummary(): void
    {
        $cases = [
            'filter' => ['Skipped by filter 2', '1 matches a filter.', '2 match a filter.', ['import']],
            'no_filter_match' => ['Matches no filter', '1 matches no filter.', '2 match no filter.', ['import']],
            'filter_failed' => ['Filter 2 could not be checked', '1 could not be checked by a filter.', '2 could not be checked by a filter.', ['import']],
            'unlinked' => ['Unlinked by you', '1 was unlinked by you.', '2 were unlinked by you.', ['import']],
            'skipped' => ['Skipped in review', '1 was skipped in review.', '2 were skipped in review.', []],
            'archived_here' => ['Old is archived here', '1 is archived here.', '2 are archived here.', []],
            'invalid_name' => ['The name makes no tag label', '1 makes no tag name.', '2 make no tag name.', []],
        ];
        foreach (TagSyncSkipReason::cases() as $reason) {
            [$note, $single, $plural, $actions] = $cases[$reason->value];
            $row = TagSyncPlanRow::skip('k', 'remote', 1, $reason, 2, tagLabel: 'Old');
            $plan = self::plan(TagSyncMode::Automatic, [$row]);
            $view = $this->presenter->rows($plan, TagSyncChoices::none(), [], 'all', '')[0];
            self::assertSame($note, $view['note']);
            self::assertSame($actions, $view['actions']);
            self::assertNull($view['tag']);
            self::assertSame($single, $this->presenter->summary($plan, 1, 0)['skipped']);
            self::assertSame($plural, $this->presenter->summary(self::plan(TagSyncMode::Automatic, [$row, $row]), 2, 0)['skipped']);
            self::assertSame($reason === TagSyncSkipReason::Unlinked ? ['import'] : [], $this->presenter->rows(self::plan(TagSyncMode::Review, [$row]), TagSyncChoices::none(), [], 'all', '')[0]['actions']);
        }
    }

    public function testSingularCountsUseTagsAndPlexLabels(): void
    {
        foreach ([TagSyncMode::Automatic, TagSyncMode::Review] as $mode) {
            $kind = $mode === TagSyncMode::Automatic ? TagSyncRowKind::Import : TagSyncRowKind::Review;
            $row = TagSyncPlanRow::landing($kind, 'k', 'new', 1, TagNameResolution::created('New', false, null), null, null, null, null, null);
            $plan = self::plan($mode, [$row]);
            $lead = $mode === TagSyncMode::Automatic ? 'Imports 1 new tag, and 1 of 2 tags is linked already.' : 'Lists 1 new tag for review, and 1 of 2 tags is linked already.';
            self::assertSame($lead, $this->presenter->summary($plan, 2, 1)['lead']);
            $plex = TagSyncPlan::of(TagSyncConnection::fromRow(['id' => 2, 'type' => 'plex'], $plan->settings), $plan->settings, true, [$row]);
            self::assertSame($mode === TagSyncMode::Automatic ? 'Imports 1 of 1 label.' : 'Lists 1 of 1 label for review.', $this->presenter->summary($plex, 1, 0)['lead']);
        }
    }

    public function testLandingPillsAndChosenValuesKeepTheirCompleteShapes(): void
    {
        $rows = [
            TagSyncPlanRow::landing(TagSyncRowKind::Review, 'new', 'remote', 2, TagNameResolution::created('Fresh', false, null), 'style-red', 'fa-tag', null, null, 'Group failed'),
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'old', 'earlier', 1, TagNameResolution::formerLink(7, 'Earlier', 'Radarr', true), null, null, null, null, null),
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'chosen', 'linked', 1, TagNameResolution::chosen(8, 'Chosen', false), null, null, null, null, null),
        ];
        $choiceResult = TagSyncChoices::fromArray([['key' => 'new', 'label' => 'Renamed', 'import' => '1'], ['key' => 'old', 'link' => '7']]);
        self::assertTrue($choiceResult->isSuccess());
        $choices = $choiceResult->getValue();
        $view = $this->byName($this->presenter->rows(self::plan(TagSyncMode::Automatic, $rows), $choices, [], 'all', ''));
        self::assertSame(['label' => 'Fresh', 'color' => 'style-red', 'icon' => 'fa-tag'], $view['remote']['tag']);
        self::assertSame(['For review', 'Renamed by you', 'Imported by you'], array_column($view['remote']['pills'], 'text'));
        self::assertSame('No group: Group failed', $view['remote']['note']);
        self::assertSame('new', $view['remote']['key']);
        self::assertSame(TagSyncChoices::formKey('new'), $view['remote']['formKey']);
        self::assertTrue($view['remote']['chosenImport']);
        self::assertSame('Renamed', $view['remote']['chosenLabel']);
        self::assertSame(7, $view['earlier']['chosenLink']);
        self::assertSame(['Earlier tag of Radarr', 'Restored'], array_column($view['earlier']['pills'], 'text'));
        self::assertSame(['label' => 'Earlier', 'color' => null, 'icon' => null], $view['earlier']['tag']);
        self::assertSame(['Linked by you'], array_column($view['linked']['pills'], 'text'));
        self::assertNull($this->presenter->sameNameExample(self::plan(TagSyncMode::Automatic, [TagSyncPlanRow::skip('x', 'skip', 0, TagSyncSkipReason::Skipped)])));
    }

    public function testSearchMatchesUnicodeLabelsAndSortingBreaksTiesByName(): void
    {
        $rows = [
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'z', 'zebra', 1, TagNameResolution::label(4, 'Été', false), null, null, null, null, null),
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'a', 'Alpha', 1, TagNameResolution::created('Alpha', false, null), null, null, null, null, null),
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'e', 'ÉTÉ', 2, TagNameResolution::created('Season', false, null), null, null, null, null, null),
        ];
        $plan = self::plan(TagSyncMode::Automatic, $rows);
        self::assertSame(['ÉTÉ', 'Alpha', 'zebra'], array_column($this->presenter->rows($plan, TagSyncChoices::none(), [], 'all', ''), 'name'));
        self::assertSame(['ÉTÉ', 'zebra'], array_column($this->presenter->rows($plan, TagSyncChoices::none(), [], 'all', ' ÉTÉ '), 'name'));
        self::assertSame('hx-post="/api/x?a=&quot;b&quot;" hx-vals="[]" hx-target="#a&amp;b" hx-swap="innerHTML"', TagSyncDialogPresenter::postBackAttributes('/api/x?a="b"', '#a&b', []));
    }

    public function testEveryRemoteDeletionOutcomeKeepsItsExplanation(): void
    {
        $notes = ['archive' => 'The tag is archived.', 'keep' => 'The tag stays.', 'delete' => 'The tag is deleted.', 'held_by_link' => 'Another link keeps the tag.', 'archive_instead_of_delete' => 'The tag is archived, because something else still uses it.'];
        foreach (TagRemoteDeleteOutcome::cases() as $outcome) {
            $row = TagSyncPlanRow::remoteDeleted(1, 'k', 'gone', 7, 'Gone', $outcome);
            self::assertSame($notes[$outcome->value], $this->presenter->rows(self::plan(TagSyncMode::Automatic, [$row]), TagSyncChoices::none(), [], 'all', '')[0]['note']);
        }
        $renamed = TagSyncPlanRow::rename(1, 'k', 'new', 1, 'old', 7, 'Old');
        self::assertSame([['text' => 'Renamed in Sonarr', 'tone' => 'muted']], $this->presenter->rows(self::plan(TagSyncMode::Automatic, [$renamed]), TagSyncChoices::none(), [], 'all', '')[0]['pills']);
    }

    public function testNameSamplesSkipBlankEntriesAndKeepUnchangedNames(): void
    {
        self::assertSame([['name' => 'Already', 'label' => 'Already']], $this->presenter->nameSamples([['name' => '   ', 'titles' => 20], ['name' => 'Already', 'titles' => 1]], TagSyncSettings::defaults(2)));
        $rows = [
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'z', 'zebra', 1, TagNameResolution::created('Zebra', false, null), null, null, null, null, null),
            TagSyncPlanRow::landing(TagSyncRowKind::Import, 'e', 'Éclair', 1, TagNameResolution::created('Éclair', false, null), null, null, null, null, null),
        ];
        self::assertSame(['zebra', 'Éclair'], array_column($this->presenter->rows(self::plan(TagSyncMode::Automatic, $rows), TagSyncChoices::none(), [], 'all', ''), 'name'));
    }
}
