<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Presets\UiPreset;
use App\Web\Query\TagViewDefinitionRow;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewTagRow;
use PHPUnit\Framework\TestCase;

final class TitleTagPartialsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testAssignmentEditorUsesACompleteModalAndOffersInlineTagCreation(): void
    {
        $mediaTitleId = 42;
        $effectiveTags = [];
        $assignableTags = [$this->tag()];
        $csrfToken = 'csrf-token';
        $editing = true;
        $fileView = false;
        $displayMode = 'limited';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/tags/title-strip.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('class="modal-body modal-form-grid"', $html);
        self::assertStringContainsString('class="modal-footer"', $html);
        self::assertStringContainsString('data-ttag-new-tag', $html);
        self::assertMatchesRegularExpression(
            '/<button class="btn btn--sm" type="button" data-ttag-new-tag>/',
            $html,
            'New Tag is a small button, as tall as the 28 pixel tag field beside it, as the inner controls of a dialog are.',
        );

        // The body is the token picker's host plus the payload it is built from.
        // the catalog no longer arrives as a checkbox per tag, and the tag's own
        // description travels in that payload rather than as a title attribute.
        self::assertStringContainsString('id="title-tag-editor-picker"', $html);
        self::assertStringContainsString('id="title-tag-editor-config"', $html);
        self::assertStringContainsString('"label":"Needs review"', $html);
        self::assertStringNotContainsString('type="checkbox"', $html);
        // The picker's own input is the search; a second box would be a second one.
        self::assertStringNotContainsString('data-title-tag-search', $html);

        self::assertStringContainsString('Save Tags', $html);
        self::assertStringNotContainsString('Manage tags', $html);
    }

    /** An editor with no tag to offer draws the shared empty state in the picker's place. */
    public function testAnEditorWithNoTagsDrawsTheEmptyState(): void
    {
        $mediaTitleId = 42;
        $effectiveTags = [];
        $assignableTags = [];
        $csrfToken = 'csrf-token';
        $editing = true;
        $fileView = false;
        $displayMode = 'limited';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/tags/title-strip.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<div class="empty-state" data-title-tag-empty>', $html);
        self::assertStringContainsString('<p class="empty-state__title">No tags yet</p>', $html);
    }

    /** The media page reads the saved tag from the JSON answer, so the form posts nothing through htmx. */
    public function testTagModalSavesThroughItsOwnScript(): void
    {
        $html = $this->renderTagModal();

        self::assertStringContainsString('data-ttag-media-tag-form', $html);
        self::assertStringContainsString('action="/ui/tags/save"', $html);
        self::assertStringNotContainsString('hx-post', $html);
        self::assertStringNotContainsString('ttag-tag-key-help', $html);
        self::assertStringContainsString('Save Tag', $html);
    }

    public function testTagModalUsesQuickIconsAndTheSharedMoreIconsTrigger(): void
    {
        $html = $this->renderTagModal();

        self::assertStringContainsString('id="ttag-icon-quick-picks"', $html);
        self::assertStringContainsString('id="ttag-icon-more"', $html);
        self::assertStringContainsString('data-icon-picker-preview', $html);
        self::assertStringContainsString('More Icons&hellip;', $html);
        self::assertStringContainsString('data-icon-picker-clear', $html);
        self::assertStringContainsString('No Icon', $html);
        self::assertStringContainsString('<span class="modal-form-label">Icon</span>', $html);
        self::assertMatchesRegularExpression(
            '/<input type="hidden" id="ttag-tag-icon" name="icon" value="">/',
            $html,
        );
        self::assertStringNotContainsString('placeholder="Icon', $html);
        self::assertStringNotContainsString('<code>fa-solid</code>', $html);
    }

    /**
     * Color and the live chip share one Appearance row, and that row follows Icon.
     * The chip frames itself, so it needs neither a caption nor a row of its own.
     * The color trigger stays out of the icon grid, where it displaces glyphs.
     */
    public function testTagModalPutsColorAndPreviewOnTheAppearanceRowAfterIcon(): void
    {
        $html = $this->renderTagModal();

        $preview = strpos($html, 'id="ttag-tag-preview"');
        self::assertIsInt($preview);
        self::assertIsInt($label = strpos($html, 'id="ttag-tag-label"'));
        self::assertIsInt($icon = strpos($html, 'id="ttag-tag-icon"'));
        self::assertIsInt($color = strpos($html, 'id="ttag-color-trigger"'));
        self::assertGreaterThan($label, $preview, 'the preview follows the label field');
        self::assertGreaterThan($icon, $preview, 'the preview follows the icon field');
        self::assertGreaterThan($icon, $color, 'the color trigger follows the icon field');

        self::assertStringContainsString('<span class="modal-form-label">Appearance</span>', $html);
        self::assertStringContainsString('title-tag-appearance-controls', $html);
        self::assertStringNotContainsString('<span class="modal-form-label">Preview</span>', $html);
        self::assertStringNotContainsString('title-tag-create-preview-label', $html);
        self::assertStringNotContainsString('title-tag-create-appearance', $html);
    }

    /**
     * `.modal-header` centers its children, so an icon set beside a nested title
     * block drifts off the title. Icon and title are siblings of one grid instead.
     * and the <h2> holds its title alone.
     *
     * The subtitle is gone: "Create a reusable label you can put on any set of
     * titles" told the user nothing the Label field does not.
     */
    public function testTagModalHeaderKeepsItsIconOnTheTitleRow(): void
    {
        $html = $this->renderTagModal();

        self::assertStringContainsString('modal-header__main modal-header__main--icon', $html);
        self::assertStringNotContainsString('class="modal-header__subtitle"', $html);
        self::assertMatchesRegularExpression(
            '#<h2 class="modal-title" id="ttag-tag-modal-title">[^<]*</h2>#',
            $html,
            'the title must hold text only — textContent retitling would erase nested markup',
        );
    }

    /**
     * Delete tag is offered to every tag, in use or archived, last and behind a separator. Its
     * dialog says what the delete removes or what stops it.
     */
    public function testATagRowAlwaysOffersDeleteLastBehindASeparator(): void
    {
        $used = $this->renderTagPane('all', [$this->tagRow(['id' => 7, 'title_count' => 3, 'group_id' => 2, 'group_name' => 'Release groups'])]);
        $archived = $this->renderTagPane('archived', [$this->tagRow(['id' => 7, 'is_archived' => 1])]);

        $options = $this->menuOptions($used);
        self::assertSame(['edit', 'browse', 'workspace', 'export', 'merge', 'archive', 'delete'], array_column($options, 'value'));
        self::assertTrue($options[5]['separator'] ?? false, 'Delete sits behind a separator.');
        self::assertSame('menu-item--danger', $options[6]['optClass'] ?? null);
        self::assertSame('Delete Tag…', $options[6]['label'] ?? null);
        self::assertSame(['edit', 'export', 'delete'], array_column($this->menuOptions($archived), 'value'));
    }

    public function testATagRowCarriesItsWorkspaceForTheMenu(): void
    {
        $workspace = self::assertSucceeded(UiPreset::fromRow([
            'id' => 4,
            'kind' => 'tag_workspace',
            'name' => 'Needs review, by folder',
            'config_json' => json_encode(['tag_key' => 'needs-review', 'column_preset_id' => 'c2', 'style_preset_ids' => ['s1', 's2'], 'view' => 'folder'], JSON_THROW_ON_ERROR),
        ]));

        $html = $this->renderTagPane('all', [$this->tagRow(['id' => 7])], workspaces: ['needs-review' => $workspace]);

        self::assertStringContainsString('data-ttag-workspace-id="4"', $html);
        self::assertStringContainsString('data-ttag-workspace-name="Needs review, by folder"', $html);
        self::assertStringContainsString('data-ttag-workspace-column="c2"', $html);
        self::assertStringContainsString('data-ttag-workspace-view="folder"', $html);
        self::assertStringContainsString('data-ttag-workspace-styles="s1,s2"', $html);
        self::assertStringContainsString('data-ttag-browse-url="/media?', $html);
        $values = array_column($this->menuOptions($html), 'label', 'value');
        self::assertSame('Edit Workspace', $values['workspace']);
        self::assertSame('Delete Workspace', $values['workspace-delete']);
    }

    /** An archived tag keeps Restore, and its menu leaves out what an archived tag cannot do. */
    public function testAnArchivedRowsMenuOffersEditExportAndDelete(): void
    {
        $html = $this->renderTagPane('archived', [$this->tagRow(['id' => 7, 'is_archived' => 1])]);

        self::assertStringContainsString('Restore', $html);
        self::assertSame(['edit', 'export', 'delete'], array_column($this->menuOptions($html), 'value'));
    }

    public function testARuleRowCarriesItsSwitchModeTitlesAndPreviewSlot(): void
    {
        $html = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3,
            'kind' => 'rule',
            'name' => 'Anime titles',
            'enabled' => 1,
            'config_json' => json_encode(['assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'file_extensions' => '@video, iso', 'conditions' => [['field' => 'kind']]], JSON_THROW_ON_ERROR),
            'stats_json' => json_encode(['status' => 'completed', 'matches' => 1234, 'added' => 5, 'removed' => 2], JSON_THROW_ON_ERROR),
        ], [$this->tagRowArray()]))]);

        self::assertStringContainsString('data-ttag-rule-name="Anime titles"', $html);
        self::assertStringContainsString('data-ttag-rule-file-extensions="@video, iso"', $html);
        self::assertStringContainsString('data-ttag-rule-tag-ids="7"', $html);
        self::assertStringContainsString('data-ttag-rule-assignment="maintain"', $html);
        self::assertStringContainsString('>Maintain</td>', $html);
        self::assertStringContainsString('Needs review', $html);
        self::assertStringContainsString('>1,234</td>', $html);
        self::assertStringContainsString('5 added, 2 removed.', $html);
        self::assertStringContainsString('hx-post="/ui/tags/rules/3/enabled"', $html);
        self::assertStringContainsString('{&quot;enabled&quot;:&quot;0&quot;}', $html, 'an enabled rule\'s switch turns it off');
        self::assertStringContainsString('role="switch" aria-label="Anime titles" checked', $html);
        self::assertStringContainsString('id="title-tag-rule-preview-3"', $html);
        self::assertSame(['edit', 'preview', 'run', 'delete'], array_column($this->menuOptions($html), 'value'));
    }

    /** A rule saved before rules had file extensions opens with the field empty, so it keeps looking at every file. */
    public function testARuleSavedBeforeFileExtensionsCarriesAnEmptyField(): void
    {
        $html = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 4,
            'kind' => 'rule',
            'name' => 'Older rule',
            'enabled' => 1,
            'config_json' => json_encode(['assignment_mode' => 'add_only', 'file_match_mode' => 'any_file', 'conditions' => [['field' => 'kind']]], JSON_THROW_ON_ERROR),
            'stats_json' => '{}',
        ], [$this->tagRowArray()]))]);

        self::assertStringContainsString('data-ttag-rule-file-extensions=""', $html);
    }

    public function testARuleThatNeverRanSaysSo(): void
    {
        $html = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3, 'kind' => 'rule', 'name' => 'New', 'enabled' => 0, 'config_json' => '{}', 'stats_json' => '{}',
        ]))]);

        self::assertStringContainsString('Not run yet', $html);
        self::assertStringContainsString('class="ttag-row is-disabled"', $html);
        self::assertStringContainsString('{&quot;enabled&quot;:&quot;1&quot;}', $html);
    }

    /** A rule that never ran offers Run Now beside the line, and says what runs it otherwise. */
    public function testARuleThatNeverRanOffersRunNowBesideIt(): void
    {
        $on = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3, 'kind' => 'rule', 'name' => 'New', 'enabled' => 1, 'config_json' => '{}', 'stats_json' => '{}',
        ]))]);
        $off = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3, 'kind' => 'rule', 'name' => 'New', 'enabled' => 0, 'config_json' => '{}', 'stats_json' => '{}',
        ]))]);

        self::assertMatchesRegularExpression('/Not run yet.*data-ttag-run-now.*Run Now/s', $on);
        self::assertStringContainsString('The next Sync Title Tags run applies it.', $on);
        self::assertMatchesRegularExpression('/Not run yet.*data-ttag-run-now.*Run Now/s', $off);
        self::assertStringContainsString('It is off, so nothing runs it until it is on.', $off);
    }

    /**
     * A rule's preview reads as part of its row: the row under it carries the rule's own
     * class, leaves the name column empty, and starts the preview under the tags.
     */
    public function testARulesPreviewSitsInItsRowUnderTheTags(): void
    {
        $html = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3, 'kind' => 'rule', 'name' => 'New', 'enabled' => 0, 'config_json' => '{}', 'stats_json' => '{}',
        ], [$this->tagRowArray()]))]);

        self::assertMatchesRegularExpression(
            '#<tr class="data-table__detail data-table__detail--inline" hidden><td></td><td colspan="5" class="ttag-row-slot" id="title-tag-rule-preview-3"></td></tr>#',
            $html,
        );
    }

    /** A failed run reads as a failure with its reason, not as a count of zero. */
    public function testARuleWhoseLastRunFailedSaysWhy(): void
    {
        $html = $this->renderDefinitionPane('rules', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 3, 'kind' => 'rule', 'name' => 'Broken', 'enabled' => 1, 'config_json' => '{}',
            'stats_json' => json_encode(['status' => 'failed', 'message' => 'The filter names a removed field.', 'matches' => 0], JSON_THROW_ON_ERROR),
        ]))]);

        self::assertStringContainsString('Run failed', $html);
        self::assertStringContainsString('data-tooltip="The filter names a removed field."', $html);
        self::assertStringNotContainsString('Not run yet', $html);
    }

    public function testAPolicyWithNoTagsSaysItGuardsNothing(): void
    {
        $html = $this->renderDefinitionPane('policies', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 5, 'kind' => 'policy', 'name' => 'Empty', 'enabled' => 1, 'config_json' => '{"policy_type":"block_mutation"}', 'stats_json' => '',
        ]))]);

        self::assertStringContainsString('No tags, so this policy guards nothing', $html);
        self::assertStringContainsString('Block all file mutations', $html);
    }

    public function testAnEmptyRulesPaneSaysWhetherTheSearchOrTheLibraryIsEmpty(): void
    {
        $empty = $this->renderDefinitionPane('rules', []);
        self::assertStringContainsString('No Auto Tagging rule yet', $empty);
        self::assertStringContainsString('by file name or anything the <span class="option-name">Media Table</span> filters on', $empty);
        self::assertStringContainsString('Sonarr, Radarr, and Lidarr', $empty);
        self::assertStringContainsString('data-ttag-new-rule', $empty);
        self::assertStringContainsString('No safety policy yet.', $this->renderDefinitionPane('policies', []));
        self::assertStringContainsString('No rule matches “anime”.', $this->renderDefinitionPane('rules', [], 'anime'));
    }

    /** Local only rows carry the menu too, beside the Assigned by column. */
    public function testALocalOnlyRowCarriesTheMenu(): void
    {
        $html = $this->renderTagPane('local', [$this->tagRow(['id' => 7])]);

        self::assertStringContainsString('Assigned by', $html);
        self::assertSame(['edit', 'browse', 'workspace', 'export', 'merge', 'archive', 'delete'], array_column($this->menuOptions($html), 'value'));
    }

    public function testAPolicyRowNamesItsEffectAndProtectedTags(): void
    {
        $html = $this->renderDefinitionPane('policies', [self::assertSucceeded(TagViewDefinitionRow::fromRow([
            'id' => 5, 'kind' => 'policy', 'name' => 'Protect keepers', 'enabled' => 1,
            'config_json' => '{"policy_type":"protect_destructive"}', 'stats_json' => '',
        ], [$this->tagRowArray()]))]);

        self::assertStringContainsString('Block move to trash', $html);
        self::assertStringContainsString('data-ttag-policy-type="protect_destructive"', $html);
        self::assertStringContainsString('hx-post="/ui/tags/policies/5/enabled"', $html);
        self::assertStringNotContainsString('title-tag-rule-preview', $html);
        self::assertSame(['edit', 'delete'], array_column($this->menuOptions($html), 'value'));
    }

    /**
     * The lane's cue for "you did not put this here" is a trailing wand, and the
     * tooltip beside it names the source in words.
     *
     * It used to be a dashed border, which reads as a broken chip rather than as
     * an informative one, and the tooltip named a row id. Still ONE cue: the wand
     * replaced the dashes, it was not added beside them.
     */
    public function testTheLaneCarriesOneAutomaticCueAndNamesTheSourceInWords(): void
    {
        $html = $this->renderLane([
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'sources' => 'rule:4',
                'source_labels' => 'Rule: Anime titles',
                'has_manual_assignment' => 0,
            ])),
        ]);

        self::assertStringContainsString('title-tag-chip is-automatic', $html);
        self::assertSame(1, substr_count($html, 'fa-wand-magic-sparkles'));
        self::assertStringContainsString('data-tooltip="Rule: Anime titles"', $html);
        self::assertStringNotContainsString('Rule: 4', $html);
    }

    /**
     * Compact chips (`ui.title_tags_compact_in_detail`) mark the LANE and leave the chip
     * alone. The wand stays in the markup, and so does `is-automatic`, because the chip's
     * tooltip is still the fact that a rule assigned it; CSS is what drops the glyph. A
     * setting that removed the marker from the HTML would take the rest of the chip's
     * meaning with it.
     */
    public function testCompactChipsMarkTheLaneAndLeaveTheChipIntact(): void
    {
        $automatic = [
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'sources' => 'rule:4',
                'source_labels' => 'Rule: Anime titles',
                'has_manual_assignment' => 0,
            ])),
        ];

        $compact = $this->renderLane($automatic, compact: true);
        self::assertStringContainsString('title-tag-lane--sm', $compact);
        self::assertStringContainsString('title-tag-chip is-automatic', $compact);
        self::assertSame(1, substr_count($compact, 'fa-wand-magic-sparkles'));
        self::assertStringContainsString('data-tooltip="Rule: Anime titles"', $compact);

        $full = $this->renderLane($automatic);
        self::assertStringNotContainsString('title-tag-lane--sm', $full);
    }

    /**
     * First three renders every tag, hides the ones past the limit, and counts them on a
     * visible +N chip. title-tag-fit.js fills the chip's panel, so each tag is linked once.
     */
    public function testFirstThreeHidesTheTagsPastTheLimitBehindAVisibleOverflow(): void
    {
        $effective = [];
        for ($number = 1; $number <= 9; $number++) {
            $effective[] = EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => $number,
                'tag_key' => 'tag-' . $number,
                'label' => 'Tag ' . $number,
                'label_normalized' => 'tag ' . $number,
            ]));
        }

        $html = $this->renderLane($effective, displayMode: 'limited');

        self::assertStringContainsString('data-title-tag-fit', $html);
        self::assertStringContainsString('data-title-tag-limit="3"', $html);
        self::assertMatchesRegularExpression(
            '/<span class="title-tag-chip title-tag-overflow" data-title-tag-hover data-title-tag-overflow tabindex="0"[^>]*>'
                . '<span class="title-tag-chip-label"><bdi>\+6<\/bdi><\/span>/',
            $html,
        );
        self::assertStringContainsString('aria-label="Show 6 more title tags"', $html);
        self::assertStringContainsString(
            'chip-tooltip-title">More title tags</span><span class="title-tag-tooltip-chips"></span>',
            $html,
        );
        self::assertSame(9, substr_count($html, 'data-temp-filter'));
        for ($number = 1; $number <= 9; $number++) {
            $href = htmlspecialchars(TitleTag::filterUrl('tag-' . $number), ENT_QUOTES, 'UTF-8');
            self::assertSame(
                $number > 3,
                str_contains($html, 'href="' . $href . '" data-temp-filter data-tooltip="Manual" hidden'),
                'Tag ' . $number,
            );
        }
    }

    /**
     * Fit to row renders every tag for title-tag-fit.js to fit, manual tags first, with a
     * hidden +N chip at the end of the lane and no source chips.
     */
    public function testFitToRowRendersEveryTagManualFirstAndAHiddenOverflow(): void
    {
        $html = $this->renderLane([
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 1,
                'tag_key' => 'from-rule',
                'label' => 'A from rule',
                'sources' => 'rule:4',
                'source_labels' => 'Rule: Anime titles',
                'has_manual_assignment' => 0,
            ])),
            EffectiveTitleTag::fromRow($this->effectiveRow(['id' => 2, 'tag_key' => 'by-hand', 'label' => 'By hand'])),
        ], displayMode: 'fit');

        self::assertStringContainsString('data-title-tag-fit', $html);
        self::assertStringNotContainsString('data-title-tag-limit', $html);
        self::assertLessThan((int) strpos($html, 'A from rule'), (int) strpos($html, 'By hand'));
        self::assertSame(2, substr_count($html, 'data-temp-filter'));
        self::assertMatchesRegularExpression(
            '/<span class="title-tag-chip title-tag-overflow" data-title-tag-hover data-title-tag-overflow hidden[^>]*>'
                . '<span class="title-tag-chip-label"><bdi>\+0<\/bdi><\/span>/',
            $html,
        );
        self::assertStringNotContainsString('title-tag-source-chip', $html);
        self::assertStringNotContainsString('data-title-tag-origin', $html);
    }

    /** Alphabetical order mixes manual and automatic tags by label, numbers in natural order. */
    public function testAlphabeticalOrderIgnoresHowATagWasAssigned(): void
    {
        $effective = [
            EffectiveTitleTag::fromRow($this->effectiveRow(['id' => 1, 'tag_key' => 'mine', 'label' => 'Mine'])),
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 2,
                'tag_key' => 'season-10',
                'label' => 'Season 10',
                'sources' => 'rule:4',
                'source_labels' => 'Rule: Seasons',
                'has_manual_assignment' => 0,
            ])),
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 3,
                'tag_key' => 'anime',
                'label' => 'anime',
                'sources' => 'rule:5',
                'source_labels' => 'Rule: Anime',
                'has_manual_assignment' => 0,
            ])),
            EffectiveTitleTag::fromRow($this->effectiveRow(['id' => 4, 'tag_key' => 'season-9', 'label' => 'Season 9'])),
        ];

        $positions = static fn(string $html): array => array_map(
            static fn(string $label): int => (int) strpos($html, '>' . $label . '<'),
            ['anime', 'Mine', 'Season 9', 'Season 10'],
        );

        $alphabetical = $positions($this->renderLane($effective, displayMode: 'fit', tagOrder: 'alphabetical'));
        $sorted = $alphabetical;
        sort($sorted);
        self::assertSame($sorted, $alphabetical);

        [$anime, $mine, $season9, $season10] = $positions($this->renderLane($effective, displayMode: 'fit'));
        self::assertLessThan($anime, $mine);
        self::assertLessThan($anime, $season9);
        self::assertLessThan($season10, $anime);
    }

    /**
     * Group Sources When Full gives each origin with two or more automatic tags a hidden
     * source chip before its first member. The members stay as chips of their own, and
     * title-tag-fit.js fills the source chip's panel once it folds them.
     */
    public function testGroupModeRendersAHiddenSourceChipBeforeEachOriginsMembers(): void
    {
        $effective = [EffectiveTitleTag::fromRow($this->effectiveRow(['id' => 1, 'tag_key' => 'mine', 'label' => 'Mine']))];
        for ($number = 1; $number <= 3; $number++) {
            $effective[] = EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 10 + $number,
                'tag_key' => 'best-' . $number,
                'label' => 'Best collection ' . $number,
                'sources' => 'integration:mapping:' . $number,
                'source_labels' => 'Plex: Best collection ' . $number,
                'source_origins' => 'plex',
                'has_manual_assignment' => 0,
            ]));
        }
        $effective[] = EffectiveTitleTag::fromRow($this->effectiveRow([
            'id' => 21,
            'tag_key' => 'skip-1',
            'label' => 'Skip 1',
            'sources' => 'integration:mapping:21',
            'source_labels' => 'Sonarr: skip 1',
            'source_origins' => 'sonarr',
            'has_manual_assignment' => 0,
        ]));

        $html = $this->renderLane($effective, displayMode: 'group');

        self::assertSame(1, substr_count($html, 'class="title-tag-chip title-tag-source-chip"'));
        self::assertStringContainsString(
            '<span class="title-tag-chip-label"><bdi>Plex</bdi></span><span class="title-tag-source-count">3</span>',
            $html,
        );
        self::assertStringContainsString('data-title-tag-source="plex" data-title-tag-count="3" hidden', $html);
        self::assertStringContainsString('aria-label="Show 3 Plex tags"', $html);
        self::assertStringContainsString(
            'chip-tooltip-title">Plex tags</span><span class="title-tag-tooltip-chips"></span>',
            $html,
        );
        self::assertSame(3, substr_count($html, 'data-title-tag-origin="plex"'));
        self::assertStringNotContainsString('data-title-tag-origin="sonarr"', $html);
        self::assertStringNotContainsString('Sonarr tags', $html);
        // Every tag is linked exactly once, from its own chip.
        self::assertSame(5, substr_count($html, 'data-temp-filter'));
        $sourceAt = (int) strpos($html, 'title-tag-source-chip');
        self::assertLessThan($sourceAt, (int) strpos($html, '>Mine<'));
        self::assertGreaterThan($sourceAt, (int) strpos($html, '>Best collection 1<'));
    }

    /** One chip mode sizes its lane to the chip, so the chip is never clipped. */
    public function testOneChipModeIsNotFitted(): void
    {
        $html = $this->renderLane([EffectiveTitleTag::fromRow($this->effectiveRow())], displayMode: 'count');

        self::assertStringContainsString('title-tag-lane--count', $html);
        self::assertStringNotContainsString('data-title-tag-fit', $html);
        self::assertStringContainsString('>1 tag<', $html);
    }

    /** A tag the user applied by hand carries no marker at all. */
    public function testAManualTagGetsNoAutomaticMarker(): void
    {
        $html = $this->renderLane([EffectiveTitleTag::fromRow($this->effectiveRow())]);

        self::assertStringContainsString('class="title-tag-chip"', $html);
        self::assertStringNotContainsString('is-automatic', $html);
        self::assertStringNotContainsString('fa-wand-magic-sparkles', $html);
    }

    /** Rule-owned tags remain locked tokens in This library, with their exclusion control. */
    public function testTheLibraryEditorKeepsRuleTokensAndLeavesAppTokensToTheirSections(): void
    {
        $html = $this->renderLane(
            mappingIds: [7],
            effective: [
                EffectiveTitleTag::fromRow($this->effectiveRow([
                    'sources' => 'rule:4',
                    'source_labels' => 'Rule: Anime titles',
                    'has_manual_assignment' => 0,
                ])),
                EffectiveTitleTag::fromRow($this->effectiveRow([
                    'id' => 8,
                    'tag_key' => 'kids',
                    'label' => 'Kids',
                    'sources' => 'integration:mapping:7',
                    'source_labels' => 'Sonarr: kids',
                    'has_manual_assignment' => 0,
                ])),
            ],
            editing: true,
        );

        self::assertStringContainsString('"reason":"Rule: Anime titles","rule_id":4', $html);
        self::assertStringNotContainsString('"reason":"Sonarr: kids","rule_id":0', $html);
        self::assertStringNotContainsString('Stop rule', $html);
        self::assertStringNotContainsString('title-tag-rule-exclusions', $html);

        self::assertStringNotContainsString('App tags are managed in the connected app.', $html);
        self::assertStringNotContainsString('Some tags on this title come from an app or a rule.', $html);
    }

    /** A link of a connection with no app section, such as a disabled one, keeps its tag here. */
    public function testATagOwnedByALinkWithNoAppSectionStaysALockedToken(): void
    {
        $kids = EffectiveTitleTag::fromRow($this->effectiveRow([
            'id' => 8,
            'tag_key' => 'kids',
            'label' => 'Kids',
            'sources' => 'integration:mapping:7|integration:mapping:9',
            'source_labels' => 'Sonarr: kids|Jellyfin: kids',
            'has_manual_assignment' => 0,
        ]));

        self::assertStringContainsString('"rule_id":0', $this->renderLane([$kids], editing: true, mappingIds: [7]));
        self::assertStringNotContainsString('"rule_id":0', $this->renderLane([$kids], editing: true, mappingIds: [7, 9]));
    }

    /** A push the app stripped offers its tag as an add, and one the app put back offers nothing. */
    public function testARefusedAddOffersAddAgainInItsSection(): void
    {
        $refused = static fn(string $operation, string $key): array => [
            'mapping_id' => 7, 'operation' => $operation, 'remote_key' => $key, 'label' => 'Anime',
            'message' => 'Sonarr Main removed Anime again after the sync sent it.',
        ];
        $html = $this->renderLane([], editing: true, connections: [[
            'connection_id' => 4, 'name' => 'Sonarr Main', 'type' => 'sonarr', 'current_tags' => [],
            'note' => 'Other programs that edit Sonarr Main tags can change them again.',
            'settings_url' => '', 'refused_pushes' => [$refused('add', '8'), $refused('remove', '9'), ['copy' => true] + $refused('add', '10')],
        ]]);

        // A copy's add would be refused again, so it offers no Add Again.
        self::assertSame(1, substr_count($html, 'data-app-tag-readd'));
        self::assertStringContainsString('data-app-tag-readd="8"', $html);
        self::assertSame(3, substr_count($html, 'class="title-tag-editor-refused"'));
        self::assertStringContainsString('data-app-tag-status', $html);
    }

    /** Each locked tag carries the origin that picks its section, null for several sources. */
    public function testTheEditorNamesEachLockedTagsOrigin(): void
    {
        $html = $this->renderLane(editing: true, effective: [
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'sources' => 'rule:4', 'source_labels' => 'Rule: Anime titles', 'source_origins' => 'rule',
                'has_manual_assignment' => 0,
            ])),
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 8, 'tag_key' => 'kids', 'label' => 'Kids',
                'sources' => 'integration:mapping:7', 'source_labels' => 'Jellyfin: kids', 'source_origins' => 'jellyfin',
                'has_manual_assignment' => 0,
            ])),
            EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => 9, 'tag_key' => 'both', 'label' => 'Both',
                'sources' => 'rule:4|integration:mapping:7', 'source_labels' => 'Rule: Anime titles|Jellyfin: both',
                'source_origins' => 'rule|jellyfin', 'has_manual_assignment' => 0,
            ])),
        ]);

        self::assertStringContainsString('"rule_id":4,"origin":"rule","origin_label":""', $html);
        self::assertStringContainsString('"rule_id":0,"origin":"jellyfin","origin_label":"Jellyfin"', $html);
        self::assertStringContainsString('"rule_id":4,"origin":null,"origin_label":""', $html);
    }

    /** The search and New tag share a row, and the sections have hosts before and after the app sections. */
    public function testTheEditorDrawsItsTagsBySource(): void
    {
        $html = $this->renderLane([], editing: true, connections: [[
            'connection_id' => 4, 'name' => 'Sonarr Main', 'type' => 'sonarr', 'current_tags' => [['remote_key' => '3'], ['remote_key' => '5']],
            'note' => '', 'settings_url' => '', 'refused_pushes' => [],
        ]]);

        self::assertStringNotContainsString('This library', $html);
        self::assertMatchesRegularExpression('/class="title-tag-editor-add">\s*<div id="title-tag-editor-picker"><\/div>\s*<button class="btn btn--sm" type="button" data-ttag-new-tag>/', $html);
        $sources = strpos($html, 'data-title-tag-sources>');
        $app = strpos($html, 'data-app-tag-section="4"');
        $later = strpos($html, 'data-title-tag-sources-after');
        self::assertIsInt($sources);
        self::assertIsInt($app);
        self::assertIsInt($later);
        self::assertLessThan($app, $sources);
        self::assertLessThan($later, $app);
        self::assertStringContainsString('<span class="title-tag-editor-source-title">From <bdi>Sonarr Main</bdi></span>', $html);
        self::assertStringContainsString('<span class="title-tag-editor-source-count" data-app-tag-count>2</span>', $html);
        self::assertStringContainsString('data-logo="sonarr"', $html);
        self::assertStringNotContainsString('fa-wand-magic-sparkles', $html);
    }

    /**
     * The link to a connection's tag settings names the connection, in the teal of a reference link, on a line
     * of its own under the section's note, because "in Sonarr" does not fit beside the note.
     */
    public function testTheTagSettingsLinkNamesItsAppOnALineOfItsOwn(): void
    {
        $html = $this->renderLane([], editing: true, connections: [[
            'connection_id' => 4, 'name' => 'Sonarr Main', 'type' => 'sonarr', 'current_tags' => [],
            'note' => 'Other programs that edit Sonarr Main tags can change them again.',
            'settings_url' => 'http://sonarr.test/settings/tags', 'refused_pushes' => [],
        ], [
            'connection_id' => 5, 'name' => 'Radarr Main', 'type' => 'radarr', 'current_tags' => [],
            'note' => 'Other programs that edit Radarr Main tags can change them again.',
            'settings_url' => 'http://radarr.test/settings/tags', 'refused_pushes' => [],
        ]]);

        self::assertMatchesRegularExpression('~<p class="title-tag-editor-note">\s*Other programs that edit Sonarr Main tags can change them again.\s*</p>~', $html, 'The note ends before the link.');
        self::assertMatchesRegularExpression('~<p class="title-tag-editor-settings-link"><a class="reference-link" href="http://sonarr.test/settings/tags" target="_blank" rel="noopener noreferrer">Open tag settings in Sonarr</a></p>~', $html);
        self::assertStringContainsString('>Open tag settings in Radarr</a>', $html);
        self::assertStringNotContainsString('>Open tag settings</a>', $html);
    }

    /** No automatic tags, nothing to warn about. */
    public function testTheAutomaticTagWarningIsAbsentWhenNothingIsLocked(): void
    {
        $html = $this->renderLane([], editing: true);

        self::assertStringNotContainsString('Some tags on this title come from an app or a rule.', $html);
    }

    /** The subtitle exists only where "this" is ambiguous. */
    public function testTheEditorExplainsTheTitleScopeOnlyInFileView(): void
    {
        self::assertStringContainsString(
            'Applies to the whole title, not only this file.',
            $this->renderLane([], editing: true, fileView: true),
        );
        self::assertStringNotContainsString(
            'Applies to the whole title',
            $this->renderLane([], editing: true, fileView: false),
        );
    }

    public function testHiddenTagsDoNotConsumeChipsOverflowOrCounts(): void
    {
        $effective = [];
        for ($number = 1; $number <= 9; $number++) {
            $effective[] = EffectiveTitleTag::fromRow($this->effectiveRow([
                'id' => $number,
                'tag_key' => 'panel-' . $number,
                'label' => 'Panel tag ' . $number,
                'show_in_media_panel' => $number % 2,
            ]));
        }

        foreach (['fit', 'group', 'limited', 'count'] as $mode) {
            foreach ([false, true] as $fileView) {
                $html = $this->renderLane($effective, fileView: $fileView, displayMode: $mode);
                self::assertSame(5, substr_count($html, 'data-temp-filter'));
                self::assertStringNotContainsString('Panel tag 2', $html);
                self::assertStringNotContainsString('Panel tag 4', $html);
                if ($mode === 'limited') {
                    self::assertStringContainsString('Show 2 more title tags', $html);
                    self::assertStringContainsString('Panel tag 5', substr($html, 0, (int) strpos($html, 'title-tag-overflow')));
                }
                if ($mode === 'count') {
                    self::assertStringContainsString('>5 tags<', $html);
                }
            }
        }
    }

    public function testAllHiddenTagsCollapseTheLaneAndRemainInTheEditor(): void
    {
        $hidden = [EffectiveTitleTag::fromRow($this->effectiveRow(['show_in_media_panel' => 0]))];

        foreach (['fit', 'group', 'limited', 'count'] as $mode) {
            $html = $this->renderLane($hidden, displayMode: $mode);
            self::assertStringContainsString('title-tag-lane is-empty', $html);
            self::assertStringNotContainsString('title-tag-chip', $html);
            self::assertStringContainsString('id="title-tags-42"', $html);
        }
        self::assertStringContainsString('"selected":[7]', $this->renderLane($hidden, editing: true));
        self::assertStringContainsString('Hidden in panel', $this->renderTagPane('all', [$this->tagRow(['show_in_media_panel' => 0])]));
    }

    /**
     * @param list<EffectiveTitleTag> $effective
     * @param list<int> $mappingIds
     * @param list<array<string, mixed>> $connections
     */
    private function renderLane(
        array $effective,
        bool $editing = false,
        bool $fileView = false,
        bool $compact = false,
        string $displayMode = 'fit',
        string $tagOrder = 'manual_first',
        array $mappingIds = [],
        array $connections = [],
    ): string {
        $mediaTitleId = 42;
        $appEditor = ['connections' => $connections, 'results' => [], 'mapping_ids' => $mappingIds];
        $effectiveTags = $effective;
        $assignableTags = [$this->tag()];
        $csrfToken = 'csrf-token';
        $compactChips = $compact;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/tags/title-strip.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * One effective-tag row as the repository hands it over.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function effectiveRow(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'tag_key' => 'needs-review',
            'label' => 'Needs review',
            'label_normalized' => 'needs review',
            'description' => 'Needs a human decision',
            'color' => 'style-violet',
            'icon' => 'fa-magnifying-glass',
            'is_archived' => 0,
            'sort_order' => 0,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
            'media_title_id' => 42,
            'sources' => 'manual:user',
            'source_labels' => 'Manual',
            'has_manual_assignment' => 1,
        ];
    }

    /**
     * @param list<TagViewTagRow> $tagRows
     * @param array<string, UiPreset> $workspaces
     */
    private function renderTagPane(string $view, array $tagRows, array $workspaces = []): string
    {
        $rows = new TagViewPage($tagRows, count($tagRows), 1, 25);
        $q = '';
        $query = ['view' => $view];
        $activeSort = 'titles';
        $activeDir = 'desc';
        $summary = null;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/settings/tags/pane-tags.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** @param list<TagViewDefinitionRow> $definitionRows */
    private function renderDefinitionPane(string $view, array $definitionRows, string $q = ''): string
    {
        $rows = new TagViewPage($definitionRows, count($definitionRows), 1, 25);
        $query = ['view' => $view];
        $activeSort = 'name';
        $activeDir = 'asc';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/settings/tags/pane-definitions.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * The options of the first row menu in the markup.
     *
     * @return list<array<string, mixed>>
     */
    private function menuOptions(string $html): array
    {
        self::assertSame(1, preg_match('/data-ttag-combo="([^"]*)"/', $html, $match));
        $config = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsList($config['options']);

        /** @var list<array<string, mixed>> */
        return $config['options'];
    }

    /** @param array<string, mixed> $overrides */
    private function tagRow(array $overrides = []): TagViewTagRow
    {
        return TagViewTagRow::fromRow($overrides + $this->tagRowArray(), []);
    }

    /** @return array<string, mixed> */
    private function tagRowArray(): array
    {
        return [
            'id' => 7,
            'tag_key' => 'needs-review',
            'label' => 'Needs review',
            'label_normalized' => 'needs review',
            'description' => '',
            'color' => 'style-violet',
            'icon' => '',
            'is_archived' => 0,
            'sort_order' => 0,
            'title_count' => 0,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ];
    }

    private function renderTagModal(): string
    {
        $csrfToken = 'csrf-token';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/tags/tag-modal.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private function tag(): TitleTag
    {
        return new TitleTag(
            id: 7,
            tagKey: 'needs-review',
            label: 'Needs review',
            labelNormalized: 'needs review',
            description: 'Needs a human decision',
            color: 'style-violet',
            icon: 'fa-magnifying-glass',
            isArchived: false,
            sortOrder: 0,
            createdAt: '2024-01-01 00:00:00',
            updatedAt: '2024-01-01 00:00:00',
        );
    }
}
