<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The inline edit row of the extension groups table.
 *
 * Swapped in place of a read-only table row when the user clicks "Edit". The Save button
 * names the `extension-groups.save` action, which issues the `PUT` to
 * `/ui/settings/extension-groups/{name}` and replaces the whole
 * `#extension-groups-settings` section with the server response. The token travels with that
 * request from `app/csrf`, so this row renders none.
 *
 * Variables injected by the controller:
 *
 * @param string $groupName Group identifier, used as the row id and API slug.
 * @param string $extString Comma-separated list of file extensions.
 */
$groupName = Cast::toString($groupName ?? '');
$extString = Cast::toString($extString ?? '');
$nameEsc = ViewEscape::escape($groupName);
$extEsc = ViewEscape::escape($extString);
?>
<tr id="extension-group-row-<?= $nameEsc; ?>">
    <td class="data-table__fit"><code class="code-token"><?= $nameEsc; ?></code></td>
    <td>
        <input type="text" class="control" id="extension-group-edit-exts-<?= $nameEsc; ?>"
               value="<?= $extEsc; ?>" autocomplete="off">
    </td>
    <td class="data-table__fit"></td>
    <td class="data-table__actions">
        <button class="btn btn--sm" type="button"
                data-action="extension-groups.save"
                data-group="<?= $nameEsc; ?>">Save
        </button>
        <button class="btn btn--sm btn--ghost" type="button"
                hx-get="/partials/settings/extension-groups"
                hx-target="#extension-groups-settings"
                hx-swap="outerHTML">Cancel
        </button>
    </td>
</tr>
