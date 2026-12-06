<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\ViewEscape;

/**
 * The Change Location dialog of the Libraries settings page, in two steps. Locations takes
 * the two folders, and its Next posts them to the preview endpoint, whose partial lands in
 * `#media-location-preview`. A move that can run opens Review, which lists what changes and
 * offers Update Paths. A refused move stays on Locations with the reason under the fields.
 * `app/settings-media-location` switches the steps and runs the move.
 *
 * The header's All Libraries menu opens it for every library. A library's menu and a path's menu
 * open it scoped to that library through `library_id`, and the title names what moves. The
 * path dialog opens it with the edited path's two values when the user says the files moved.
 *
 * The new location is typed. The folder picker browses only the roots this install already
 * names, see `ServerFilesystemRoots`, and a new location lies outside them by definition.
 * docs/PATHS.md "Change Media Location" is the design.
 *
 * @var string $mediaLocationSuggestion The deepest folder every library path shares, or empty.
 */

$suggestion = Cast::toString($mediaLocationSuggestion ?? '');
?>
<div id="media-location-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="media-location-modal-title">
        <div class="modal-header"><?= ModalChrome::title('Change Location for All Libraries', id: 'media-location-modal-title') ?><?= ModalChrome::help(HelpDialog::MediaLocation, $helpTopics ?? null) ?><?= ModalChrome::close(attributes: ['id' => 'close-media-location-modal']) ?></div>
        <ol class="step-progress" id="media-location-steps">
            <li class="step-progress-step is-active" data-step="1"><span>1</span> Locations</li>
            <li class="step-progress-step" data-step="2"><span>2</span> Review</li>
        </ol>
        <div class="modal-body">
            <div id="media-location-step-locations" class="media-location-locations">
                <p class="media-location-lead">This moves no files. It points the indexed files, library paths, and connection path mappings at the folder that holds the same files now, without a rescan. Use it after moving the files, or after copying the database to a machine that reaches them by another path.</p>
                <form id="media-location-form" class="media-location-route media-location-route--form"
                      hx-post="/settings/libraries/media-location/preview" hx-target="#media-location-preview" hx-swap="innerHTML"
                      hx-indicator="#media-location-spinner" hx-disinherit="hx-indicator">
                    <input type="hidden" id="media-location-library" name="library_id" value="0">
                    <div class="field">
                        <label for="media-location-old">Current Location</label>
                        <p class="field-help">The library paths at or under this folder take the new location.</p>
                        <input type="text" dir="auto" id="media-location-old" class="control control--mono" name="old_prefix" required
                               value="<?= ViewEscape::escape($suggestion) ?>"
                               data-suggested="<?= ViewEscape::escape($suggestion) ?>">
                    </div>
                    <?= Icon::ChangedTo->html() ?>
                    <div class="field">
                        <label for="media-location-new">New Location</label>
                        <p class="field-help">The folder where the same files are now, typed as this server reaches it.</p>
                        <input type="text" dir="auto" id="media-location-new" class="control control--mono" name="new_prefix" required>
                    </div>
                </form>
            </div>
            <?php // A refusal under the Locations fields, or the whole Review step.?>
            <div id="media-location-preview" class="media-location-result" aria-live="polite"></div>
        </div>
        <div class="modal-footer modal-footer--split">
            <button class="btn btn--ghost" id="back-media-location-btn" type="button" hidden><i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i> Back</button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'media-location-message', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" id="cancel-media-location-modal" type="button">Cancel</button>
                <button class="btn btn--primary" id="next-media-location-btn" type="submit" form="media-location-form"><i class="<?= Icon::BusySpinner->classes() ?> fa-spin htmx-indicator" id="media-location-spinner"></i> Next <i class="<?= Icon::Forward->classes() ?>" aria-hidden="true"></i></button>
                <button class="btn btn--primary" id="run-media-location-btn" type="button" hidden>Update Paths</button>
            </div>
        </div>
    </div>
</div>
