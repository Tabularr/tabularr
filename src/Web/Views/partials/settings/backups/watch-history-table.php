<?php
declare(strict_types=1);

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Watch History table, GET /partials/settings/watch-history: one row per save, newest first,
 * followed out of band by Save Watch History in the section header.
 *
 * Variables injected by the controller:
 *
 * @param list<WatchHistorySave> $saves
 * @param string $problem Why a save could not be deleted, or ''.
 * @param string $unavailable Why no watch history can be saved, or '' when a media server can be asked.
 * @param array<string, string> $restoreRefusals By save name, why its server cannot take it back, or ''.
 */

/** @var list<WatchHistorySave> $saves */
$saves = $saves ?? [];
$problem = Cast::toString($problem ?? '');
$unavailable = Cast::toString($unavailable ?? '');
/** @var array<string, string> $restoreRefusals */
$restoreRefusals = $restoreRefusals ?? [];
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
$size = static fn(int $bytes): string => $byteFormatter !== null ? $byteFormatter->format($bytes) : '';
?>
<?php if ($problem !== ''): ?>
    <div class="settings-section-rows">
        <?= Callout::html(ViewEscape::escape($problem), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    </div>
<?php endif; ?>
<?php if ($saves === []): ?>
    <?php if ($unavailable !== ''): ?>
        <p class="data-table-caption">No watch history has been saved yet. <?= ViewEscape::escape($unavailable) ?></p>
    <?php else: ?>
        <p class="data-table-caption">No watch history has been saved yet. <?= OptionName::html('Save Watch History') ?> writes the first file.</p>
    <?php endif; ?>
<?php else: ?>
    <table class="data-table data-table--share data-table--lg data-table--inset">
        <thead>
        <tr>
            <th>Saved</th>
            <th>Holds</th>
            <th>Accounts</th>
            <th class="data-table__num">Marks</th>
            <th class="data-table__num settings-col-standard">Size</th>
            <th class="data-table__actions"></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($saves as $save): ?>
            <?php
            $url = '/ui/settings/watch-history/' . rawurlencode($save->name);
            $unread = count($save->unread);
            $failed = array_filter($save->unread, static fn(UnreadWatchAccount $account): bool => $account->failed) !== [];
            $why = implode("\n", array_map(static fn(UnreadWatchAccount $account): string => $account->name . ': ' . $account->reason, $save->unread));
            ?>
            <tr id="watch-history-save-<?= ViewEscape::escape(hash('xxh3', $save->name)) ?>">
                <td class="data-table__fit"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($save->savedAt) : '' ?></td>
                <td class="data-table__fill">
                    <span class="data-table__line"><?= ViewEscape::name($save->connectionName) ?>, <?= ViewEscape::escape($save->isOfTitles() ? ListWords::firstAndMore($save->titles) : 'everything') ?></span>
                    <span class="data-table__line data-table__muted"><?= OptionName::marked($save->reason) ?></span>
                </td>
                <td class="data-table__fit">
                    <?= ViewEscape::escape(CountFormatter::withNoun(count($save->accounts), 'account', 'accounts')) ?>
                    <?php if ($unread > 0): ?>
                        <?= Badge::html($unread . ' not read', $failed ? BadgeTone::Warning : BadgeTone::Muted, small: true, attributes: ['data-tooltip' => $why]) ?>
                    <?php endif; ?>
                </td>
                <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($save->marks())) ?></td>
                <td class="data-table__num settings-col-standard"><?= ViewEscape::escape($size($save->sizeBytes)) ?></td>
                <td class="data-table__actions">
                    <?php if (($restoreRefusals[$save->name] ?? '') !== ''): ?>
                        <button class="btn btn--sm" type="button" aria-disabled="true" data-tooltip="<?= ViewEscape::escape($restoreRefusals[$save->name]) ?>">Restore…</button>
                    <?php else: ?>
                        <button class="btn btn--sm" type="button" data-action="watch-history.open-restore" data-watch-save="<?= ViewEscape::escape($save->name) ?>"
                                aria-haspopup="dialog" aria-controls="watch-history-restore-modal">Restore…</button>
                    <?php endif; ?>
                    <button class="btn btn--sm btn--ghost" type="button" hx-post="<?= ViewEscape::escape($url) ?>/delete"
                            hx-target="#watch-history-table" hx-swap="innerHTML"
                            hx-confirm="Deletes this save of <?= ViewEscape::escape($save->connectionName) ?>. What it holds cannot be put back after that. Nothing changes on the server."
                            data-confirm-title="Delete Watch History" data-confirm-variant="danger" data-confirm-ok="Delete">Delete</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="data-table-foot"><span><?= ViewEscape::escape(CountFormatter::withNoun(count($saves), 'save', 'saves') . ', ' . $size((int) array_sum(array_map(static fn(WatchHistorySave $save): int => $save->sizeBytes, $saves))) . ' on disk') ?></span></div>
<?php endif; ?>
<?php
// Save Watch History in the section header follows the servers the table read now.
$watchHistoryUnavailable = $unavailable;
$watchHistoryButtonOob = true;
include __DIR__ . '/watch-history-save-button.php';
