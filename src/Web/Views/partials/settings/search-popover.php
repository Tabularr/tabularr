<?php
declare(strict_types=1);

use App\Web\Presenters\SearchField;

/**
 * The global settings search popover, rendered once per document by layout.php beside the
 * settings sidebar.
 *
 * It sits outside every settings form on purpose. Inside one, its field would post with
 * the next save and Enter would submit the page, and the popover is opened by
 * `app/settings-search` alone, so an install with no JavaScript never reaches the field at
 * all.
 *
 * HTMX fetches the results and swaps `#settings-search-results`. `hx-params` holds the
 * request to the field's own value, because the popover is a fixed layer whose enclosing
 * markup is none of the endpoint's business. The keyboard, the pinning and what Enter opens
 * belong to `app/settings-search`, which is everything markup cannot do.
 */
?>
<div id="settings-search-popover" class="popover popover--sm settings-search-panel" role="dialog"
     aria-label="Search all settings" data-settings-search hidden>
    <?= SearchField::open(fill: true) ?>
        <input type="search" id="settings-search-input" class="search-field-input" name="q" autocomplete="off"
               spellcheck="false" placeholder="Search all settings…"
               aria-label="Search all settings"
               aria-controls="settings-search-results"
               hx-get="/settings/search"
               hx-params="q"
               hx-trigger="input changed delay:150ms"
               hx-target="#settings-search-results"
               hx-swap="innerHTML">
    <?= SearchField::close() ?>
    <div id="settings-search-results" class="settings-search-results" role="listbox">
        <?php
        // The same partial the endpoint answers with, rendered empty, so an opened popover
        // says what to type instead of showing a gap between the field and the hints.
        $groups = [];
        $summaries = [];
        $query = '';
        include __DIR__ . '/search-results.php';
        ?>
    </div>
    <div class="settings-search-foot"><div class="parts">
        <span><kbd class="settings-search-key">↑</kbd><kbd class="settings-search-key">↓</kbd> to move</span>
        <span><kbd class="settings-search-key">Enter</kbd> opens the page and scrolls to the row</span>
        <span><kbd class="settings-search-key">Esc</kbd> closes</span>
    </div></div>
</div>
