<?php
declare(strict_types=1);

/**
 * The owed refreshes callout above the library list on Settings → Libraries.
 *
 * It lists the refreshes an upgrade of the app or of a connected service left owed, grouped by
 * the run that fills them. Each group has a Run button, and each refresh says what its data is
 * for, any step to take first, and has a Dismiss button. A
 * heavy group's Run carries `data-confirm-preset`, which `app/settings-libraries` answers with
 * the confirmation the header scan menu shows for that preset. The partial is the swap target
 * of Dismiss and reloads itself when a scan changes state, and it is an empty hidden node when
 * nothing is owed. See docs/HEALTH.md "Owed refreshes".
 *
 * @var list<array{preset: string, label: string, heavy: bool, library_ids: list<int>, all_libraries: bool,
 *     rows: list<array{key: string, title: string, benefit: string, prerequisite: string|null, libraries: list<string>}>}> $owed_refresh_groups
 */

use App\Core\Notices\NoticeKind;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\ViewEscape;

$groups = is_array($owed_refresh_groups ?? null) ? $owed_refresh_groups : [];

if ($groups === []) {
    echo '<div id="owed-refreshes" hidden></div>';
    return;
}
?>
<?= Callout::open(icon: Icon::StatusInfo, attributes: ['id' => 'owed-refreshes', 'aria-labelledby' => 'owed-refreshes-title', 'hx-get' => '/settings/libraries/owed-refreshes', 'hx-target' => 'this', 'hx-disinherit' => 'hx-target', 'hx-trigger' => 'scan-state-changed from:body, owed-refreshes-changed from:body, live-updates-opened from:body', 'hx-swap' => 'outerHTML', 'data-live-morph' => true], extra: 'library-owed-refreshes', tag: 'section') ?>
    <div class="library-owed-refreshes-body">
        <h2 id="owed-refreshes-title" class="library-owed-refreshes-title">Refreshes are suggested after an upgrade</h2>
        <p>An upgrade of Tabularr or of a connected service added data that these runs fill in. Dismiss a refresh whose data you do not need.</p>
        <?php foreach ($groups as $group): ?>
            <div class="library-owed-refreshes-group" data-owed-refresh-preset="<?= ViewEscape::escape($group['preset']) ?>">
                <div class="library-owed-refreshes-group-head">
                    <span class="library-owed-refreshes-run-name"><?= ViewEscape::escape($group['label']) ?></span>
                    <button type="button" class="btn btn--sm btn--primary"
                            data-action="libraries.run-owed-refresh"
                            data-preset="<?= ViewEscape::escape($group['preset']) ?>"
                            data-label="<?= ViewEscape::escape($group['label']) ?>"
                            data-library-ids="<?= ViewEscape::escape(implode(',', $group['library_ids'])) ?>"
                            data-all-libraries="<?= $group['all_libraries'] ? '1' : '0' ?>"
                            <?php if ($group['heavy']): ?>data-confirm-preset="<?= ViewEscape::escape($group['preset']) ?>"<?php endif; ?>>Run</button>
                </div>
                <ul class="library-owed-refreshes-rows">
                    <?php foreach ($group['rows'] as $row): ?>
                        <li class="library-owed-refreshes-row" data-owed-refresh-key="<?= ViewEscape::escape($row['key']) ?>">
                            <div class="library-owed-refreshes-row-text">
                                <span class="library-owed-refreshes-row-title"><?= ViewEscape::name($row['title']) ?></span>
                                <span><?= ViewEscape::escape($row['benefit']) ?></span>
                                <?php if (($row['prerequisite'] ?? null) !== null): ?>
                                    <span class="library-owed-refreshes-row-prerequisite"><?= ViewEscape::escape($row['prerequisite']) ?></span>
                                <?php endif; ?>
                                <span class="library-owed-refreshes-row-libraries">Libraries: <?= ViewEscape::escape(implode(', ', $row['libraries'])) ?></span>
                            </div>
                            <button type="button" class="btn btn--sm btn--ghost"
                                    hx-post="/notices/dismiss"
                                    hx-vals="<?= ViewEscape::jsonAttribute(['key' => NoticeKind::Refresh->storedKey($row['key'])]) ?>"
                                    hx-target="#owed-refreshes" hx-swap="outerHTML"
                                    hx-disabled-elt="this"
                                    hx-confirm="<?= ViewEscape::escape('This hides the suggestion for good. ' . $group['label'] . ' still fills the data when it runs.') ?>"
                                    data-confirm-title="Dismiss Refresh"
                                    data-confirm-ok="Dismiss">Dismiss</button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </div>
<?= Callout::close('section') ?>
