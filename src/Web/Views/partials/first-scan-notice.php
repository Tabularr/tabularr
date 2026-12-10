<?php
declare(strict_types=1);

/**
 * The first scan notice, above the table on the Media page and above the library list on
 * Settings → Libraries.
 *
 * It names each library with a path whose first scan has not started, says that a scheduled
 * scan leaves it out and that a change there starts no scan until it does, and its Start First
 * Scan button queues one Library Scan of those libraries. It also names each library whose
 * first scan started and did not finish, because a scan that reached it ended failed or
 * canceled, says that the Media page does not show all of its files yet, and its button reads
 * Start First Scan Again when no library waits for a first scan. The button queues one Library
 * Scan of every library the notice names, and nothing else queues one for it. It reloads itself
 * when a scan changes state, so it goes away as soon as the scan starts, and when a library is
 * saved, deleted, or purged, so it shows as soon as a library starts to wait. It is an empty
 * hidden node when no library is named.
 * See docs/LIBRARY_SCAN_CONTRACT.md "First scan" and "A first scan that did not finish".
 *
 * @var list<array{id: int, name: string}> $first_scan_libraries
 * @var list<array{id: int, name: string}>|null $first_scan_unfinished
 */

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ViewEscape;

// What reloads it: a scan that changes state, the scan button's nudge, which a scan launch
// sends and which also comes while live updates are down, and a library that was saved,
// deleted, or purged on Settings → Libraries, which waits a moment because one save sends it
// more than once.
$reloads = 'scan-state-changed from:body, refresh-scan-button from:body, libraries-changed from:body delay:100ms, live-updates-opened from:body';

// A page includes it with no libraries read, and it then loads itself after the page paints.
if (!is_array($first_scan_libraries ?? null)) {
    echo '<div id="first-scan-notice" hx-get="/libraries/first-scan-notice" hx-target="this" hx-disinherit="hx-target" hx-trigger="load, ' . $reloads . '" hx-swap="outerHTML" hidden></div>';
    return;
}
$libraries = $first_scan_libraries;
$unfinished = is_array($first_scan_unfinished ?? null) ? $first_scan_unfinished : [];
$reload = [
    'id'         => 'first-scan-notice',
    'hx-get'     => '/libraries/first-scan-notice',
    'hx-target' => 'this',
    'hx-disinherit' => 'hx-target',
    'hx-trigger' => $reloads,
    'hx-swap'    => 'outerHTML',
    'data-live-morph' => true,
];

if ($libraries === [] && $unfinished === []) {
    echo '<div id="first-scan-notice" hx-get="/libraries/first-scan-notice" hx-target="this" hx-disinherit="hx-target" hx-trigger="' . $reloads . '" hx-swap="outerHTML" hidden></div>';
    return;
}

$one = count($libraries) === 1;
$oneUnfinished = count($unfinished) === 1;
// A first scan that did not finish is a warning, because the Media page shows only part of
// those libraries and nothing else says so.
$tone = $unfinished === [] ? CalloutTone::Info : CalloutTone::Warning;
$icon = $unfinished === [] ? Icon::StatusInfo : Icon::StatusWarning;
$libraryIds = array_values(array_unique(array_merge(array_column($libraries, 'id'), array_column($unfinished, 'id'))));
?>
<?= Callout::open($tone, $icon, attributes: $reload + ['role' => 'status'], tag: 'section') ?>
    <div class="callout-body">
        <?php if ($libraries !== []): ?>
        <p><strong><?= $one ? 'This library has not been scanned yet' : 'These libraries have not been scanned yet' ?></strong></p>
        <p>Tabularr has not scanned the <?= ViewEscape::nameList(array_column($libraries, 'name')) ?> <?= $one ? 'library' : 'libraries' ?> yet, so the Media Table shows none of <?= $one ? 'its' : 'their' ?> files.
            Until the first scan has started, a scheduled scan leaves <?= $one ? 'this library' : 'these libraries' ?> out, and a change in <?= $one ? 'its' : 'their' ?> folders, or a change that Sonarr, Radarr, Lidarr, or Bazarr reports, starts no scan.</p>
        <?php endif; ?>
        <?php if ($unfinished !== []): ?>
        <p><strong><?= $oneUnfinished ? 'The first scan of this library did not finish' : 'The first scans of these libraries did not finish' ?></strong></p>
        <p>The first scan of the <?= ViewEscape::nameList(array_column($unfinished, 'name')) ?> <?= $oneUnfinished ? 'library' : 'libraries' ?> stopped before it had read every folder, so the Media Table does not show all of <?= $oneUnfinished ? 'its' : 'their' ?> files yet, and the files it shows may still lack their tracks and their Sonarr, Radarr, Lidarr, or media server details.
            Start the first scan again to read the rest.</p>
        <?php endif; ?>
    </div>
    <button type="button" class="btn btn--sm btn--primary"
            hx-post="/ui/libraries/scan-library"
            hx-vals="<?= ViewEscape::jsonAttribute(['library_ids' => implode(',', $libraryIds), 'scan_gates' => 'scan']) ?>"
            hx-swap="none"
            data-scan-launch-label="The first scan"><?= Icon::Rescan->html() ?> <?= $libraries === [] ? 'Start First Scan Again' : 'Start First Scan' ?></button>
<?= Callout::close('section') ?>
