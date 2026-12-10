<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TitleTagFileScope;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ExtensionListField;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The workspace, rule, policy, export and import dialogs of Settings → Title Tags.
 *
 * Each form posts to its own endpoint with the open pane's state and answers with that
 * pane, and the nav and the cards out of band. `data-ttag-modal-form` tells
 * `settings-title-tags-dialogs.js` to close the dialog on success and show the reason in
 * its footer on failure. The tags and presets a dialog picks from are read from
 * `/ui/tags/options` when it opens, so a tag made a moment ago is offered.
 *
 * Every dialog below obeys two shell rules:
 *
 *  1. The <form> is the flex child of .modal-content and wraps both .modal-body
 *     and .modal-footer (`.modal-form`). That pins the title header and the save
 *     row while the body between them scrolls. A footer left as a sibling of the
 *     body still pins, because the shell handles that too, but only the form
 *     shape lets the submit button live inside its own form.
 *  2. The body is a `.modal-form-grid`: label in a fixed left column, control on
 *     the right. It roughly halves a dialog's height, which decides whether a
 *     short window has to scroll.
 *
 * @param string $csrfToken Raw CSRF token; this file escapes it.
 */

/** @var string $csrfToken */
$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
?>

<?php /* Tag workspace */ ?>
<div id="ttag-workspace-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="ttag-workspace-modal-title">
        <div class="modal-header">
            <?= ModalChrome::title('Workspace', id: 'ttag-workspace-modal-title') ?>
            <?= ModalChrome::help(HelpDialog::TagWorkspace, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
        </div>
        <form id="ttag-workspace-form" class="modal-form" data-ttag-modal-form
              hx-post="/ui/tags/workspace/save"
              hx-target="#ttag-pane"
              hx-swap="outerHTML"
              hx-include="#ttag-pane-state, #ttag-pane-search" method="post">
            <div class="modal-body modal-form-grid">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
                <input type="hidden" name="tag_key" id="ttag-workspace-tag-key" value="">
                <input type="hidden" name="workspace_id" id="ttag-workspace-id" value="">

                <div class="field modal-form-row">
                    <label for="ttag-workspace-name">Name</label>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-workspace-name" name="name" maxlength="120" required>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <label for="ttag-workspace-column-input">Columns</label>
                    <div class="modal-form-control">
                        <div id="ttag-workspace-column" data-combo="<?= ViewEscape::jsonAttribute([
                            'name'    => 'column_preset_id',
                            'options' => [['value' => '', 'label' => 'Current Columns']],
                            'value'   => '',
                        ]) ?>"></div>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <label for="ttag-workspace-view-input">View</label>
                    <div class="modal-form-control">
                        <div id="ttag-workspace-view" data-combo="<?= ViewEscape::jsonAttribute([
                            'name'    => 'workspace_view',
                            'options' => array_map(
                                static fn(string $view, string $label): array => ['value' => $view, 'label' => $label],
                                array_keys(MediaControlRegistry::VIEWS),
                                MediaControlRegistry::VIEWS,
                            ),
                            'value'   => 'flat',
                        ]) ?>"></div>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <span class="modal-form-label">Style Presets</span>
                    <div class="modal-form-control">
                        <div class="ttag-check-list" id="ttag-workspace-styles"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit">
                    <i class="<?= Icon::Workspace->classes() ?>"></i>
                    Save Workspace
                </button>
            </div>
        </form>
    </div>
</div>

<?php /* Auto Tagging rule */ ?>
<?php
/*
 * Built on the builders' frame: the header panel holds Start From, Name and Enabled on one
 * line, as a builder holds its preset and name, and the body reads in the order a rule is
 * thought through: the filter, the tags it applies, then its options. `--builder`, not a
 * bespoke width, because modal-resize.js only serves the shell's declared sizes.
 */
?>
<div id="ttag-rule-modal" class="modal-backdrop shared-builder-modal" hidden>
    <div class="modal-content modal-size--builder shared-builder-modal-dialog"
         role="dialog" aria-modal="true" aria-labelledby="ttag-rule-modal-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('New Auto Tagging Rule', Icon::AutomaticRule, 'ttag-rule-modal-title') ?>
            </div>
            <div class="modal-header__actions">
                <?= ModalChrome::help(HelpDialog::TagRule, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
            </div>
        </div>
        <form id="ttag-rule-form" class="modal-form" data-ttag-modal-form
              hx-post="/ui/tags/rules/save"
              hx-target="#ttag-pane"
              hx-swap="outerHTML"
              hx-include="#ttag-pane-state, #ttag-pane-search" method="post">
            <div class="modal-body modal-body--scrollable shared-builder-body">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
                <input type="hidden" name="id" id="ttag-rule-id" value="">

                <div class="field-group shared-builder-header-panel">
                    <div class="shared-builder-header-row shared-builder-header-row--preset">
                        <div class="shared-builder-header-main">
                            <?php // A new rule can start from a starter, which fills the fields below and makes nothing until Save.?>
                            <label class="shared-builder-field-label" for="ttag-rule-starter-input" data-ttag-rule-new-only>Start From</label>
                            <div id="ttag-rule-starter" data-ttag-rule-new-only data-action-change="ttag-rule.starter" data-combo="<?= ViewEscape::jsonAttribute([
                                'name'      => 'starter',
                                'options'   => [['value' => '', 'label' => 'Empty Rule']],
                                'value'     => '',
                                'className' => 'shared-builder-preset-select',
                            ]) ?>"></div>
                            <label class="shared-builder-field-label" for="ttag-rule-name">Name</label>
                            <input type="text" id="ttag-rule-name" name="name" class="control control--sm" maxlength="120" required autocomplete="off">
                        </div>
                        <div class="shared-builder-header-field">
                            <label class="shared-builder-field-label" for="ttag-rule-enabled">Enabled</label>
                            <?= ToggleSwitch::html(
                                true,
                                ['id' => 'ttag-rule-enabled', 'data-action-change' => 'settings.toggle'],
                                small: true,
                                hidden: ['id' => 'ttag-rule-enabled-hidden', 'name' => 'enabled', 'value' => '1'],
                            ) ?>
                        </div>
                    </div>
                </div>

                <?php
                /*
                 * The rule as one sentence: which of a title's files decide it, which files the rule
                 * looks at, and what happens when a title stops matching. The two choices read as
                 * words of the sentence, so each names itself to a screen reader with ariaLabel.
                 * The script fills File Extensions as the dialog opens: @video for a new rule, a
                 * rule's own, or a starter's.
                 */
                ?>
                <div class="ttag-rule-sentence" role="group" aria-label="What the rule does">
                    <span class="ttag-rule-sentence-words">Tag a title when</span>
                    <div id="ttag-rule-file-match" class="ttag-rule-sentence-choice ttag-rule-sentence-choice--files" data-combo="<?= ViewEscape::jsonAttribute([
                        'name'      => 'file_match_mode',
                        'ariaLabel' => 'Files',
                        'options'   => [
                            ['value' => 'any_file', 'label' => 'any file'],
                            ['value' => 'every_file', 'label' => 'every file'],
                            ['value' => 'no_file', 'label' => 'no file'],
                        ],
                        'value'     => 'any_file',
                    ]) ?>"></div>
                    <span class="ttag-rule-sentence-words">among its</span>
                    <?= ExtensionListField::html(
                        id: 'ttag-rule-file-extensions',
                        class: 'ttag-rule-file-extensions',
                        name: 'file_extensions',
                        value: TitleTagFileScope::NEW_RULE,
                        label: 'File Extensions, the extensions of the files the rule looks at',
                    ) ?>
                    <span class="ttag-rule-sentence-words">files meets the conditions, and</span>
                    <div id="ttag-rule-assignment" class="ttag-rule-sentence-choice ttag-rule-sentence-choice--assignment" data-combo="<?= ViewEscape::jsonAttribute([
                        'name'      => 'assignment_mode',
                        'ariaLabel' => 'Assignment',
                        'options'   => [
                            ['value' => 'add_only', 'label' => 'leave the tag on'],
                            ['value' => 'maintain', 'label' => 'take the tag off again'],
                        ],
                        'value'     => 'add_only',
                    ]) ?>"></div>
                    <span class="ttag-rule-sentence-words">when it stops.</span>
                </div>
                <p class="ttag-rule-sentence-help">Only the files with these extensions or extension groups count, such as mkv or @video, so a cover image or a subtitle file beside a video neither tags a title nor leaves it undecided. Left empty, the rule looks at every file.</p>

                <?php
                /*
                 * Not a `.field`. forms.css styles every control inside one
                 * (`.field :is(input:not([type=checkbox], [type=radio]), …)`, which
                 * out-specifies both `.combobox-input` and
                 * `.token-field-text`), so wrapping the shared condition
                 * builder in a field repaints its internals: the token input's inner
                 * <input> grows its own border and background, drawing a second box
                 * inside the token box, and every control in the row jumps from the
                 * builder's dense 30px to the standard 34px field height. The builder
                 * is a composite widget that owns its own controls, and it keeps the
                 * dialog's whole width.
                 */
                ?>
                <div class="ttag-rule-conditions">
                    <div class="ttag-rule-conditions-heading">
                        <span class="ttag-rule-part-label">Conditions</span>
                        <button type="button" class="btn btn--sm btn--ghost" id="ttag-rule-json-toggle"
                                aria-pressed="false">
                            Edit as JSON
                        </button>
                    </div>
                    <div id="ttag-rule-conditions-builder" class="shared-builder-fold" aria-label="Filter conditions">
                        <div class="condition-col-headers shared-builder-col-headers">
                            <span></span>
                            <span>Column</span>
                            <span>Track</span>
                            <span>Operator</span>
                            <span>Value</span>
                            <span>And/Or</span>
                            <span></span>
                        </div>
                        <div id="ttag-rule-conditions-rows"
                             class="condition-rows shared-builder-rows"></div>
                    </div>
                    <textarea id="ttag-rule-conditions" name="conditions_json" rows="10" spellcheck="false" data-commit-json
                              class="control control--mono" aria-label="Filter conditions as JSON" hidden></textarea>
                </div>

                <?php // The result bar is always there: the last count, or what Preview Matches does before the first.?>
                <div class="ttag-rule-result">
                    <p id="ttag-rule-result-summary" class="ttag-rule-result-summary" aria-live="polite"><?= OptionName::html('Preview Matches') ?> counts the titles this rule tags, and saves nothing.</p>
                    <button type="button" class="btn btn--sm" id="ttag-rule-preview-matches">
                        <i class="<?= Icon::Preview->classes() ?>" aria-hidden="true"></i>
                        Preview Matches
                    </button>
                </div>
                <?php // Preview Matches shows the rule's dry run here, the same dry run Preview in a rule's menu opens in a dialog.?>
                <div class="ttag-rule-preview-row" hidden>
                    <div id="ttag-rule-preview" class="ttag-row-slot" aria-live="polite"></div>
                </div>

                <div class="ttag-rule-band">
                    <section class="ttag-rule-panel" aria-labelledby="ttag-rule-tags-label">
                        <div class="ttag-rule-panel-head">
                            <span class="ttag-rule-part-label" id="ttag-rule-tags-label">Output Tags</span>
                            <span class="ttag-rule-panel-note">What this rule gives each title it matches.</span>
                        </div>
                        <div id="ttag-rule-tags"></div>
                        <p id="ttag-rule-new-tag" class="field-help" role="status" hidden></p>
                        <p class="ttag-rule-panel-note">When you save, a tag taken off this list is removed from the titles this rule gave it to.</p>
                    </section>
                    <section class="ttag-rule-panel" aria-labelledby="ttag-rule-sends-label">
                        <div class="ttag-rule-panel-head">
                            <span class="ttag-rule-part-label" id="ttag-rule-sends-label">Send to Connections</span>
                            <span class="ttag-rule-panel-note">From the next <?= OptionName::html('Sync Title Tags') ?> run.</span>
                        </div>
                        <div id="ttag-rule-sends" aria-live="polite"></div>
                        <p class="ttag-rule-panel-note">A checked connection gets the tag on each title this rule tags. A tag added by the checked connection’s own auto tagging rule stays with that rule.</p>
                    </section>
                </div>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit">
                    <i class="<?= Icon::Save->classes() ?>"></i>
                    Save Rule
                </button>
            </div>
        </form>
    </div>
</div>

<?php /* Safety policy */ ?>
<div id="ttag-policy-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="ttag-policy-modal-title">
        <div class="modal-header">
            <?= ModalChrome::title('New Safety Policy', id: 'ttag-policy-modal-title') ?>
            <?= ModalChrome::help(HelpDialog::TagPolicy, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
        </div>
        <form id="ttag-policy-form" class="modal-form" data-ttag-modal-form
              hx-post="/ui/tags/policies/save"
              hx-target="#ttag-pane"
              hx-swap="outerHTML"
              hx-include="#ttag-pane-state, #ttag-pane-search" method="post">
            <div class="modal-body modal-form-grid">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
                <input type="hidden" name="id" id="ttag-policy-id" value="">

                <div class="field modal-form-row">
                    <label for="ttag-policy-name">Name</label>
                    <div class="modal-form-control">
                        <input type="text" id="ttag-policy-name" name="name" maxlength="120" required>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <label for="ttag-policy-type-input">Effect</label>
                    <div class="modal-form-control">
                        <div id="ttag-policy-type" data-combo="<?= ViewEscape::jsonAttribute([
                            'name'    => 'policy_type',
                            'options' => [
                                ['value' => 'protect_destructive', 'label' => 'Block Move to Trash'],
                                ['value' => 'block_mutation', 'label' => 'Block All File Mutations'],
                                ['value' => 'require_dry_run', 'label' => 'Require Dry Run for Mutations'],
                            ],
                            'value'   => 'protect_destructive',
                        ]) ?>"></div>
                        <p class="modal-form-desc">A run that names a protected file does not start. A run over a library skips the protected files and goes on with the rest.</p>
                    </div>
                </div>

                <div class="field modal-form-row">
                    <span class="modal-form-label">Protected Tags</span>
                    <div class="modal-form-control">
                        <div id="ttag-policy-tags"></div>
                    </div>
                </div>

                <div class="field modal-form-row modal-form-row--check modal-form-row--switch">
                    <span class="modal-form-label">Enabled</span>
                    <div class="modal-form-control field--inline-checks">
                        <?= ToggleSwitch::html(
                            true,
                            ['id' => 'ttag-policy-enabled', 'aria-label' => 'Enabled', 'data-action-change' => 'settings.toggle'],
                            hidden: ['id' => 'ttag-policy-enabled-hidden', 'name' => 'enabled', 'value' => '1'],
                        ) ?>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit">
                    <i class="<?= Icon::Save->classes() ?>"></i>
                    Save
                </button>
            </div>
        </form>
    </div>
</div>

<?php /* Export */ ?>
<?php
/*
 * Export is a dialog rather than a download link, for the same reason Import is
 * one: a file that lands in ~/Downloads without being shown gives no chance to
 * see what it carries, and this one carries more than the tags. The dialog shows
 * the payload, offers Copy and Download beside it, and lets the scope be narrowed
 * to individual tags.
 */
?>
<div id="ttag-export-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="ttag-export-modal-title">
        <div class="modal-header">
            <?= ModalChrome::title('Export Configuration', id: 'ttag-export-modal-title') ?>
            <?= ModalChrome::help(HelpDialog::ExportTagConfiguration, $helpTopics ?? null) ?>
            <?= ModalChrome::close('Close export configuration', ['data-ttag-close' => true]) ?>
        </div>
        <div class="modal-body modal-form-grid modal-form-grid--described">
            <div class="field modal-form-row">
                <div class="modal-form-key">
                    <span class="modal-form-label" id="ttag-export-scope-label">What to Export</span>
                    <p class="modal-form-desc">The tags a title carries are not exported.</p>
                </div>
                <div class="modal-form-control">
                    <div id="ttag-export-scope" data-combo="<?= ViewEscape::jsonAttribute([
                        'name'    => 'scope',
                        'options' => [
                            ['value' => 'all', 'label' => 'Everything'],
                            ['value' => 'selected', 'label' => 'Only the Tags I Pick'],
                        ],
                        'value'   => 'all',
                    ]) ?>"></div>
                </div>
            </div>

            <div class="field modal-form-row" id="ttag-export-tags-field" hidden>
                <div class="modal-form-key">
                    <span class="modal-form-label">Tags</span>
                    <p class="modal-form-desc">Each tag brings its group, its connection links, and every rule or policy that assigns or protects it. Connection sync settings and skipped connection tags come only with <?= OptionName::html('Everything') ?>.</p>
                </div>
                <div class="modal-form-control">
                    <div id="ttag-export-tags"></div>
                </div>
            </div>

            <div class="field modal-form-row modal-form-row--full">
                <label for="ttag-export-json">Export JSON</label>
                <textarea id="ttag-export-json" rows="12" readonly spellcheck="false"
                          class="control control--mono"></textarea>
            </div>
        </div>
        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
            <button class="btn btn--ghost" type="button" id="ttag-export-copy">
                <i class="<?= Icon::CopyAction->classes() ?>" aria-hidden="true"></i>
                Copy to Clipboard
            </button>
            <button class="btn btn--primary" type="button" id="ttag-export-download">
                <i class="<?= Icon::Download->classes() ?>"></i>
                Download File
            </button>
        </div>
    </div>
</div>

<?php /* Import */ ?>
<div id="ttag-import-modal" class="modal-backdrop" data-most-bytes="<?= ImportLimit::MOST_BYTES ?>" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="ttag-import-modal-title">
        <div class="modal-header">
            <?= ModalChrome::title('Import Configuration', id: 'ttag-import-modal-title') ?>
            <?= ModalChrome::help(HelpDialog::ImportTagConfiguration, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
        </div>
        <form id="ttag-import-form" class="modal-form" data-ttag-modal-form
              hx-post="/ui/tags/import"
              hx-target="#ttag-pane"
              hx-swap="outerHTML"
              hx-include="#ttag-pane-state, #ttag-pane-search" method="post">
            <div class="modal-body modal-form-grid">
                <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

                <div class="field modal-form-row">
                    <span class="modal-form-label">From a File</span>
                    <div class="modal-form-control control-file-row">
                        <button class="btn btn--sm" type="button" id="ttag-import-choose-file">
                            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                            Load from File…
                        </button>
                        <span class="field-help" id="ttag-import-file-name"></span>
                    </div>
                </div>

                <input type="file" id="ttag-import-file" accept="application/json,.json" hidden>

                <div class="field modal-form-row modal-form-row--full">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="ttag-import-json">Export JSON</label>
                        <p class="modal-form-desc">New tags are added, and a tag, group, rule, policy, or link already here stays as it is. A rule the file adds arrives turned off. A connection still on its default sync settings takes the file’s, Mode and Direction included, and its own schedule arrives turned off.</p>
                    </div>
                    <textarea id="ttag-import-json" name="config_json" rows="10" required spellcheck="false"
                              class="control control--mono"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit">
                    <i class="<?= Icon::Import->classes() ?>"></i>
                    Import
                </button>
            </div>
        </form>
    </div>
</div>

<?php /* Tag sets */ ?>
<?php
/*
 * A tag set's review is the one place an import is confirmed. It shows what the set adds, asks for
 * Use Yours or Rename for each name already here, and posts the set's text back, which the server reads
 * and checks again before it adds anything.
 */
?>
<div id="ttag-set-review-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="ttag-set-review-title">
        <div class="modal-header">
            <?= ModalChrome::title('Import Tag Set', id: 'ttag-set-review-title') ?>
            <?= ModalChrome::help(HelpDialog::ImportTagSet, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
        </div>
        <form id="ttag-set-review-form" class="modal-form" data-ttag-modal-form
              hx-post="/ui/tags/sets/import"
              hx-target="#ttag-pane"
              hx-swap="outerHTML" method="post">
            <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
            <input type="hidden" name="view" value="rules">
            <input type="hidden" name="set_json" id="ttag-set-review-json" value="">
            <input type="hidden" name="choices_json" id="ttag-set-review-choices" value="{}">
            <div class="modal-body ttag-set-review" id="ttag-set-review"></div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
                <button class="btn btn--primary" type="submit" id="ttag-set-review-add">
                    <i class="<?= Icon::Import->classes() ?>" aria-hidden="true"></i>
                    Add Tag Set
                </button>
            </div>
        </form>
    </div>
</div>

<div id="ttag-set-file-modal" class="modal-backdrop" data-most-bytes="<?= TagSetFile::MOST_BYTES ?>" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="ttag-set-file-title">
        <div class="modal-header">
            <?= ModalChrome::title('Import from File', id: 'ttag-set-file-title') ?>
            <?= ModalChrome::help(HelpDialog::ImportTagSetFile, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-ttag-close' => true]) ?>
        </div>
        <div class="modal-body modal-form-grid">
            <div class="field modal-form-row">
                <span class="modal-form-label">From a File</span>
                <div class="modal-form-control control-file-row">
                    <button class="btn btn--sm" type="button" id="ttag-set-file-choose">
                        <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                        Load from File…
                    </button>
                    <span class="field-help" id="ttag-set-file-name"></span>
                </div>
            </div>
            <input type="file" id="ttag-set-file-input" accept="application/json,.json" hidden>
            <div class="field modal-form-row modal-form-row--full">
                <div class="modal-form-key">
                    <label class="modal-form-label" for="ttag-set-file-json">Tag Set JSON</label>
                    <p class="modal-form-desc">Paste a tag set from presets.tabularr.com or from <?= OptionName::html('Export Tag Set') ?>. Review shows what it adds before anything is saved.</p>
                </div>
                <textarea id="ttag-set-file-json" rows="10" spellcheck="false" class="control control--mono"></textarea>
            </div>
        </div>
        <div class="modal-footer">
            <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
            <button class="btn btn--ghost" type="button" data-ttag-close>Cancel</button>
            <button class="btn btn--primary" type="button" id="ttag-set-file-review">Review</button>
        </div>
    </div>
</div>

<div id="ttag-set-export-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="ttag-set-export-title">
        <div class="modal-header">
            <?= ModalChrome::title('Export Tag Set', id: 'ttag-set-export-title') ?>
            <?= ModalChrome::help(HelpDialog::ExportTagSet, $helpTopics ?? null) ?>
            <?= ModalChrome::close('Close export tag set', ['data-ttag-close' => true]) ?>
        </div>
        <div class="modal-body modal-form-grid modal-form-grid--described">
            <div class="field modal-form-row">
                <div class="modal-form-key">
                    <label class="modal-form-label" for="ttag-set-export-name">Name</label>
                    <p class="modal-form-desc">What the set is called where others find it.</p>
                </div>
                <div class="modal-form-control">
                    <input id="ttag-set-export-name" class="control" type="text" maxlength="100" autocomplete="off" value="My Tag Set">
                </div>
            </div>
            <div class="field modal-form-row">
                <div class="modal-form-key">
                    <span class="modal-form-label">Rules</span>
                    <p class="modal-form-desc">Each rule brings the tags it gives. A rule that reads a library or the tags of this server is left out.</p>
                </div>
                <div class="modal-form-control">
                    <div id="ttag-set-export-rules" class="ttag-set-export-rules" role="group" aria-label="Rules"></div>
                </div>
            </div>
            <div class="field modal-form-row">
                <div class="modal-form-key">
                    <span class="modal-form-label">Tags</span>
                    <p class="modal-form-desc">More tags to carry with their groups, colors, icons, and <?= OptionName::html('Media Panel') ?> choices.</p>
                </div>
                <div class="modal-form-control">
                    <div id="ttag-set-export-tags"></div>
                </div>
            </div>
            <?= InlineStatus::html('', attributes: ['data-ttag-message' => true, 'role' => 'status', 'aria-live' => 'polite']) ?>
            <div id="ttag-set-export-notes" class="modal-form-row modal-form-row--full" hidden></div>
            <div class="field modal-form-row modal-form-row--full">
                <div class="modal-form-key">
                    <label class="modal-form-label" for="ttag-set-export-json">Tag Set JSON</label>
                    <p class="modal-form-desc">A set never holds a connection, a link or a send to a connection, a safety policy, or a library. Its rules arrive turned off wherever it is imported.</p>
                </div>
                <textarea id="ttag-set-export-json" rows="12" readonly spellcheck="false" class="control control--mono"></textarea>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn--ghost" type="button" data-action="preset-share.tag-set">
                <i class="<?= Icon::SharePreset->classes() ?>" aria-hidden="true"></i>
                Share…
            </button>
            <button class="btn btn--ghost" type="button" id="ttag-set-export-copy">
                <i class="<?= Icon::CopyAction->classes() ?>" aria-hidden="true"></i>
                Copy to Clipboard
            </button>
            <button class="btn btn--primary" type="button" id="ttag-set-export-download">
                <i class="<?= Icon::Download->classes() ?>"></i>
                Download File
            </button>
        </div>
    </div>
</div>
