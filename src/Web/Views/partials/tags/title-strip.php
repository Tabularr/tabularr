<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * Title tags on the media detail panel: the chip lane, and the modal editor.
 *
 * The lane sits on the header's title row, continuing the meta badges. That is
 * the only placement that costs nothing, because the panel is a fixed-height
 * band with `overflow: hidden` (see .media-panel-frame) and a lane of its own
 * would have to be paid for by raising --media-panel-height on every page.
 *
 * There is no inline edit button and no "no tags" text. An untagged title
 * renders an empty lane that collapses to nothing, and editing is reached from
 * the panel's 3-dot menu, which opens `?edit=1`, this same partial's modal
 * branch. The editor cannot be inline, because the band would clip it.
 *
 * `ui.title_tags_in_detail` decides how many chips appear:
 *   fit     as many whole chips as fit, then a +N chip (default)
 *   group   as fit, but first folds each app's tags into one source chip, largest first
 *   limited at most TITLE_TAG_DETAIL_CHIP_LIMIT whole chips, then a +N chip
 *   count   one "N tags" chip, the tags revealed on hover
 *
 * The first three render every chip, and title-tag-fit.js hides chips from the end until
 * the rest fit. A chip is shown whole or not at all, and the title keeps its room. The
 * script also fills the +N and source chips' panels. `ui.title_tags_order_in_detail` sorts
 * the chips by label, with manual tags first unless it is `alphabetical`.
 *
 * The detail panel renders the lane inline through TitleTagStrip, and the tags
 * endpoint renders it again for a live update or a save. The root element keeps
 * `id="title-tags-{id}"` and `data-file-view` because the Mercure listener
 * (mercure.js::refreshTitleTagUi) re-fetches through both.
 *
 * @param int $mediaTitleId
 * @param list<EffectiveTitleTag> $effectiveTags
 * @param list<TitleTag> $assignableTags
 * @param string $csrfToken
 * @param bool $editing render the modal editor instead of the lane
 * @param ModalArt|null $art the title's artwork for the editor's header, null for the plain header
 * @param bool $fileView the panel is showing one file, not the whole title
 * @param string $displayMode "fit" | "group" | "limited" | "count"
 * @param string $tagOrder "manual_first" | "alphabetical"
 * @param bool $compactChips drop the wand marker from an automatic chip
 * @param string $laneError the lane's read failed, and this line stands in for its chips
 *
 * The count and overflow chips carry panels of linked tags.
 * TitleTagChip builds each chip and escapes its tag label.
 *
 * @var string $countChipHtml Prebuilt markup from TitleTagChip::plain().
 * @var string $overflowChipHtml Prebuilt markup from TitleTagChip::plain().
 * @var string $sourceChipHtml Prebuilt markup from TitleTagChip::plain().
 */

/** @var int $mediaTitleId */
/** @var list<EffectiveTitleTag> $effectiveTags */
/** @var list<TitleTag> $assignableTags */
/** @var string $csrfToken */
/** @var bool $editing */
/** @var bool $fileView */
/** @var string $displayMode */
/** @var string $tagOrder */
/** @var bool $compactChips */
/** @var string $laneError */
/** @var array{connections: list<array{connection_id: int, name: string, type: string, current_tags: list<mixed>, note: string, settings_url: string, refused_pushes: list<array{message: string}>}>, results: list<array{connection_id: int, text: string, settings_url: string, hide: list<array{mapping_id: int, warnings: list<string>}>}>, mapping_ids: list<int>} $appEditor */
$appEditor = $appEditor ?? ['connections' => [], 'results' => [], 'mapping_ids' => []];
// The link to an app's tag settings names the app, such as "Open tag settings in Sonarr", because
// the editor can hold a section of Sonarr and one of Radarr.
$tagSettingsTypes = array_column($appEditor['connections'], 'type', 'connection_id');
$tagSettingsLink = static fn(int $connectionId): string => isset($tagSettingsTypes[$connectionId])
    ? 'Open tag settings in ' . ConnectionTypeCatalog::label($tagSettingsTypes[$connectionId])
    : 'Open tag settings';
$compactChips = (bool) ($compactChips ?? true);
$laneError = (string) ($laneError ?? '');
$tagOrder = (string) ($tagOrder ?? 'manual_first');

/** Where a chip links to. The same builder the Tags column's chips use. */
$tagFilterUrl = static fn(TitleTag $tag): string => TitleTag::filterUrl($tag->tagKey);

/**
 * The chip's title text, such as "Manual", "Rule: Anime titles" or
 * "Sonarr: anime".
 *
 * Resolved in SQL rather than composed here, so the text names the rule and the
 * connection instead of row ids that nothing in the UI shows.
 */
$sourceLabel = static fn(EffectiveTitleTag $effective): string
    => implode(', ', $effective->sourceLabels);

/**
 * A tag's chip, linked, tooltipped, and marked when nobody applied it by hand.
 * The markup itself belongs to TitleTagChip and is written nowhere else. `$origin` names
 * the source chip that may stand in for it, and `$hidden` starts it folded.
 */
$chip = static fn(EffectiveTitleTag $effective, ?string $origin = null, bool $hidden = false): string
    => TitleTagChip::render(
        $effective->tag,
        href: $tagFilterUrl($effective->tag),
        automatic: !$effective->hasManualAssignment,
        tooltip: $sourceLabel($effective),
        attributes: ($origin === null ? [] : ['data-title-tag-origin' => $origin]) + ($hidden ? ['hidden' => ''] : []),
    );

/** The fixed popup holds linked tags for either the collapsed count or the overflow chip. */
$hoverPanel = static function (string $chipHtml, string $heading): string {
    return '<span class="chip-tooltip chip-tooltip--pinned" data-title-tag-hover-panel hidden>'
        . '<span class="chip-tooltip-title">' . ViewEscape::escape($heading) . '</span>'
        . '<span class="title-tag-tooltip-chips">'
        . $chipHtml
        . '</span></span>';
};

$manualIds = [];
foreach ($effectiveTags as $effectiveTag) {
    if ($effectiveTag->hasManualAssignment) {
        $manualIds[$effectiveTag->tag->id] = true;
    }
}
?>
<?php if (!$editing): ?>
    <?php
    $panelTags = array_values(array_filter(
        $effectiveTags,
        static fn(EffectiveTitleTag $tag): bool => $tag->tag->showInMediaPanel,
    ));
    // usort is stable, so the manual-first pass keeps each half alphabetical.
    usort(
        $panelTags,
        static fn(EffectiveTitleTag $a, EffectiveTitleTag $b): int => strnatcasecmp($a->tag->label, $b->tag->label),
    );
    if ($tagOrder !== 'alphabetical') {
        usort(
            $panelTags,
            static fn(EffectiveTitleTag $a, EffectiveTitleTag $b): int
                => (int) $b->hasManualAssignment <=> (int) $a->hasManualAssignment,
        );
    }
    $mode = in_array($displayMode, ['fit', 'group', 'limited', 'count'], true) ? $displayMode : 'fit';
    $limit = $mode === 'limited' ? SettingsRegistry::TITLE_TAG_DETAIL_CHIP_LIMIT : count($panelTags);
    $folded = max(0, count($panelTags) - $limit);
    $fitted = $mode !== 'count' && $panelTags !== [];
    ?>
    <div id="title-tags-<?= $mediaTitleId ?>"
         class="title-tag-lane<?= $panelTags === [] && $laneError === '' ? ' is-empty' : '' ?><?= $compactChips ? ' title-tag-lane--sm' : '' ?><?= $mode === 'count' ? ' title-tag-lane--count' : '' ?>"
         data-file-view="<?= $fileView ? '1' : '0' ?>"
        <?php if ($fitted): ?>
            data-title-tag-fit
        <?php endif; ?>
        <?php if ($fitted && $mode === 'limited'): ?>
            data-title-tag-limit="<?= $limit ?>"
        <?php endif; ?>
         aria-label="Title tags">

        <?php if ($laneError !== ''): ?>
            <?= EmptyState::line($laneError, Icon::ErrorAlert, error: true) ?>

        <?php elseif ($panelTags === []): ?>
            <?php /* Nothing at all. An untagged title should not spend header space saying so. */ ?>

        <?php elseif ($mode === 'count'): ?>
            <?php
            /*
             * The hover panel is opened by JS and pinned as a fixed layer rather
             * than by a CSS `:hover` rule like the library stats header's own
             * chips. It has to be, because .media-panel-view sets `overflow: hidden`
             * (the idle panel opts out with `.media-panel-view--idle`, the details
             * panel does not) and no z-index can lift a child out of an overflow
             * clip. It is a .chip-tooltip--pinned, so both hover panels read as
             * one thing.
             */
            ?>
            <?php
            $panelHtml = $hoverPanel(implode('', array_map($chip, $panelTags)), 'Title tags');
            $countChipHtml = TitleTagChip::plain(
                CountFormatter::withNoun(count($panelTags), 'tag', 'tags'),
                extraClass: 'title-tag-count-chip',
                iconHtml: Icon::TitleTags->html('chip-tooltip-icon'),
                innerHtml: $panelHtml,
                attributes: [
                    'data-title-tag-hover' => '',
                    'tabindex' => '0',
                    'role' => 'button',
                    'aria-expanded' => 'false',
                    'aria-label' => 'Show title tags',
                ],
            );
            ?>
            <?= $countChipHtml ?>

        <?php else: ?>
            <?php
            // Group mode gives each origin with enough automatic tags a hidden source chip
            // before its first member, which title-tag-fit.js shows in place of the members.
            $byOrigin = [];
            if ($mode === 'group') {
                foreach ($panelTags as $effectiveTag) {
                    $origin = $effectiveTag->automaticOrigin();
                    if ($origin !== null) {
                        $byOrigin[$origin] = ($byOrigin[$origin] ?? 0) + 1;
                    }
                }
                $byOrigin = array_filter(
                    $byOrigin,
                    static fn(int $members): bool => $members >= SettingsRegistry::TITLE_TAG_DETAIL_FOLD_MIN,
                );
            }
            $sourced = [];
            ?>
            <?php foreach ($panelTags as $index => $effectiveTag): ?>
                <?php
                $origin = $effectiveTag->automaticOrigin();
                $grouped = $origin !== null && isset($byOrigin[$origin]);
                ?>
                <?php if ($grouped && !isset($sourced[$origin])): ?>
                    <?php
                    $sourced[$origin] = true;
                    // Rules have no app to name, so their source chip says what they are.
                    $originLabel = $origin === 'rule' ? 'Rules' : ConnectionTypeCatalog::label($origin);
                    $sourceChipHtml = TitleTagChip::plain(
                        $originLabel,
                        extraClass: 'title-tag-source-chip',
                        iconHtml: Icon::GroupedItems->html(),
                        innerHtml: '<span class="title-tag-source-count">' . $byOrigin[$origin] . '</span>'
                            . $hoverPanel('', $originLabel . ' tags'),
                        attributes: [
                            'data-title-tag-hover' => '',
                            'data-title-tag-source' => $origin,
                            'data-title-tag-count' => (string) $byOrigin[$origin],
                            'hidden' => '',
                            'tabindex' => '0',
                            'role' => 'button',
                            'aria-expanded' => 'false',
                            'aria-label' => 'Show ' . $byOrigin[$origin] . ' ' . $originLabel . ' tags',
                        ],
                    );
                    ?>
                    <?= $sourceChipHtml ?>
                <?php endif; ?>
                <?= $chip($effectiveTag, $grouped ? $origin : null, $index >= $limit) ?>
            <?php endforeach; ?>
            <?php
            // title-tag-fit.js recounts this chip and fills its panel with the hidden tags.
            $overflowAttributes = [
                'data-title-tag-hover' => '',
                'data-title-tag-overflow' => '',
                'hidden' => '',
                'tabindex' => '0',
                'role' => 'button',
                'aria-expanded' => 'false',
                'aria-label' => 'Show ' . CountFormatter::withNoun($folded, 'more title tag', 'more title tags'),
            ];
            if ($folded > 0) {
                unset($overflowAttributes['hidden']);
            }
            $overflowChipHtml = TitleTagChip::plain(
                '+' . $folded,
                extraClass: 'title-tag-overflow',
                innerHtml: $hoverPanel('', 'More title tags'),
                attributes: $overflowAttributes,
            );
            ?>
            <?= $overflowChipHtml ?>
        <?php endif; ?>
    </div>

<?php else: ?>
    <?php
    // The body-mounted dialog keeps the editor outside the detail panel's overflow clip.
    $editorOptions = [];
    foreach ($assignableTags as $assignableTag) {
        $editorOptions[] = [
            'id' => $assignableTag->id,
            'label' => $assignableTag->label,
            'color' => $assignableTag->color ?? '',
            'icon' => $assignableTag->icon ?? '',
        ];
    }
    $offeredIds = array_column($editorOptions, 'id');
    $editorLocked = [];
    foreach ($effectiveTags as $effectiveTag) {
        if ($effectiveTag->hasManualAssignment) {
            continue;
        }
        $ruleId = 0;
        foreach ($effectiveTag->sources as $source) {
            [$sourceType, $sourceKey] = array_pad(explode(':', $source, 2), 2, '');
            if ($sourceType === 'rule' && (int) $sourceKey > 0) {
                $ruleId = (int) $sourceKey;
                break;
            }
        }
        // A tag that only links of the app sections own shows there. Any other owner, such as
        // a link of a connection with no section, keeps it here as a locked token.
        $shownInApps = $ruleId === 0;
        foreach ($effectiveTag->sources as $source) {
            if (!str_starts_with($source, 'integration:mapping:')
                || !in_array((int) substr($source, strlen('integration:mapping:')), $appEditor['mapping_ids'], true)) {
                $shownInApps = false;
            }
        }
        if ($shownInApps) {
            continue;
        }
        // A locked token still has to render as its own chip, and an automatic tag
        // is not necessarily assignable (it can be archived), so its appearance is
        // carried alongside rather than looked up in the offer list.
        if (!in_array($effectiveTag->tag->id, $offeredIds, true)) {
            $editorOptions[] = [
                'id' => $effectiveTag->tag->id,
                'label' => $effectiveTag->tag->label,
                'color' => $effectiveTag->tag->color ?? '',
                'icon' => $effectiveTag->tag->icon ?? '',
            ];
        }
        // The origin picks the token's section in the editor, and null puts a tag several
        // sources assign in a section of its own.
        $origin = $effectiveTag->automaticOrigin();
        $editorLocked[] = [
            'id' => $effectiveTag->tag->id,
            'reason' => $sourceLabel($effectiveTag),
            'rule_id' => $ruleId,
            'origin' => $origin,
            'origin_label' => $origin === null || $origin === 'rule' ? '' : ConnectionTypeCatalog::label($origin),
        ];
    }
    $art = ($art ?? null) instanceof ModalArt ? $art : null;
    $editorConfig = [
        'name' => 'tag_ids[]',
        'options' => $editorOptions,
        'selected' => array_map('intval', array_keys($manualIds)),
        'locked' => $editorLocked,
        'exclude_url' => '/ui/title/' . $mediaTitleId . '/tags/exclude-rule' . ($fileView ? '?file_view=1' : ''),
        'target' => '#title-tags-' . $mediaTitleId,
        'csrf' => $csrfToken,
        'connections' => $appEditor['connections'],
        'results' => $appEditor['results'],
        'hide_url' => '/ui/title/' . $mediaTitleId . '/tags/hide?edit=1' . ($fileView ? '&file_view=1' : ''),
        'show_url' => '/ui/title/' . $mediaTitleId . '/tags/show?edit=1' . ($fileView ? '&file_view=1' : ''),
        'dialog_target' => '#title-tag-dialog-mount',
    ];
    ?>
    <div class="modal-backdrop title-tag-dialog-backdrop" data-title-tag-dialog>
        <div class="modal-content modal-size--sm" role="dialog" aria-modal="true"
             aria-labelledby="title-tag-dialog-heading">
            <?php if ($art !== null): ?>
                <?php
                $artTitleHtml = ModalChrome::title('Edit Title Tags', Icon::TitleTags, id: 'title-tag-dialog-heading');
                $artActionsHtml = ModalChrome::help(HelpDialog::EditTitleTags, $helpTopics ?? null) . ModalChrome::close(attributes: ['data-title-tag-dialog-close' => true]);
                require __DIR__ . '/../modal-art-header.php';
                ?>
            <?php else: ?>
                <div class="modal-header">
                    <div class="modal-header__main modal-header__main--icon">
                        <?= ModalChrome::titleIcon(Icon::TitleTags) ?>
                        <?= ModalChrome::title('Edit Title Tags', id: 'title-tag-dialog-heading') ?>
                        <?php /* Only in file view, where "this" is ambiguous. */ ?>
                        <?php if ($fileView): ?>
                            <p class="modal-header__subtitle">Applies to the whole title, not only this file.</p>
                        <?php endif; ?>
                    </div>
                    <?= ModalChrome::help(HelpDialog::EditTitleTags, $helpTopics ?? null) ?>
                    <?= ModalChrome::close(attributes: ['data-title-tag-dialog-close' => true]) ?>
                </div>
            <?php endif; ?>

            <form class="modal-form title-tag-editor-form"
                  hx-post="/ui/title/<?= $mediaTitleId ?>/tags/save<?= $fileView ? '?file_view=1' : '' ?>"
                  hx-target="#title-tags-<?= $mediaTitleId ?>"
                  hx-swap="outerHTML"
                  method="post" data-commit-when-changed>
                <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                <?php
                // An archived tag can no longer be picked, but a title already
                // carrying one keeps it, so it is re-posted and saving does not
                // strip an assignment the editor never offered.
                foreach ($effectiveTags as $effectiveTag):
                    ?>
                    <?php if ($effectiveTag->hasManualAssignment && $effectiveTag->tag->isArchived): ?>
                        <input type="hidden" name="tag_ids[]" value="<?= (int) $effectiveTag->tag->id ?>">
                    <?php endif; ?>
                <?php endforeach; ?>

                <div class="modal-body modal-form-grid">
                    <?php /* The plain header says it, and the artwork header has no line for it. */ ?>
                    <?php if ($art !== null && $fileView): ?>
                        <p class="field-help modal-form-row--full">Applies to the whole title, not only this file.</p>
                    <?php endif; ?>
                    <div class="modal-form-row modal-form-row--full">
                        <?php foreach ($appEditor['results'] as $resultLine): ?>
                            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['role' => 'status', 'data-app-tag-result' => true], extra: 'title-tag-editor-result') ?>
                                <div class="callout-body">
                                    <p><?= ViewEscape::escape($resultLine['text']) ?></p>
                                    <?php /** @var list<array{mapping_id: int, warnings: list<string>}> $hideChoices */
                                    $hideChoices = $resultLine['hide']; ?>
                                    <?php foreach ($hideChoices as $hideChoice): ?>
                                        <?php foreach ($hideChoice['warnings'] as $warning): ?>
                                            <p><?= ViewEscape::escape($warning) ?></p>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                    <p class="title-tag-editor-result-actions">
                                        <?php foreach ($hideChoices as $hideChoice): ?>
                                            <button type="button" class="btn btn--link" data-app-tag-hide="<?= ViewEscape::escape($hideChoice['mapping_id']) ?>">Hide on This Title</button>
                                        <?php endforeach; ?>
                                        <?php if ($resultLine['settings_url'] !== ''): ?>
                                            <a class="reference-link" href="<?= ViewEscape::escape($resultLine['settings_url']) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape($tagSettingsLink($resultLine['connection_id'])) ?></a>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            <?= Callout::close() ?>
                        <?php endforeach; ?>
                        <?php /* The picker's own input is the search; a second box would be a second one. */ ?>
                        <div class="title-tag-editor-add">
                            <div id="title-tag-editor-picker"></div>
                            <button class="btn btn--sm" type="button" data-ttag-new-tag>
                                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i>
                                New Tag
                            </button>
                        </div>
                        <?php if ($assignableTags === [] && $editorLocked === []): ?>
                            <?= EmptyState::html(
                                'No tags yet',
                                'Create one here, then it will be selected for this title automatically.',
                                Icon::TitleTags,
                                attributes: ['data-title-tag-empty' => true],
                            ) ?>
                        <?php endif; ?>
                        <?php /* tag-token-picker.js draws the sections of your tags and a rule's here. */ ?>
                        <div class="title-tag-editor-sources" data-title-tag-sources></div>
                    </div>
                    <?php foreach ($appEditor['connections'] as $appSection): ?>
                        <?php /* title-tag-modal.js builds the picker and the staged changes into the empty hosts. */ ?>
                        <div class="modal-form-row modal-form-row--full" data-app-tag-section="<?= ViewEscape::escape($appSection['connection_id']) ?>">
                            <div class="title-tag-editor-section">
                                <div class="title-tag-editor-source-head">
                                    <?= ServiceMark::html($appSection['type'], 'sm') ?>
                                    <span class="title-tag-editor-source-title">From <?= ViewEscape::escape($appSection['name']) ?></span>
                                    <span class="title-tag-editor-source-count" data-app-tag-count><?= count($appSection['current_tags']) ?></span>
                                </div>
                                <div data-app-tag-picker="<?= ViewEscape::escape($appSection['connection_id']) ?>"></div>
                                <div class="title-tag-editor-changes" data-app-tag-warnings></div>
                                <?= InlineStatus::html('', small: true, attributes: ['role' => 'alert', 'data-app-tag-status' => true]) ?>
                                <?php /** @var list<array{operation: string, remote_key: string, message: string, copy?: bool}> $refusedPushes */
                                $refusedPushes = $appSection['refused_pushes']; ?>
                                <?php foreach ($refusedPushes as $refusedPush): ?>
                                    <div class="title-tag-editor-refused">
                                        <?= InlineStatus::html($refusedPush['message'], StatusTone::Warning, small: true) ?>
                                        <?php if ($refusedPush['operation'] === 'add' && !($refusedPush['copy'] ?? false)): ?>
                                            <button type="button" class="btn btn--link" data-app-tag-readd="<?= ViewEscape::escape($refusedPush['remote_key']) ?>">Add Again</button>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <p class="title-tag-editor-note">
                                    <?= ViewEscape::escape($appSection['note']) ?>
                                </p>
                                <?php if ($appSection['settings_url'] !== ''): ?>
                                    <p class="title-tag-editor-settings-link"><a class="reference-link" href="<?= ViewEscape::escape($appSection['settings_url']) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape($tagSettingsLink($appSection['connection_id'])) ?></a></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php /* tag-token-picker.js draws an app's locked tags and the ones several sources assign here, after the app sections. */ ?>
                    <div class="modal-form-row modal-form-row--full title-tag-editor-later" data-title-tag-sources-after></div>
                </div>
                <?php // Copied from the island feeds: all four JSON_HEX_* flags, so a
                      // tag label can never close this script block.?>
                <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="title-tag-editor-config"><?= ViewEscape::jsonElement($editorConfig) ?></script>

                <div class="modal-footer">
                    <?= InlineStatus::html('', small: true, attributes: ['role' => 'alert', 'data-title-tag-save-status' => true]) ?>
                    <button class="btn btn--ghost" type="button" data-title-tag-dialog-close>Cancel</button>
                    <button class="btn btn--primary" type="submit" disabled>
                        <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i>
                        Save Tags
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
