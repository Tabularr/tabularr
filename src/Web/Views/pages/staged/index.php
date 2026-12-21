<?php

declare(strict_types=1);

/**
 * The Staged Files page: files a live run holds for Accept or Reject.
 *
 * It is reached through the top bar count and through a run that staged files, and it
 * holds no settings. The content is fetched again for a filter, a page or a page size, and
 * when a run stages a file or a decision removes one, which `mercure.js` passes on at most once
 * a second while a run stages several files a second, and once more when the run stops. Each fetch carries the filter and
 * page the content last rendered, from its `data-staged-param` inputs and the page size.
 *
 * The content is patched in place rather than replaced (`data-live-morph`), because a run
 * stages files while the person works on the page, so a row already shown stays the same
 * element with its open panel, its focus, and the page's scroll, and only new rows arrive and
 * gone rows leave. A read for a message that named its rows draws only those, as `staged-files.js`
 * asks, and an answer that stood in for a row the page does not hold has it read the whole list
 * (`live-morph-incomplete`). `staged-files.js` draws the open panels and the open run menu again after
 * each patch.
 *
 * @param array<string, mixed> $staged The {@see \App\Web\Presenters\StagedFilesPresenter} view model.
 */
?>
<div class="sf-page" id="staged-files" data-staged-page
     hx-get="/partials/staged"
     hx-trigger="staged-outputs-changed from:body delay:300ms, staged-refilter, live-morph-incomplete, live-updates-opened from:body"
     hx-include="#staged-files [data-staged-param], #staged-files input[name='page_size']"
     hx-target="this"
     hx-swap="innerHTML"
     hx-sync="this:replace"
     data-live-morph>
    <?php include __DIR__ . '/../../partials/staged-files-content.php'; ?>
</div>
