<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The card of the Extension Groups section on Settings → Scanning.
 *
 * Rendered on page load (`/partials/settings/extension-groups`) and re-rendered after
 * every mutation: add, edit save, delete and reset. The section header belongs to
 * `partials/settings/scanning/section-extension-groups.php`, and this is the
 * `.card` under it: a table of resolved extension groups with a type
 * badge, built-in, overridden or custom, and per-row Edit, Delete and Reset buttons.
 *
 * The Add and Save controls name delegated actions registered in
 * web/assets/js/app/settings-extension-groups.js, because a script inside a swap carries a
 * nonce the page's Content Security Policy does not name and is refused.
 *
 * Variables injected by the controller:
 *
 * @param array<string, list<string>> $mergedGroups
 *     Fully resolved group definitions, built-in defaults merged with user
 *     overrides from the database. The key is the group name and the value is
 *     the list of file extensions.
 *
 * @param list<string> $overrideNames
 *     Group names that have an active database override (used to show the
 *     "overridden" badge on built-in groups).
 *
 * @param string $error Non-empty error string to display as an alert,
 *                           empty on success.
 */
/** @var array<string, list<string>> $mergedGroups */
$mergedGroups = $mergedGroups ?? [];
/** @var list<string> $overrideNames */
$overrideNames = $overrideNames ?? [];
$error = Cast::toString($error ?? '');

/**
 * Built-in group names, read from the defaults themselves.
 *
 * Read from BUILT_IN_GROUPS rather than copied, so a fifth built-in group does not show
 * up here as user-defined, with no badge and a Delete button for a group that cannot be
 * deleted.
 */
$builtInNames = array_keys(ExtensionGroupDefaults::BUILT_IN_GROUPS);
?>
<div id="extension-groups-settings" class="card card--flush" data-settings-form-exclude>
    <?php if ($error !== ''): ?>
        <?= Callout::html(OptionName::marked($error), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    <?php endif; ?>

    <table class="data-table data-table--lg data-table--one-line data-table--inset settings-extension-groups">
        <thead>
        <tr>
            <th class="data-table__fit">Group</th>
            <th>Extensions</th>
            <th class="data-table__fit">Type</th>
            <th class="data-table__actions"></th>
        </tr>
        </thead>
        <tbody id="extension-groups-tbody">

        <?php foreach ($mergedGroups as $groupName => $exts): ?>
            <?php
            $isBuiltIn = in_array($groupName, $builtInNames, true);
            $isOverridden = in_array($groupName, $overrideNames, true);
            $extString = implode(', ', $exts);
            $nameEsc = ViewEscape::escape($groupName);
            $extEsc = ViewEscape::escape($extString);
            // Delete and Reset change the rules that name the group, so their question counts
            // the files that takes out of the library.
            $countsFiles = 'data-confirm-preview="/ui/settings/scanning/extension-group-removal-preview"'
                . ' data-confirm-preview-fields="' . ViewEscape::jsonAttribute(['name' => $groupName]) . '"'
                . ' data-confirm-preview-failed="How many indexed files this takes out of the library could not be counted."';
            ?>
            <tr id="extension-group-row-<?= $nameEsc; ?>">
                <td class="data-table__fit"><code class="code-token"><?= $nameEsc; ?></code></td>
                <td class="settings-extension-groups-exts"><span class="ext-list"><?= $extEsc; ?></span></td>
                <td class="data-table__fit">
                    <?php if ($isBuiltIn && !$isOverridden): ?>
                        <?= Badge::html('Built-in', BadgeTone::Accent) ?>
                    <?php elseif ($isBuiltIn && $isOverridden): ?>
                        <?= Badge::html('Overridden', BadgeTone::Info) ?>
                    <?php else: ?>
                        <?= Badge::html('Custom', BadgeTone::Info) ?>
                    <?php endif; ?>
                </td>
                <td class="data-table__actions">
                    <button class="btn btn--sm" type="button"
                            hx-get="/partials/settings/extension-groups/<?= $nameEsc; ?>/edit"
                            hx-target="#extension-group-row-<?= $nameEsc; ?>"
                            hx-swap="outerHTML">Edit
                    </button>
                    <?php if (!$isBuiltIn): ?>
                        <button class="btn btn--sm btn--danger" type="button"
                                hx-delete="/ui/settings/extension-groups/<?= $nameEsc; ?>"
                                hx-target="#extension-groups-settings"
                                hx-swap="outerHTML"
                                hx-confirm="The group &quot;<?= $nameEsc; ?>&quot; and its extension list are removed. Scanning fields, task options, and Default Apps rules that name it no longer match its extensions."
                                <?= $countsFiles ?>
                                data-confirm-title="Delete Group"
                                data-confirm-variant="danger"
                                data-confirm-ok="Delete">Delete
                        </button>
                    <?php elseif ($isOverridden): ?>
                        <button class="btn btn--sm btn--ghost" type="button"
                                hx-delete="/ui/settings/extension-groups/<?= $nameEsc; ?>"
                                hx-target="#extension-groups-settings"
                                hx-swap="outerHTML"
                                hx-confirm="The group &quot;<?= $nameEsc; ?>&quot; gets its built-in extension list back, and your list is lost."
                                <?= $countsFiles ?>
                                data-confirm-title="Reset Group"
                                data-confirm-variant="danger"
                                data-confirm-ok="Reset">Reset
                        </button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>

        <?php /* Add row */ ?>
        <tr id="extension-groups-add-row">
            <td class="data-table__fit">
                <input type="text" id="extension-group-new-name" class="control settings-extension-groups-name"
                       aria-label="Group name" autocomplete="off">
            </td>
            <td>
                <input type="text" id="extension-group-new-exts" class="control"
                       aria-label="Extensions" autocomplete="off">
            </td>
            <td class="data-table__fit"></td>
            <td class="data-table__actions">
                <button class="btn btn--sm" type="button" id="extension-groups-add-btn"
                        data-action="extension-groups.add">Add</button>
            </td>
        </tr>

        </tbody>
    </table>
</div>
