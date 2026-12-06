<?php
declare(strict_types=1);

use App\Core\Utils\SettingsPath;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OpeningRuleText;
use App\Web\Presenters\ViewEscape;

/**
 * The rule dialog of Default Apps (#opening-rule-modal), which adds a rule and edits or deletes
 * one.
 *
 * `app/opening-rule-dialog` fills it from the row that opened it. The App row shows for One of
 * Your Apps, and In a Browser for a choice only the desktop app can carry out. Everything Else
 * keeps its files and has no Delete Rule. In a browser One of Your Apps is unavailable until a
 * rule names an app, because a browser has no apps to choose from.
 */
?>
<div id="opening-rule-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="opening-rule-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Edit Rule', Icon::TransportPlay, 'opening-rule-title') ?>
            </div>
            <?= ModalChrome::help(HelpDialog::OpeningRule, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['data-action' => 'opening-rule.close']) ?>
        </div>
        <div class="modal-body modal-body--scrollable">
            <div class="modal-form-grid modal-form-grid--described">
                <div class="modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Files</span>
                        <p class="modal-form-desc" id="opening-rule-files-desc" hidden><span id="opening-rule-used-by"></span> Groups are changed on <?= AppLink::html(SettingsDestination::Scanning, section: 'extension-groups', label: SettingsPath::Scanning->then('Extension Groups')) ?>.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="opening-rule-group"></div>
                        <p class="default-apps-fixed" id="opening-rule-fixed" hidden>Any file no other rule opens</p>
                        <div id="opening-rule-files" hidden>
                            <p class="field-help" id="opening-rule-extensions"></p>
                        </div>
                    </div>
                </div>
                <div class="modal-form-row modal-form-row--full">
                    <div class="modal-form-key"><span class="modal-form-label" id="opening-rule-kind-label">Opens With</span></div>
                    <div class="modal-form-control default-apps-choices" role="radiogroup" aria-labelledby="opening-rule-kind-label">
                        <?php foreach (OpeningChoiceKind::cases() as $kind): ?>
                            <label class="choice-card choice-card--with-desc" data-opening-choice="<?= ViewEscape::escape($kind->value) ?>">
                                <input type="radio" name="opening-rule-kind" value="<?= ViewEscape::escape($kind->value) ?>"
                                       data-desktop-only="<?= $kind->isDesktopOnly() ? '1' : '0' ?>" data-action-change="opening-rule.kind-changed">
                                <span class="choice-card__body">
                                    <span class="choice-card__title"><?= ViewEscape::escape(OpeningRuleText::choiceLabel($kind)) ?></span>
                                    <span class="choice-card__desc"<?= $kind === OpeningChoiceKind::UserApp ? ' data-browser-text="' . ViewEscape::escape('Needs the desktop app, where apps are named.') . '"' : '' ?>><?= OpeningRuleText::choiceEffectHtml($kind) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="modal-form-row default-apps-dialog-row" id="opening-rule-app-row" hidden>
                    <div class="modal-form-key"><span class="modal-form-label">App</span></div>
                    <div class="modal-form-control">
                        <div id="opening-rule-app"></div>
                        <?= InlineStatus::html('', small: true, attributes: ['id' => 'opening-rule-missing-app', 'role' => 'status']) ?>
                    </div>
                </div>
                <div class="modal-form-row default-apps-dialog-row" id="opening-rule-browser-row" hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="opening-rule-browser-label">In a Browser</span>
                        <p class="modal-form-desc">What a browser does instead, and a computer without the desktop app.</p>
                    </div>
                    <div class="modal-form-control">
                        <div class="segmented-control" role="radiogroup" aria-labelledby="opening-rule-browser-label">
                            <?php foreach ([OpeningChoiceKind::Preview, OpeningChoiceKind::SubtitleManager, null] as $index => $fallback): ?>
                                <input type="radio" class="segmented-control__input" id="opening-rule-browser-<?= (int) $index ?>" name="opening-rule-browser" value="<?= ViewEscape::escape($fallback === null ? '' : $fallback->value) ?>" data-action-change="opening-rule.browser-changed">
                                <label class="segmented-control__item" for="opening-rule-browser-<?= (int) $index ?>"><span><?= ViewEscape::escape(OpeningRuleText::browserLabel($fallback)) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-footer modal-footer--split">
            <button type="button" class="btn btn--danger" id="opening-rule-delete" data-action="opening-rule.delete">Delete Rule</button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'opening-rule-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <button type="button" class="btn btn--ghost" data-action="opening-rule.close">Cancel</button>
                <button type="button" class="btn btn--primary" id="opening-rule-save" data-action="opening-rule.save">Save</button>
            </div>
        </div>
    </div>
</div><?php // /#opening-rule-modal?>
