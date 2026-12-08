<?php
declare(strict_types=1);

/**
 * The idle panel's HTMX loader shell.
 *
 * Included in the Media Table's `#library-stats-panel` container on first load.
 * Fetches `/partials/library-panel` through HTMX on `load`, again whenever
 * the library selector fires `libraryChanged`, and again when `mercure.js` fires
 * `libraryStatsReady` at it, because a run computed statistics that a panel with
 * no watcher of its own would not read. No variables are injected.
 */
?>
<div id="library-stats-panel-loader"
     hx-get="/partials/library-panel"
     hx-target="this" hx-disinherit="hx-target" hx-trigger="load, libraryChanged from:body, libraryStatsReady, live-updates-opened from:body"
     hx-swap="innerHTML"
     hx-include="#filter-library-ids"
     data-live-morph>
    <div class="media-panel-loading">

    </div>
</div>
