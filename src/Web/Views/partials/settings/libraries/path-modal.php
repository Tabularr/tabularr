<?php
declare(strict_types=1);

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\FolderNamingHint;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\LibraryPathMetadataFields;

/**
 * The add or edit path dialog of the Libraries settings page. `app/settings-libraries`
 * fills it from the chosen `.library-path-row` dataset, refreshes the manager, media
 * server and depth choices from the page's bootstrap object, and the form posts to the
 * path upsert endpoint, which answers with the master and detail partial into
 * `#library-list`. The path field validates as it is typed, and once it names a folder the
 * media-server cards show which servers hold it. Its Browse button is the shared directory
 * picker in the library-path scope, which browses from the top of every disk, because a new
 * library lies outside every folder the install already names.
 *
 * The Access field is this path's own half of library access. The general setting on
 * Settings, General wins over it, which the field's description says rather than the field
 * being disabled, because the path's choice is still stored and becomes live again the
 * moment the install is writable. See docs/LIBRARY_ACCESS.md.
 *
 * A new path starts with no Media Type, so the person chooses one rather than saving a movie folder
 * as Other by mistake, and the save refuses a new path whose type is still empty.
 *
 * Title Folders on a new path follows the media type until the user chooses a depth. Music
 * opens on One Folder Down, because Lidarr keeps each album folder inside its artist folder,
 * and every other type on Directly Under Path. An edited path keeps its stored depth.
 *
 * Monitor for Changes starts checked on a new path. The note under it opens when the path is on
 * a network share, which validate-path reads from the mount table without touching the path,
 * or when this host cannot watch. An edited path shows its folder count from the watcher's last
 * fill. The footer saves, or saves and scans, and while the title folder exceptions or the metadata
 * fields show, Back leads it and returns to the form.
 *
 * A save refused for a reason the line under the Path field already says, a folder that does not
 * exist or one that overlaps a library path, leaves the footer's line empty and focuses the field,
 * which `data-field-says-refusal` marks, so the problem is said once, beside the field.
 *
 * The Metadata row says what the path has, and Edit Metadata opens its fields in place of the form's
 * rows. The form's hidden inputs hold the values, so the save posts them whether or not the fields
 * were opened.
 *
 * The same dialog edits several paths, which Select Multiple in the list selects. It hides the rows
 * marked `data-path-one-only` and disables their inputs, shows the row marked `data-path-several-only`,
 * and posts the paths as `targets` with the names of the fields the person changed as `bulk_changed`.
 * A field the paths do not share says Differs by path, and the save keeps each path's own value of a
 * field the person did not change. Both inputs are disabled while the dialog edits one path.
 *
 * @var bool $inotifySupported Whether this host can monitor filesystem changes.
 * @var string $inotifyUnsupportedReason Why it cannot, or empty.
 * @var HostPlatform $watcherPlatform The host whose monitoring caveats are shown.
 */

$inotifySupported = (bool) ($inotifySupported ?? false);
$inotifyUnsupportedReason = rtrim(Cast::toString($inotifyUnsupportedReason ?? ''), '.');
$watcherPlatform = $watcherPlatform ?? HostPlatform::current();
// One option per kind, then the stored type of a path with no kind.
$mediaTypeOptions = [];
foreach ([...MediaKind::cases(), null] as $mediaKind) {
    $mediaTypeOptions[] = ['value' => $mediaKind->value ?? MediaKind::UNKNOWN_PATH_TYPE, 'label' => $mediaKind?->label() ?? MediaKind::UNKNOWN_PATH_LABEL];
}
// A new path starts with no type, so the person chooses one, and `app/settings-libraries` sets a saved path's.
$mediaTypeCombo = [
    'name' => 'media_type',
    'options' => $mediaTypeOptions,
    'value' => '',
    'placeholder' => 'Choose a Media Type',
];
$titleDepthOptions = [];
foreach (LibraryPath::TITLE_DEPTH_LABELS as $titleDepth => $titleDepthLabel) {
    $titleDepthOptions[] = ['value' => (string) $titleDepth, 'label' => $titleDepthLabel];
}
$titleDepthCombo = [
    'name' => 'title_depth',
    'options' => $titleDepthOptions,
    'value' => '1',
];
?>
<?php // A new path starts with the NFO reading that Setup's Connections step sets for new paths.?>
<div id="path-modal" class="modal-backdrop" hidden<?php if (($new_path_reads_nfo ?? false) === true): ?>
     data-new-path-metadata="<?= ViewEscape::jsonAttribute(['read_nfo' => '1']) ?>"
     data-new-path-summary="<?= ViewEscape::escape(LibraryPathMetadataFields::READS_NFO) ?>"<?php endif; ?>>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="path-modal-title">
        <div class="modal-header"><?= ModalChrome::title('Add Library Path', id: 'path-modal-title') ?><?= ModalChrome::help(HelpDialog::LibraryPath, $helpTopics ?? null) ?><?= ModalChrome::close(attributes: ['id' => 'close-path-modal']) ?></div>
        <div class="modal-body">
            <form id="path-form" class="modal-form-grid modal-form-grid--described"
                  hx-post="/settings/libraries/path/upsert" hx-target="#library-list" hx-swap="innerHTML"
                  hx-indicator="#path-modal-spinner" hx-disinherit="hx-indicator"
                  data-hx-after-request="settings.settle-modal-form"
                  data-form-id="path-form"
                  data-modal-id="path-modal"
                  data-message-id="path-modal-message">
                <input type="hidden" id="path-library-id" name="library_config_key" value=""><input type="hidden" id="path-orig" name="orig_path" value=""><input type="hidden" id="path-allow-unreachable" name="allow_unreachable" value=""><input type="hidden" id="path-location-choice" name="location_choice" value="">
                <input type="hidden" id="path-targets" name="targets" value="" disabled><input type="hidden" id="path-bulk-changed" name="bulk_changed" value="" disabled>
                <div class="field modal-form-row" data-path-several-only hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="path-several-label">Paths</span>
                        <p class="modal-form-desc">A save changes these paths. A setting you leave alone keeps the value each path has.</p>
                    </div>
                    <div class="modal-form-control">
                        <ul id="path-several-list" class="path-several-list" aria-labelledby="path-several-label"></ul>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="path-input">Path</label>
                        <p class="modal-form-desc"><?= FolderNamingHint::html() ?></p>
                    </div>
                    <div class="modal-form-control dir-status-wrap">
                        <div class="control-join" data-directory-control>
                            <input type="text" dir="auto" id="path-input" class="control control--mono" name="path" required data-field-says-refusal
                                   hx-post="/settings/libraries/validate-path"
                                   hx-trigger="input changed delay:500ms, path-recheck, field-refused"
                                   hx-params="path,orig_path,library_config_key" hx-target="#path-input-status" hx-swap="innerHTML">
                            <button type="button" class="btn btn--icon control-join__end" data-directory-picker hidden
                                    data-directory-scope="library-path"
                                    aria-label="Choose Library Path" data-tooltip="Choose a folder">
                                <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div id="path-input-status" class="dir-status" data-live-morph></div>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="path-media-type-combo-input">Media Type</label>
                        <p class="modal-form-desc" id="path-media-type-help">Choose what the path holds, because the media type decides how Tabularr reads its titles and which services it asks about them.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="path-media-type-combo" data-combo="<?= ViewEscape::jsonAttribute($mediaTypeCombo) ?>"></div>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="path-manager-label">Media Manager</span>
                        <p class="modal-form-desc" id="path-manager-help">The selected manager supplies titles under this path.</p>
                    </div>
                    <div class="modal-form-control">
                        <input type="hidden" id="path-connection-id" name="connection_id" value="">
                        <div id="path-connection-options" class="path-connection-options" role="radiogroup"
                             aria-labelledby="path-manager-label" aria-describedby="path-manager-help"></div>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="path-media-servers-label">Media Servers</span>
                        <p class="modal-form-desc" id="path-media-servers-help">The checked servers supply metadata for titles under this path and receive its scan requests. With none checked, no media server supplies metadata for this path or is asked to scan it.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="path-media-servers" class="path-media-servers" role="group"
                             aria-labelledby="path-media-servers-label" aria-describedby="path-media-servers-help"></div>
                        <p id="path-media-servers-status" class="field-help" role="status" aria-live="polite" hidden></p>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="path-title-depth-options-input" id="path-title-depth-label">Title Folders</label>
                        <p class="modal-form-desc" id="path-title-depth-help">Title folders sit at the selected location below this path. A file directly at that location, outside any folder, is a title of its own.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="path-title-depth-options" data-combo="<?= ViewEscape::jsonAttribute($titleDepthCombo) ?>"></div>
                        <?= Callout::open(icon: Icon::StatusInfo, small: true, break: true, attributes: ['aria-live' => 'polite'], extra: 'path-title-depth-preview') ?>
                            <span><span class="path-preview-label">Folder layout: </span><code id="path-title-depth-preview">Path / [title folder] or [file]</code></span>
                        <?= Callout::close() ?>
                    </div>
                </div>
                <div class="field modal-form-row" data-path-one-only>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="path-title-exceptions-label">Title Folder Exceptions</span>
                        <p class="modal-form-desc" id="path-title-exceptions-help">The listed folders keep their title folders at their own location instead of at <?= OptionName::html('Title Folders') ?>.</p>
                    </div>
                    <div class="modal-form-control path-title-exceptions-control">
                        <input type="hidden" id="path-title-folder-exceptions" name="title_folder_exceptions" value="[]">
                        <p class="path-title-exceptions-summary" aria-live="polite">
                            <span id="path-title-exceptions-count">None</span>
                            <span id="path-title-exceptions-folders" class="path-title-exceptions-folders"></span>
                        </p>
                        <button type="button" class="btn btn--sm" id="path-title-exceptions-edit"
                                aria-describedby="path-title-exceptions-help"><i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit Exceptions</button>
                    </div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="path-metadata-label">Metadata</span>
                        <p class="modal-form-desc" id="path-metadata-help">Titles under <span data-path-scope>this path</span> take their names, descriptions, and episode order from the choices that the <?= OptionName::html('Edit Metadata') ?> button opens.</p>
                    </div>
                    <div class="modal-form-control path-title-exceptions-control">
                        <input type="hidden" name="metadata_source" value=""><input type="hidden" name="episode_order" value=""><input type="hidden" name="provider_language" value=""><input type="hidden" name="certification_country" value=""><input type="hidden" name="use_original_title" value=""><input type="hidden" name="read_nfo" value="">
                        <p class="path-title-exceptions-summary">
                            <span id="path-metadata-summary" aria-live="polite" data-live-morph
                                  hx-post="/settings/libraries/path/metadata/summary" hx-trigger="path-metadata-summary"
                                  hx-include="#path-form" hx-target="this" hx-swap="innerHTML" hx-sync="this:replace">Follows the defaults</span>
                        </p>
                        <button type="button" class="btn btn--sm" id="path-metadata-edit"
                                aria-describedby="path-metadata-help"><i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit Metadata</button>
                    </div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="path-access-combo-input">Access</label>
                        <p class="modal-form-desc"><span class="option-name">Read Only</span> prevents file changes under <span data-path-scope>this path</span>. <?= OptionName::html('Library Access') ?> in <?= LibraryAccessLink::html() ?> takes precedence over it.</p>
                    </div>
                    <div class="modal-form-control">
                        <div id="path-access-combo" data-combo='{"name":"read_only","options":[{"value":"0","label":"Read and Write"},{"value":"1","label":"Read Only"}],"value":"0"}'></div>
                        <p id="path-access-differs" class="field-help" hidden></p>
                    </div>
                </div>
                <div class="field modal-form-row modal-form-row--field-check">
                    <div class="modal-form-key">
                        <span class="modal-form-label">Monitoring</span>
                        <p class="modal-form-desc">File changes under <span data-path-scope>this path</span> start a scan of the changed title folder.</p>
                    </div>
                    <div class="modal-form-control">
                        <label class="field-check"><input type="checkbox" id="path-inotify-enabled" name="inotify_enabled" value="1" checked> Monitor for Changes</label>
                        <p id="path-inotify-differs" class="field-help" hidden></p>
                        <p id="path-watch-folders" class="field-help" hidden></p>
                        <div id="path-inotify-detail" class="path-inotify-detail"<?= $inotifySupported ? ' hidden' : '' ?>>
                            <?php if (!$inotifySupported): ?><?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-host-cannot-watch' => true]) ?><span>Filesystem monitoring is inactive on this server<?= $inotifyUnsupportedReason !== '' ? ': ' . OptionName::marked($inotifyUnsupportedReason) : '' ?>.</span><?= Callout::close() ?><?php endif; ?>
                            <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['id' => 'path-inotify-share-note', 'hidden' => true]) ?><span><?= $watcherPlatform->isWindows()
                                ? 'This path is on a network share, which reports changes only when its server supports change notification. Keep a scheduled scan for it as well.'
                                : 'This path is on a network share, which does not report changes another machine makes. Keep a scheduled scan for it as well.' ?></span><?= Callout::close() ?>
                        </div>
                    </div>
                </div>
            </form>
            <section id="path-title-exceptions-panel" class="path-title-exceptions-panel" aria-labelledby="path-title-exceptions-panel-label" hidden>
                <p class="library-path-head" id="path-title-exceptions-panel-label"><i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i><span class="library-path-head-text"><span class="sr-only">Path: </span><span id="path-title-exceptions-path"></span></span></p>
                <div id="path-title-exceptions-query" class="list-toolbar"
                     hx-post="/settings/libraries/path/title-folders" hx-trigger="path-title-exceptions-load"
                     hx-include="#path-title-exceptions-query" hx-target="#path-title-exceptions-list" hx-swap="innerHTML">
                    <input type="hidden" name="path" value="">
                    <input type="hidden" name="title_depth" value="1">
                    <input type="hidden" name="title_folder_exceptions" value="[]">
                    <input type="hidden" name="view" value="changed">
                    <div class="path-title-exceptions-filters" role="group" aria-label="Folders shown">
                        <button type="button" class="chip" aria-pressed="true" data-path-title-exceptions-view="changed">Changed and suggested</button>
                        <button type="button" class="chip" aria-pressed="false" data-path-title-exceptions-view="all">All</button>
                    </div>
                    <div class="list-toolbar__end">
                        <?= SearchField::open(small: true, attributes: ['id' => 'path-title-exceptions-search', 'hidden' => true]) ?>
                            <input type="search" class="search-field-input" name="q" placeholder="Search folders…" autocomplete="off" aria-label="Search folders">
                        <?= SearchField::close() ?>
                    </div>
                </div>
                <div id="path-title-exceptions-list" class="path-title-exceptions-list" aria-live="polite" data-live-morph></div>
            </section>
            <section id="path-metadata-panel" class="path-title-exceptions-panel" aria-labelledby="path-metadata-panel-label" hidden>
                <p class="library-path-head" id="path-metadata-panel-label"><i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i><span class="library-path-head-text"><span class="sr-only" id="path-metadata-path-label">Path: </span><span id="path-metadata-path"></span><span id="path-metadata-paths" hidden></span></span></p>
                <div id="path-metadata-fields" data-live-morph
                     hx-post="/settings/libraries/path/metadata" hx-trigger="path-metadata-load"
                     hx-include="#path-form" hx-target="this" hx-swap="innerHTML" hx-sync="this:replace"></div>
            </section>
        </div>
        <div class="modal-footer modal-footer--split">
            <?php // Back returns from the title folder exceptions or the metadata fields to the form, and shows only there.?>
            <button type="button" class="btn btn--ghost" id="path-modal-back" hidden><i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i> Back</button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'path-modal-message', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <button class="btn btn--ghost" id="cancel-path-modal" type="button">Cancel</button>
                <?php // Adding leads with Save and Scan, and editing with Save. The dialog swaps the two roles as it opens.?>
                <button class="btn btn--secondary" id="save-path-btn" type="submit" form="path-form"><i class="<?= Icon::BusySpinner->classes() ?> fa-spin htmx-indicator" id="path-modal-spinner"></i> Save</button>
                <button class="btn btn--primary" id="save-scan-path-btn" type="submit" form="path-form" name="scan_after_save" value="1" data-commit-ungated>Save and Scan</button>
            </div>
        </div>
    </div>
</div>
