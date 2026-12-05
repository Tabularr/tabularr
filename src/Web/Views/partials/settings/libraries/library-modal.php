<?php
declare(strict_types=1);

use App\Config\Model\LibraryDefaultView;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\FolderNamingHint;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MediaViewIcon;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The add or edit library dialog of the Libraries settings page. `app/settings-libraries`
 * fills it from the chosen library's `.library-detail-name` dataset, the Default View
 * included, and the form posts to
 * the upsert endpoint, which answers with the master and detail partial into
 * `#library-list`. The dialog asks for no id, because the upsert endpoint makes a new
 * library's id from its name and an edit keeps the id. A note under the form says how to
 * name the folders, which
 * `FolderNamingHint` words for both library dialogs. It renders only markup, so it inherits
 * nothing from the page.
 */
?>
<div id="library-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="library-modal-title">
        <div class="modal-header"><?= ModalChrome::title('Add Library', id: 'library-modal-title') ?><?= ModalChrome::help(HelpDialog::Library, $helpTopics ?? null) ?><?= ModalChrome::close(attributes: ['id' => 'close-library-modal']) ?></div>
        <div class="modal-body">
            <form id="library-form" class="modal-form-grid modal-form-grid--described" hx-post="/settings/libraries/upsert" hx-target="#library-list" hx-swap="innerHTML"
                  hx-indicator="#library-modal-spinner"
                  data-hx-after-request="settings.settle-modal-form"
                  data-form-id="library-form"
                  data-modal-id="library-modal"
                  data-message-id="library-modal-message">
                <input type="hidden" id="library-edit-index" name="_prev_id" value="">
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="library-name">Library Name</label></div>
                    <div class="modal-form-control"><input type="text" id="library-name" name="name" required></div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="library-description">Description</label></div>
                    <div class="modal-form-control"><textarea id="library-description" name="description"></textarea></div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="library-default-view-label">Default View</span>
                        <p class="modal-form-desc">The Media page switches to this view when you pick this library. <?= OptionName::html('Flat') ?> suits movies and <?= OptionName::html('Folder') ?> suits TV shows.</p>
                    </div>
                    <div class="modal-form-control">
                        <div class="segmented-control" role="radiogroup" aria-labelledby="library-default-view-label">
                            <?php foreach (LibraryDefaultView::cases() as $option): ?>
                                <input type="radio" class="segmented-control__input" id="library-default-view-<?= ViewEscape::escape($option->value) ?>" name="default_view" value="<?= ViewEscape::escape($option->value) ?>"<?= $option === LibraryDefaultView::LastUsed ? ' checked' : '' ?>>
                                <label class="segmented-control__item" for="library-default-view-<?= ViewEscape::escape($option->value) ?>"><?= MediaViewIcon::html($option->value) ?><span><?= ViewEscape::escape($option->label()) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </form>
            <p class="modal-note">
                <?= Icon::StatusInfo->html(); ?>
                <span class="modal-note-text"><?= FolderNamingHint::html() ?></span>
            </p>
        </div>
        <div class="modal-footer"><?= InlineStatus::html('', attributes: ['id' => 'library-modal-message', 'role' => 'status', 'aria-live' => 'polite']) ?><button class="btn btn--ghost" id="cancel-library-modal" type="button">Cancel</button><button class="btn btn--primary" id="save-library-btn" type="submit" form="library-form"><i class="<?= Icon::BusySpinner->classes() ?> fa-spin htmx-indicator" id="library-modal-spinner"></i> Save</button></div>
    </div>
</div>
