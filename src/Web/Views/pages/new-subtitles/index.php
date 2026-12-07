<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The New Subtitles page: each subtitle nobody has checked for sync with its video yet, grouped
 * by show and season, with each movie a group of its own.
 *
 * A visit whose address leaves out the Show, Origin, or Language filter draws a shell whose first
 * request, as it loads, carries what the address names, such as a kind of alert or a status, and
 * the filters this browser remembers for what the address leaves out, which `app/new-subtitles`
 * adds, so the list is drawn once and the address keeps what it names. An address that names all
 * three is drawn at once. A change in the toolbar or a page of the pager is fetched into the same box,
 * and a mark replaces its own rows, so the rows a person has not reached stay where they are.
 *
 * @param array<string, mixed>|null $subtitles The {@see \App\Web\Services\NewSubtitlesPage::page()} view model, or null for the shell.
 * @param NewSubtitlesQuery $query The filters and page shown.
 * @param string $notice An escaped status line, empty on the first load.
 * @param string $openReview The address of Edit Subtitles that opens as the page loads, from a toast's Review, or ''.
 */

/** @var NewSubtitlesQuery $query */
$openReview = Cast::toString($openReview ?? '');
$openAttribute = $openReview === '' ? '' : ' data-open-review="' . ViewEscape::escape($openReview) . '"';
?>
<?php if (($subtitles ?? null) === null): ?>
    <div class="ns-page" id="new-subtitles" data-new-subtitles data-new-subtitles-remembered<?= $openAttribute ?>
         hx-get="<?= ViewEscape::escape($query->url(true)) ?>" hx-trigger="load" hx-target="this" hx-swap="innerHTML">
        <?= EmptyState::loading('Loading New Subtitles…') ?>
    </div>
<?php else: ?>
    <div class="ns-page" id="new-subtitles" data-new-subtitles<?= $openAttribute ?>>
        <?php include __DIR__ . '/../../partials/new-subtitles-content.php'; ?>
    </div>
<?php endif; ?>
