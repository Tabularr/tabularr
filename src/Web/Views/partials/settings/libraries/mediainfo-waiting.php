<?php
declare(strict_types=1);

/**
 * The callout above the library list on Settings → Libraries that says library scans leave
 * MediaInfo out, while Read MediaInfo in Library Scans is off, and how many files wait for it.
 *
 * It names the setting and where it is, says that Read Missing MediaInfo reads the files that
 * wait and that the next scan with the setting on reads them too, and its button starts Read
 * Missing MediaInfo. The page includes it with no count, and it then loads itself after the page
 * paints, because counting reads every live file row. It reloads when a scan changes state or a
 * task starts or ends, so the count follows the scans and Read Missing MediaInfo. Turning the
 * setting on removes it at the next load of the page. See
 * {@see \App\Web\Presenters\MediaInfoWaitingCallout}.
 *
 * @var array{waiting: int|null, task_key: string}|null $mediainfo_waiting
 */

use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

$reload = [
    'id'         => 'mediainfo-waiting',
    'hx-get'     => '/settings/libraries/mediainfo-waiting',
    'hx-target' => 'this',
    'hx-disinherit' => 'hx-target',
    'hx-trigger' => 'scan-state-changed from:body, active-task-count-changed from:body delay:500ms, live-updates-opened from:body',
    'hx-swap'    => 'outerHTML',
    'data-live-morph' => true,
];

if (!is_array($mediainfo_waiting ?? null)) {
    echo '<div id="mediainfo-waiting" hx-get="/settings/libraries/mediainfo-waiting" hx-trigger="load" hx-swap="outerHTML" hidden></div>';
    return;
}
$waiting = $mediainfo_waiting['waiting'];
$taskKey = $mediainfo_waiting['task_key'];
$readMissing = OptionName::html('Read Missing MediaInfo');
?>
<?= Callout::open(CalloutTone::Info, Icon::StatusInfo, attributes: $reload + ['role' => 'status', 'aria-labelledby' => 'mediainfo-waiting-title'], extra: 'library-mediainfo-waiting', tag: 'section') ?>
    <div class="callout-body">
        <p><strong id="mediainfo-waiting-title">Library scans leave MediaInfo out</strong></p>
        <p><?= OptionName::html('Read MediaInfo in Library Scans') ?> is off in the <?= OptionName::html('Performance') ?> section of the <?= OptionName::html(SettingsPath::Scanning->value) ?> page, so a library scan adds new files to the library without reading their MediaInfo.
            <?php if ($waiting === null): ?>
                Tabularr could not count the files that wait for MediaInfo, and the <?= OptionName::html('Events') ?> page says why.
            <?php elseif ($waiting === 0): ?>
                No file waits for MediaInfo now.
            <?php else: ?>
                <?= ViewEscape::escape(CountFormatter::withNoun($waiting, 'file waits', 'files wait')) ?> for MediaInfo.
            <?php endif; ?>
            The task <?= $readMissing ?> reads the files that wait, and so does the next library scan once the setting is on again.</p>
    </div>
    <div class="library-mediainfo-waiting-actions">
        <?php if ($waiting !== 0 && $taskKey !== ''): ?>
            <button type="button" class="btn btn--sm btn--primary"
                    hx-post="/ui/tasks/launch"
                    hx-vals="<?= ViewEscape::jsonAttribute(['task_key' => $taskKey, 'trigger_source' => 'manual']) ?>"
                    hx-swap="none"
                    data-scan-launch-label="Read Missing MediaInfo"><?= Icon::RunTask->html() ?> Read Missing MediaInfo</button>
        <?php endif; ?>
        <a class="btn btn--sm btn--ghost" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Scanning) . '#performance') ?>"><?= Icon::Search->html() ?> Scanning Settings</a>
    </div>
<?= Callout::close('section') ?>
