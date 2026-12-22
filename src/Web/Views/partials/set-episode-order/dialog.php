<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\AppVersion;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\Web\Config\Icon;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Set Episode Order, Pin to TVDB, and Undo Episode Order dialogs, POST /partials/set-episode-order,
 * whose title names the type of the media server shown, such as Set Episode Order in Jellyfin.
 *
 * One series is read from the media server at once, and several fill one after another, so the server is not asked
 * for everything together. `app/set-episode-order` reads them, counts the checked ones, and starts the task.
 * The dialog for several goes in two steps: a person chooses each series' order, and Review shows
 * only the series to send before Set Order. It starts for one series at a time, with
 * `data-set-order-pick` "one" and no boxes, so each row's Review opens that series' page, whose
 * Review leads to step two for that series alone. Choose Several turns it to "several" and shows the
 * boxes, for a run of many series. Each part that belongs to one step carries `data-set-order-on`
 * with the steps it shows in, "choose", "detail" for one series' page, and "confirm", and the script
 * shows the parts of the step the dialog is at.
 *
 * @var string $mode One of the controller's dialogs.
 * @var EpisodeOrderGroup|null $group The Metadata Matches group it was opened for.
 * @var list<int> $titleIds
 * @var list<Connection> $connections The media servers that hold a series of these.
 * @var Connection|null $connection The one shown.
 * @var list<OrderTarget> $targets
 * @var string $wish The order each series is asked to follow, '' for none yet.
 * @var array<int, string> $wishes The order a series is asked to follow where it is not `$wish`, by title id, as Edit Options on a dry run opens the dialog.
 * @var bool $preserve Whether Preserve Watch History starts checked, which it does unless Edit Options opens the dialog on a dry run that did not save it.
 * @var ModalArt|null $art The series' artwork when the dialog covers one series, else null.
 * @var string $refusal Why nothing can be set, or ''.
 * @var string $putBackNote Why watch history cannot be put back, or ''.
 * @var string $putBackPlace The sentence that says where the permission that puts it back is turned on, such as "Open Lab Plex on the Connections page of Settings, and turn on Allow Writing Watch History under Plex Permissions.".
 * @var DateFormatter $dates The request's, so a day follows the date format of Settings.
 * @var array<int, KeptOrderSummary> $kept What was kept of each series in the order asked for, by title id.
 * @var list<int> $checked The series a person checked before the dialog was drawn again.
 * @var int $pageSize Series on one page of the dialog for several.
 */

// The type of the server shown, such as Plex or Jellyfin, which the title and the sentences name.
$serverType = $connection === null ? 'Media Servers' : OrderServer::labelOf($connection);
$title = match ($mode) {
    SetEpisodeOrderController::PIN  => 'Pin to TVDB',
    SetEpisodeOrderController::UNDO => 'Undo Episode Order',
    default                         => match ($serverType) {
        'Plex'     => 'Set Episode Order in Plex',
        'Jellyfin' => 'Set Episode Order in Jellyfin',
        'Emby'     => 'Set Episode Order in Emby',
        default    => 'Set Episode Order in Media Servers',
    },
};
$art = ($art ?? null) instanceof ModalArt ? $art : null;
/** @var array<int, string> $wishes */
$wishes = $wishes ?? [];
$preserve = $preserve ?? true;
$server = $connection->name ?? 'Plex';
$several = count($targets) > 1;
$subject = match (true) {
    $targets === [] => '',
    !$several       => $targets[0]->name . ', in ' . $server . '.',
    $group !== null => CountFormatter::withNoun(count($targets), 'series', 'series') . ' of ' . $group->label() . ', in ' . $server . '.',
    default         => CountFormatter::withNoun(count($targets), 'series', 'series') . ', in ' . $server . '.',
};
// That no file on disk changes stands in the footer, beside the button it is about.
$about = match (true) {
    $mode === SetEpisodeOrderController::PIN => ' Sets each series to the TVDB order it follows today, so a change of the library\'s default does not reach it.',
    // The help for several series stands at the top, over the list it is about.
    $several                                 => ' A series whose order ' . $serverType . ' no longer lists when the task runs is left out.',
    default                                  => '',
};
// For one series the Media Server menu and the refusal stand in the strip over the list, which series.php draws.
$serverInStrip = !$several && $targets !== [];
$commit = match ($mode) {
    SetEpisodeOrderController::PIN  => 'Pin to TVDB',
    SetEpisodeOrderController::UNDO => 'Undo Order',
    default                         => 'Set Order',
};
?>
<div class="modal-backdrop" id="set-episode-order-modal" data-modal-dismiss="removeModal" data-on-mount="modal.escape">
    <div class="modal-content modal-size--wide" role="dialog" aria-modal="true" aria-labelledby="set-episode-order-title"
         data-set-order="<?= ViewEscape::escape($mode) ?>" data-set-order-server="<?= ViewEscape::escape($serverType) ?>" data-set-order-connection="<?= ViewEscape::escape($connection->id ?? '') ?>"
         data-set-order-group="<?= ViewEscape::escape($group->value ?? '') ?>" data-set-order-titles="<?= ViewEscape::escape($group === null ? implode(',', $titleIds) : '') ?>"
         data-set-order-page-size="<?= (int) $pageSize ?>" data-set-order-read-batch="<?= SettingsRegistry::SET_EPISODE_ORDER_READ_BATCH ?>"
         <?= $several ? 'data-set-order-pick="one"' : '' ?> <?= $refusal === '' && $connection !== null ? 'data-set-order-allowed' : '' ?> data-on-mount="set-episode-order.opened">
        <?php if ($art !== null): ?>
            <?php
            $artTitleHtml = ModalChrome::title($title, $mode === SetEpisodeOrderController::PIN ? Icon::Pin : Icon::EpisodeOrder, 'set-episode-order-title');
            $artActionsHtml = ModalChrome::help(HelpDialog::SetEpisodeOrder, $helpTopics ?? null) . ModalChrome::close('Close', ['data-action' => 'modal.remove']);
            require __DIR__ . '/../modal-art-header.php';
            ?>
        <?php else: ?>
            <div class="modal-header">
                <div class="modal-header__main">
                    <?= ModalChrome::title($title, $mode === SetEpisodeOrderController::PIN ? Icon::Pin : Icon::EpisodeOrder, 'set-episode-order-title') ?>
                </div>
                <div class="modal-header__actions">
                    <?= ModalChrome::help(HelpDialog::SetEpisodeOrder, $helpTopics ?? null) ?>
                    <?= ModalChrome::close('Close', ['data-action' => 'modal.remove']) ?>
                </div>
            </div>
        <?php endif; ?>
        <?php // One series keeps its settings, Preserve Watch History, and the status in sight, and only its list scrolls.?>
        <div class="modal-body modal-body--scrollable<?= !$several && $targets !== [] ? ' so-body--one' : '' ?>">
            <div class="so-stack">
                <?php $description = trim($art !== null ? $about : $subject . $about); ?>
                <?php if ($subject !== '' && $description !== ''): ?>
                    <p class="modal-description"<?= $several ? ' data-set-order-on="choose"' : '' ?>><?= OptionName::marked($description) ?></p>
                <?php endif; ?>
                <?php if ($titleIds === [] && $mode === SetEpisodeOrderController::UNDO): ?>
                    <?= Callout::html('Each order was changed on its media server after Tabularr set it, or its series is no longer in the library, so none can be undone.', CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php elseif ($connection === null): ?>
                    <?= Callout::html('None of the media servers whose episode orders Tabularr sets holds ' . (count($titleIds) === 1 ? 'this series' : 'these series') . '.', CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php elseif ($refusal !== '' && !$serverInStrip): ?>
                    <?php $refused = $connection; require __DIR__ . '/refusal.php'; ?>
                <?php endif; ?>
                <?php $serverChoices = $connections; $serverChosen = $connection->id ?? ''; ?>
                <?php if (count($connections) > 1 && !$serverInStrip): ?>
                    <?php require __DIR__ . '/server.php'; ?>
                <?php endif; ?>
                <?php if ($several): ?>
                    <?php require __DIR__ . '/several.php'; ?>
                <?php elseif ($targets !== []): ?>
                    <?php // Until the series is read, the strip holds only the Media Server menu and the refusal, so both work while it reads and after it fails.?>
                    <div data-set-order-series="<?= (int) $targets[0]->titleId ?>" data-set-order-wish="<?= ViewEscape::escape($wishes[$targets[0]->titleId] ?? $wish) ?>">
                        <div class="so-stack so-one">
                            <?php if (count($connections) > 1 || ($refusal !== '' && $connection !== null)): ?>
                                <div class="so-plan so-plan--server">
                                    <?php if (count($connections) > 1): ?><?php $serverInStrip = true; require __DIR__ . '/server.php'; ?><?php endif; ?>
                                    <?php if ($refusal !== '' && $connection !== null): ?><?php $refused = $connection; ?><div class="so-plan__row"><?php require __DIR__ . '/refusal.php'; ?></div><?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?= EmptyState::loading('Reading the series from ' . $serverType . '…', attributes: ['data-set-order-waiting' => 'Reading the series from ' . $serverType . '…']) ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($targets !== [] && $refusal === ''): ?>
                    <?php if ($several): ?><div class="so-stack" data-set-order-on="confirm" hidden><?php endif; ?>
                    <?php /* `app/set-episode-order` shows the box once a series the dialog would send can have its watch marks moved, and the sentence once none can. */ ?>
                    <div class="so-checks" data-set-order-preserve-box hidden>
                        <div class="field">
                            <div class="so-preserve">
                                <label class="field-check"><input type="checkbox" id="set-episode-order-preserve"<?= $preserve ? ' checked' : '' ?> data-set-order-writes="<?= $putBackNote === '' ? '1' : '0' ?>"> <?= $several ? 'Preserve Watch History for These Series' : 'Preserve Watch History for This Series' ?></label>
                                <?= LearnMore::html(HelpSubject::EpisodeOrderWatchHistory->topic(), $helpTopics ?? null, 'Why do I need to save watch history?') ?>
                            </div>
                            <span class="field-help"><?= $several
                                ? 'Saves what every account watched of each series whose order change can move it, and puts back what the change moved.'
                                : 'Saves what every account watched of this series before the change, and puts back what the change moved.' ?> <?= LearnMore::html(HelpSubject::EpisodeOrderUnreadAccounts->topic(), $helpTopics ?? null, 'Why can some accounts not be put back?') ?></span>
                            <?php if ($putBackNote !== ''): ?>
                                <span class="field-help"><?= OptionName::html(ConnectionChange::WatchHistory->label()) ?> is off in <?= ViewEscape::escape(AppVersion::NAME . "'s ") ?><?= OptionName::html($connection->name ?? '') ?> connection, so Tabularr puts nothing back. <?= ViewEscape::escape(rtrim($putBackPlace, '.')) ?> before you set the order.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <p class="field-help" data-set-order-untouched hidden><?= $several
                        ? 'Watch history stays as it is, because each file of the chosen series keeps its own watch marks.'
                        : 'Watch history stays as it is, because each file keeps its own watch marks.' ?></p>
                    <?php if ($several): ?></div><?php endif; ?>
                <?php endif; ?>
                <?php if ($mode === SetEpisodeOrderController::PIN): ?>
                    <?= Callout::html(OptionName::marked(EpisodeOrderLine::tvdbDataWarning($dates)), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                <?php endif; ?>
                <?= InlineStatus::html('', attributes: ['data-set-order-status' => true, 'role' => 'status']) ?>
            </div>
        </div>
        <?php if ($several): ?>
            <?php // Back leads on the left in step two and among one series' episodes, and Review and Set Order replace each other as the commit.?>
            <div class="modal-footer modal-footer--split">
                <button class="btn btn--ghost" type="button" data-action="set-episode-order.back" data-set-order-on="detail confirm" hidden><?= Icon::Back->html() ?> Back</button>
                <div class="modal-footer__actions">
                    <span class="so-footnote">No file on your disks changes.</span>
                    <button class="btn btn--ghost" type="button" data-action="modal.remove" data-set-order-on="choose">Cancel</button>
                    <button class="btn btn--ghost" type="button" data-action="set-episode-order.dry-run" data-set-order-dry-run data-set-order-on="confirm" hidden disabled>Dry Run</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.review" data-set-order-review data-set-order-on="choose detail" hidden disabled>Review</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.start" data-set-order-commit data-set-order-label="<?= ViewEscape::escape($commit) ?>" data-set-order-on="confirm" hidden disabled><?= ViewEscape::escape($commit) ?></button>
                </div>
            </div>
        <?php else: ?>
            <?php // One series has no step to go back to, so its actions take the whole footer, ending at its right edge, with Dry Run beside the commit as several series have it.?>
            <div class="modal-footer modal-footer--split">
                <div class="modal-footer__actions">
                    <span class="so-footnote">No file on your disks changes.</span>
                    <button class="btn btn--ghost" type="button" data-action="modal.remove">Cancel</button>
                    <button class="btn btn--ghost" type="button" data-action="set-episode-order.dry-run" data-set-order-dry-run disabled>Dry Run</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.start" data-set-order-commit data-set-order-label="<?= ViewEscape::escape($commit) ?>" disabled><?= ViewEscape::escape($commit) ?></button>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
