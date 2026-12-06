<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * The Move to Library dialog of the Libraries settings page, which a path row's menu opens.
 * `app/settings-libraries` fills it with the path and a picker of the other libraries, read from
 * the list's library heads, so a work folder is never offered. The form posts to the move
 * endpoint, which answers with the master and detail partial into `#library-list`. The note says
 * what a move keeps, because it is not Change Location, which moves the files themselves. The
 * page passes `$helpTopics`, which the help button reads.
 *
 * @var array<string, mixed>|null $helpTopics
 */
?>
<div id="move-path-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--sm" role="dialog" aria-modal="true" aria-labelledby="move-path-modal-title">
        <div class="modal-header"><?= ModalChrome::title('Move to Library', Icon::MoveToLibrary, id: 'move-path-modal-title') ?><?= ModalChrome::help(HelpDialog::MoveLibraryPath, $helpTopics ?? null) ?><?= ModalChrome::close(attributes: ['id' => 'close-move-path-modal']) ?></div>
        <div class="modal-body">
            <form id="move-path-form" class="modal-form-grid" hx-post="/settings/libraries/path/move" hx-target="#library-list" hx-swap="innerHTML"
                  hx-indicator="#move-path-modal-spinner"
                  data-hx-after-request="settings.settle-modal-form"
                  data-form-id="move-path-form"
                  data-modal-id="move-path-modal"
                  data-message-id="move-path-modal-message">
                <input type="hidden" id="move-path-library-key" name="library_config_key" value="">
                <input type="hidden" id="move-path-orig-path" name="orig_path" value="">
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="move-path-path">Path</label></div>
                    <div class="modal-form-control"><input type="text" dir="auto" id="move-path-path" class="control control--mono" readonly></div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="move-path-target-combo-input">Library</label>
                        <p class="modal-form-desc">Choose the library the path belongs to after the move.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="move-path-target-combo" data-combo='{"name":"target_library_config_key","options":[],"value":"","ariaLabel":"Library"}'></div>
                    </div>
                </div>
            </form>
            <p class="modal-note">
                <?= Icon::StatusInfo->html(); ?>
                <span class="modal-note-text">The files stay where they are on disk, and they keep their MediaInfo and their matches in Sonarr, Radarr, Lidarr, and your media servers. The path keeps its own settings, and nothing changes in those services. To move the files themselves to another folder, use Change Location instead.</span>
            </p>
        </div>
        <div class="modal-footer"><?= InlineStatus::html('', attributes: ['id' => 'move-path-modal-message', 'role' => 'status', 'aria-live' => 'polite']) ?><button class="btn btn--ghost" id="cancel-move-path-modal" type="button">Cancel</button><button class="btn btn--primary" id="save-move-path-btn" type="submit" form="move-path-form"><i class="<?= Icon::BusySpinner->classes() ?> fa-spin htmx-indicator" id="move-path-modal-spinner"></i> Move</button></div>
    </div>
</div>
