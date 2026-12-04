<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * Save Watch History in the header of the Watch History section, which the section draws with the
 * page and the Watch History table sends again out of band with each of its answers, so a media
 * server added or turned on in another tab lights it up when the table is read again.
 *
 * With no media server to read from, it is drawn unavailable with the reason in its tooltip, the
 * way Tabularr marks every button it holds back: `aria-disabled` rather than `disabled`, so the
 * keyboard still reaches it and a screen reader hears the reason, and no action, so pressing it
 * does nothing.
 *
 * @var string $watchHistoryUnavailable Why no watch history can be saved, or '' when it can.
 * @var bool $watchHistoryButtonOob Whether the button is sent out of band with the table.
 */
$watchHistoryUnavailable = Cast::toString($watchHistoryUnavailable ?? '');
$watchHistoryButtonOob = ($watchHistoryButtonOob ?? false) === true ? ' hx-swap-oob="true"' : '';
?>
<?php if ($watchHistoryUnavailable !== ''): ?>
    <button id="watch-history-save" data-setting-key="backups.save_watch_history" data-setting-section="watch-history" class="btn btn--sm btn--primary" type="button"
            aria-disabled="true" data-tooltip="<?= ViewEscape::escape($watchHistoryUnavailable) ?>"<?= $watchHistoryButtonOob ?>>
        <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Save Watch History
    </button>
<?php else: ?>
    <button id="watch-history-save" data-setting-key="backups.save_watch_history" data-setting-section="watch-history" class="btn btn--sm btn--primary" type="button" data-action="watch-history.open-save"
            aria-haspopup="dialog" aria-controls="watch-history-save-modal"<?= $watchHistoryButtonOob ?>>
        <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Save Watch History
    </button>
<?php endif; ?>
