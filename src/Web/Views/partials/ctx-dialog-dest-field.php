<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The destination path field, shared by the universal move and copy dialogs.
 * Browse, Recent and Favorites join the end of the input, as the path-nav bar's buttons
 * sit beside its path, and each opens its region below the field when clicked.
 * @param list<string> $favoritePaths Seeds the Favorites star before its panel loads.
 */

$destInputId = Cast::toString($destInputId ?? '');
$destStatusId = Cast::toString($destStatusId ?? '');
$prefillPath = Cast::toString($prefillPath ?? '');
$destPanelId = $destInputId . '-lists';
$destBrowseId = $destInputId . '-browse';
$favoritePathsJson = ViewEscape::jsonAttribute(array_values((array) ($favoritePaths ?? [])));

?>
<label class="ctx-dialog-label" for="<?= ViewEscape::escape($destInputId) ?>">Destination Path</label>
<div class="ctx-dialog-dest-tools" data-dest-input="<?= ViewEscape::escape($destInputId) ?>" data-dest-status="<?= ViewEscape::escape($destStatusId) ?>">
    <div class="control-join has-end">
        <input type="text"
               id="<?= ViewEscape::escape($destInputId) ?>"
               name="destination_path"
               class="control ctx-dialog-input"
               value="<?= ViewEscape::path($prefillPath) ?>"
               autocomplete="off"
               spellcheck="false">
        <button type="button"
                class="btn btn--icon control-join__end"
                data-ctx-browse-trigger
                data-action="ctx.browse"
                data-dest-input="<?= ViewEscape::escape($destInputId) ?>"
                data-dest-status="<?= ViewEscape::escape($destStatusId) ?>"
                aria-expanded="false" aria-controls="<?= ViewEscape::escape($destBrowseId) ?>"
                aria-label="Browse folders" data-tooltip="Browse folders">
            <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
        </button>
        <button type="button"
                class="btn btn--icon control-join__end"
                data-path-list-trigger="recent"
                aria-expanded="false" aria-controls="<?= ViewEscape::escape($destPanelId) ?>"
                aria-label="Recent paths" data-tooltip="Recent paths">
            <i class="<?= Icon::FileHistory->classes() ?>" aria-hidden="true"></i>
        </button>
        <button type="button"
                class="btn btn--icon control-join__end"
                data-path-list-trigger="favorites"
                data-path-list-source="#<?= ViewEscape::escape($destInputId) ?>"
                data-favorite-paths="<?= $favoritePathsJson ?>"
                aria-expanded="false" aria-controls="<?= ViewEscape::escape($destPanelId) ?>"
                aria-label="Favorite paths" data-tooltip="Favorite paths">
            <i class="<?= Icon::Favorite->classes() ?>" aria-hidden="true"></i>
        </button>
    </div>
    <?php /* The panel sits inside the dialog's form, and HTMX adds an enclosing form's
             fields to a POST. hx-params keeps a favorite save to the fields it sends. */ ?>
    <div id="<?= ViewEscape::escape($destPanelId) ?>" class="card card--flush ctx-dialog-dest-panel" data-destination-list-panel
         hx-params="mode,_csrf,id,path,label,group,icon" hidden></div>
</div>
<div id="<?= ViewEscape::escape($destBrowseId) ?>" class="ctx-dialog-browse-region" data-ctx-browse-region hidden></div>
