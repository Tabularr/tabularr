<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SubtitleManager\SubtitleAction;
use App\Web\Services\SubtitleManager\SubtitleTree;

/**
 * The Edit Subtitles modal, step 1: the tree of files and subtitles, and the preview column.
 *
 * It renders into `#ctx-dialog-anchor` on the shared modal shell. `data-scope` is the query
 * string that names what the modal was opened on, and every request the modal makes carries
 * it. The preview column is a contract with `GET /partials/subtitles/preview`: this view owns
 * the column and its rail, and the preview partial owns everything inside
 * `#subtitle-preview`. Step 2 loads `POST /partials/subtitles/step/{action}` into the three
 * `data-step-slot` regions and hides every `data-step1` region meanwhile, so Back finds step 1
 * as it was left. See docs/SUBTITLE_MANAGER.md "Front end".
 *
 * @var string $scopeQuery
 * @var bool $singleVideo
 * @var SubtitleTree $tree
 * @var array{external: bool, embedded: bool, image_based: bool, preview_collapsed: bool, auto_scroll: bool, language: string, columns: list<string>, video_size: string, cover_video_size: string} $viewState
 * @var string $actionIconHtml An action button's icon, from `SubtitleAction::iconHtml()`.
 * @var array{newSubtitleId: int, alerts: list<\App\Web\Presenters\NewSubtitleAlert>, steps: list<string>, reason: string, state: string, waiting: bool, stillInSync: bool, done: string, syncSpeed: string, syncOffset: int|null, manager: string, offersReject: bool, offersResync: bool, request: string, refusal: string, walk?: list<int>, walkAlerts?: list<array{id: int, steps: array<string, list<string>>}>, left?: int, total?: int}|null $newSubtitleStrip
 * @var array{steps: list<int>, sources: array<int, string>, checked: list<string>}|null $newSubtitleWalk
 *      The values of the strip of the New Subtitles row the dialog opened from, or null.
 * @var string $openSpeed The Basic Sync speed the dialog opens Basic Sync with, or empty to open on the tree.
 * @var int|null $openOffset The Basic Sync offset in milliseconds the dialog opens Basic Sync with, or null.
 * @var string $openStep The step the dialog opens on, which a click on an alert of New Subtitles names, or empty.
 * @var array<string, mixed> $openOptions The options the step opens with, which only Text errors names for Fix, or none.
 * @var array<string, string> $openLabelValues The values Label's row of the strip's subtitle opens with, or none.
 * @var int $replacesStaged The staged output the dialog was opened from, which the run Apply starts replaces, or 0.
 * @var bool $conversionsWait Whether a video Edit Tracks converts waits in Staged Files. Embed Subtitles stages nothing.
 */

/** @var string $scopeQuery */
/** @var bool $singleVideo */
/** @var SubtitleTree $tree */
/** @var array{external: bool, embedded: bool, image_based: bool, preview_collapsed: bool, auto_scroll: bool, language: string, columns: list<string>, video_size: string, cover_video_size: string} $viewState */
$outOfBand = false;
$collapsed = $viewState['preview_collapsed'];
?>
<div class="modal-backdrop" data-modal-dismiss="dismissCtxDialog">
    <div class="modal-content modal-size--wide modal-size--tall sm-modal" role="dialog" aria-modal="true"
         aria-labelledby="subtitle-manager-title"
         id="subtitle-manager"
         data-scope="<?= ViewEscape::escape($scopeQuery) ?>"
         data-video-size="<?= ViewEscape::escape($viewState['video_size']) ?>"
         data-cover-video-size="<?= ViewEscape::escape($viewState['cover_video_size']) ?>"
         data-auto-scroll="<?= $viewState['auto_scroll'] ? '1' : '0' ?>"
         <?= is_string($openSpeed ?? null) && $openSpeed !== '' ? 'data-open-speed="' . ViewEscape::escape($openSpeed) . '"' : '' ?>
         <?= is_int($openOffset ?? null) ? 'data-open-offset="' . ViewEscape::escape((string) $openOffset) . '"' : '' ?>
         <?= is_string($openStep ?? null) && $openStep !== '' ? 'data-open-step="' . ViewEscape::escape($openStep) . '"' : '' ?>
         <?= is_array($openOptions ?? null) && $openOptions !== [] ? 'data-open-options="' . ViewEscape::jsonAttribute($openOptions) . '"' : '' ?>
         <?= is_array($openLabelValues ?? null) && $openLabelValues !== [] ? 'data-open-label-values="' . ViewEscape::jsonAttribute($openLabelValues) . '"' : '' ?>
         <?= ($conversionsWait ?? false) ? 'data-conversions-wait="1"' : '' ?>
         <?= is_int($replacesStaged ?? null) && $replacesStaged > 0 ? 'data-replaces-staged="' . ViewEscape::escape((string) $replacesStaged) . '"' : '' ?>
         data-on-mount="subtitles.mount">
        <div class="modal-header">
            <?= ModalChrome::titleIcon(Icon::EditSubtitles) ?>
            <div class="sm-heading" data-step1>
                <div class="sm-title-line">
                    <?= ModalChrome::title('Edit Subtitles', id: 'subtitle-manager-title') ?>
                    <?= Badge::html($tree->summary(), attributes: ['id' => 'subtitle-manager-count']) ?>
                </div>
                <div class="sm-status" data-subtitle-status aria-live="polite">Nothing selected</div>
            </div>
            <div class="sm-heading" data-step-slot="header" hidden></div>
            <?= ModalChrome::help(HelpDialog::EditSubtitles, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss']) ?>
        </div>
        <div class="modal-body modal-body--flush sm-body<?= $collapsed ? ' is-preview-collapsed' : '' ?>" data-subtitle-body data-step1>
            <div class="sm-tree-pane">
                <?= ($libraryReadOnly ?? false) ? LibraryAccessLink::callout('the actions that change files are off', extra: 'sm-access-notice') : '' ?>
                <div class="drop-zone drop-zone--sm sm-drop" data-subtitle-drop>
                    <?= Icon::SubtitleReceived->html() ?>
                    <span>
                        Drop subtitle files here or
                        <label class="sm-browse" for="subtitle-received-files">browse</label>.
                        <?= $singleVideo ? 'They are matched to this video.' : 'Each is matched to a video by its S01E04 number or its name.' ?>
                    </span>
                    <input type="file" class="sm-file-input" id="subtitle-received-files" multiple
                           accept=".srt,.ass,.ssa,.vtt" aria-label="Choose subtitle files"
                           data-subtitle-file-input data-action-change="subtitles.received">
                </div>
                <div class="sm-tree-region" id="subtitle-tree-region">
                    <?php include __DIR__ . '/subtitle-manager-tree.php'; ?>
                </div>
                <div class="sm-received" data-subtitle-received hidden></div>
                <div class="sm-select-bar">
                    <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::SubtitlesSelect)): ?>
                        <?= Callout::open(CalloutTone::Guide, Icon::Guide, small: true, attributes: ['data-subtitle-select-hint' => true], extra: 'sm-select-hint', tip: HelpTip::SubtitlesSelect) ?> <span>To use an action, select a subtitle with its checkbox or a language chip beside a video. <?= ViewEscape::escape(CommandKey::current()->label()) ?>-click a track row to select it.</span><?= Callout::close() ?>
                    <?php endif; ?>
                    <div class="sm-select-actions">
                        <span class="sm-sum" data-subtitle-sum>Nothing selected</span>
                        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.clear" disabled>Clear</button>
                        <span class="sm-spacer"></span>
                        <?php foreach (SubtitleAction::cases() as $action):
                            if ($action->inMoreMenu()) {
                                continue;
                            }
                            $actionIconHtml = $action->iconHtml();
                            ?>
                            <button type="button" class="btn btn--xs sm-action" disabled
                                    data-subtitle-action="<?= ViewEscape::escape($action->value) ?>"
                                    data-label="<?= ViewEscape::escape($action->label()) ?>"
                                    data-verb="<?= ViewEscape::escape($action->pastParticiple()) ?>"
                                    data-step-ready="<?= $action->hasStep() ? '1' : '0' ?>"
                                    data-action="subtitles.run-action"
                                    data-tooltip="Select subtitles first"><?= $actionIconHtml ?> <?= ViewEscape::escape($action->label()) ?><?= Badge::html('', BadgeTone::Warning, small: true, mono: true, attributes: ['data-subtitle-part' => true, 'hidden' => true]) ?></button>
                        <?php endforeach; ?>
                        <span class="sm-bar-more">
                            <button type="button" class="btn btn--xs btn--ghost" aria-haspopup="menu" aria-expanded="false" disabled
                                    data-subtitle-more data-action="subtitles.open-bar-more">More <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
                            <span class="menu menu--sm menu--end sm-menu" role="menu" aria-label="More actions" hidden>
                                <?php foreach (SubtitleAction::cases() as $action):
                                    if (!$action->inMoreMenu()) {
                                        continue;
                                    }
                                    $actionIconHtml = $action->iconHtml();
                                    ?>
                                    <button type="button" class="menu-item<?= $action->isDestructive() ? ' menu-item--danger' : '' ?>" role="menuitem" disabled
                                            data-subtitle-action="<?= ViewEscape::escape($action->value) ?>"
                                            data-label="<?= ViewEscape::escape($action->label()) ?>"
                                            data-verb="<?= ViewEscape::escape($action->pastParticiple()) ?>"
                                            data-step-ready="<?= $action->hasStep() ? '1' : '0' ?>"
                                            data-action="subtitles.run-action"
                                            data-tooltip="Select subtitles first"><?= $actionIconHtml ?> <span class="menu-item-label"><?= ViewEscape::escape($action->label()) ?></span> <?= Badge::html('', BadgeTone::Warning, small: true, mono: true, attributes: ['data-subtitle-part' => true, 'hidden' => true]) ?></button>
                                <?php endforeach; ?>
                            </span>
                        </span>
                    </div>
                </div>
            </div>
            <section class="sm-preview" aria-label="Preview" data-subtitle-preview>
                <div class="sm-preview-rail">
                    <button type="button" class="btn btn--xs btn--icon btn--ghost" data-tooltip="Show the preview" aria-label="Show the preview"
                            data-action="subtitles.toggle-preview"><?= Icon::ColumnShow->html() ?></button>
                    <span class="sm-preview-rail-label">Preview</span>
                </div>
                <div class="sm-preview-body" id="subtitle-preview" data-preview-url="/partials/subtitles/preview">
                    <?php include __DIR__ . '/_subtitle-preview-empty.php'; ?>
                </div>
                <template data-subtitle-preview-empty><?php include __DIR__ . '/_subtitle-preview-empty.php'; ?></template>
            </section>
        </div>
        <div class="modal-body modal-body--flush sm-step-body" id="subtitle-step" data-step-slot="body" hidden></div>
        <?php if (is_array($newSubtitleStrip ?? null)): ?>
            <?php
            // Opened from a New Subtitles row, the footer holds the row's strip, whose buttons are
            // the dialog's actions, and no Close, because the X at the top closes the dialog. The
            // note waits hidden until it has something to say, such as a refreshed list.
            ?>
            <div class="modal-footer" data-step1>
                <div class="sm-foot-strip">
                    <?php
                    // The strip draws in a closure of its own, so its variables never meet the dialog's.
                    (static function (int $newSubtitleId, array $alerts, string $reason, string $state, bool $waiting, bool $stillInSync, string $done, string $syncSpeed, ?int $syncOffset, string $manager, bool $offersReject, bool $offersResync, string $request, string $refusal, array $walk = [], int $left = 1, int $total = 1, int $missing = 0, mixed $helpTopics = null, array $steps = [], array $walkAlerts = []): void {
                        require __DIR__ . '/new-subtitles-strip.php';
                    })(...$newSubtitleStrip, helpTopics: $helpTopics ?? null);
                    // The walk Checked moves through, with the tree row of each step and the rows
                    // already checked, and the label each checked row of the tree carries, which is
                    // the Checked badge the page's own checked rows show.
                    ?>
                    <?php if (is_array($newSubtitleWalk ?? null)): ?>
                        <div hidden data-new-subtitle-walk="<?= ViewEscape::escape((string) Json::encodeValue($newSubtitleWalk)) ?>"></div>
                        <template data-checked-label><?= Badge::html('Checked', BadgeTone::Success, small: true) ?></template>
                    <?php endif; ?>
                    <?php
                    // The note sits above the strip's buttons. While a task the dialog started runs,
                    // it is a bar that says so, with Refresh at its end.
                    ?>
                    <div class="sm-foot-strip-note">
                        <span class="sm-foot-note" data-subtitle-note hidden><?= Icon::StatusInfo->html() ?> <span data-subtitle-note-text></span><button type="button" class="btn btn--ghost btn--sm" data-recheck="subtitle-tree" data-action="subtitles.refresh" data-subtitle-refresh hidden><i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh</button></span>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="modal-footer modal-footer--split" data-step1>
                <span class="sm-foot-note" data-subtitle-note><?= Icon::StatusInfo->html() ?> <span data-subtitle-note-text>Nothing is written until you apply an action.</span><button type="button" class="btn btn--ghost btn--sm" data-recheck="subtitle-tree" data-action="subtitles.refresh" data-subtitle-refresh hidden><i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh</button></span>
                <div class="modal-footer__actions">
                    <button type="button" class="btn btn--ghost" data-action="ctx.dismiss">Close</button>
                </div>
            </div>
        <?php endif; ?>
        <div class="modal-footer modal-footer--split" data-step-slot="footer" hidden></div>
    </div>
</div>
