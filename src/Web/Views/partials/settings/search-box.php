<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The global settings search box, which is the control that opens the popover.
 *
 * It is a button rather than a field, because the field lives in the popover
 * `partials/settings/search-popover.php` renders once per document. A field here would be
 * inside the page's form on most pages, so Enter would submit the settings and its value
 * would ride along with the next save.
 *
 * It is a glyph at the end of the settings sidebar's header, rendered once by layout.php
 * beside the popover it opens. It was a field-shaped box in every page header before that,
 * which read as the first of two search boxes, one of which did nothing, and spent a third
 * of the header saying what the popover's own placeholder says.
 *
 * The contract is docs/SETTINGS_UI.md, "The global search".
 */
?>
<button type="button" class="btn btn--icon btn--sm btn--quiet settings-search-box" data-settings-search-open
        data-tooltip="Search all settings. Press /" aria-label="Search all settings"
        aria-haspopup="dialog" aria-expanded="false" aria-controls="settings-search-popover">
    <i class="<?= Icon::Search->classes() ?>" aria-hidden="true"></i>
</button>
