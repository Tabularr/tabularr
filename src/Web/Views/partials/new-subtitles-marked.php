<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\NewSubtitlePageRow;
use App\Web\Presenters\ViewEscape;

/**
 * The answer to Mark as Checked and Still Fits the Video, and to Delete and Blacklist and Ask Bazarr to
 * Sync: each row of the page the action reached, which replaces itself where it was, crossed out
 * once it is checked and saying that it waits for the subtitle manager once it was asked, so the
 * rows a person has not reached stay where they are. The page's status line says how many subtitles the bar's mark
 * marked, and how many rows still wait because Tabularr could not read their subtitle or their
 * video, and is emptied when a row's own button marked its row.
 *
 * @param list<NewSubtitlePageRow> $rows
 * @param int                      $unread How many of the rows still wait.
 * @param string                   $notice The escaped line that says how many the bar marked, or ''.
 * @param bool                     $withNotice Whether the status line is drawn again, which the
 *     rows a mark elsewhere named leave as it is.
 * @param list<int>                $requests The requests to the subtitle manager the status line
 *     waits for, whose run's end the page writes into it, or none.
 * @param list<int>                $gone The rows asked for that are no longer listed, such as
 *     one whose subtitle Bazarr deleted, which leave the page.
 */

/** @var list<NewSubtitlePageRow> $rows */
$unread = is_int($unread ?? null) ? $unread : 0;
$notice = is_string($notice ?? null) ? $notice : '';
$withNotice = ($withNotice ?? true) !== false;
$requests = is_array($requests ?? null) ? array_map(Cast::toInt(...), $requests) : [];
foreach ($rows as $pageRow) {
    $oob = true;
    require __DIR__ . '/new-subtitles-row.php';
}
foreach (is_array($gone ?? null) ? array_map(Cast::toInt(...), $gone) : [] as $goneId) {
    echo '<div id="new-subtitle-' . ViewEscape::escape($goneId) . '" hx-swap-oob="delete"></div>';
}
if (!$withNotice) {
    return;
}
?>
<div id="new-subtitles-notice" class="ns-notice" aria-live="polite" hx-swap-oob="outerHTML"<?= $requests === [] ? '' : ' data-subtitle-requests="' . ViewEscape::escape(implode(' ', $requests)) . '"' ?>><?= $notice ?><?= $unread === 0 ? '' : InlineStatus::error($unread === 1
    ? 'Tabularr could not read the subtitle or its video, so it still waits. Check that both files are there and that Tabularr can read them.'
    : sprintf('Tabularr could not read %d of the subtitles or their videos, so they still wait. Check that the files are there and that Tabularr can read them.', $unread)) ?></div>
