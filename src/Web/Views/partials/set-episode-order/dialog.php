<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\AppVersion;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\SettingsPath;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ComboField;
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
 * @var ModalArt|null $art The series' artwork when the dialog covers one series, else null.
 * @var string $refusal Why nothing can be set, or ''.
 * @var string $putBackNote Why watch history cannot be put back, or ''.
 * @var string $putBackPlace Where the permission that puts it back is turned on, such as "Plex Permissions in Settings → Connections".
 * @var DateFormatter $dates The request's, so a day follows the date format of Settings.
 * @var array<int, KeptOrderSummary> $kept What was kept of each series in the order asked for, by title id.
 * @var list<int> $checked The series a person checked before the dialog was drawn again.
 * @var int $pageSize Series on one page of the dialog for several.
 */

// The type of the server shown, such as Plex or Jellyfin, which the title and the sentences name.
$serverType = $connection === null ? 'Media Servers' : OrderServer::labelOf($connection);
$optionName = static fn(string $text): string => '<span class="option-name">' . ViewEscape::escape($text) . '</span>';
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
$server = $connection->name ?? 'Plex';
$connectionUrl = AppLink::url(SettingsDestination::Connections, query: [ConnectionsController::OPEN_PARAMETER => $connection->id ?? '']);
$several = count($targets) > 1;
$subject = match (true) {
    $targets === [] => '',
    !$several       => $targets[0]->name . ', in ' . $server . '.',
    $group !== null => CountFormatter::withNoun(count($targets), 'series', 'series') . ' of ' . $group->label() . ', in ' . $server . '.',
    default         => CountFormatter::withNoun(count($targets), 'series', 'series') . ', in ' . $server . '.',
};
$about = match (true) {
    $mode === SetEpisodeOrderController::PIN => ' Sets each series to the TVDB order it follows today, so a change of the library\'s default does not reach it.',
    // The help for several series stands at the top, over the list it is about.
    $several                                 => ' No file on your disks changes. Each series is read from ' . $serverType . ' again when the task runs, and one whose order is no longer offered is left out.',
    default                                  => ' No file on your disks changes.',
};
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
                <?php if ($subject !== ''): ?>
                    <p class="modal-description"<?= $several ? ' data-set-order-on="choose"' : '' ?>><?= ViewEscape::escape(trim($art !== null ? $about : $subject . $about)) ?></p>
                <?php endif; ?>
                <?php // Why Compare Episodes opened the dialog rather than set the order at once, filled by `app/set-episode-order`.?>
                <?= Callout::html('', CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['data-set-order-why' => true, 'hidden' => true]) ?>
                <?php if ($titleIds === [] && $mode === SetEpisodeOrderController::UNDO): ?>
                    <?= Callout::html('Each order was changed on its media server after Tabularr set it, or its series is no longer in the library, so none can be undone.', CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php elseif ($connection === null): ?>
                    <?= Callout::html('None of the media servers whose episode orders Tabularr sets holds ' . (count($titleIds) === 1 ? 'this series' : 'these series') . '.', CalloutTone::Info, Icon::StatusInfo, small: true) ?>
                <?php elseif ($refusal !== ''): ?>
                    <?= Callout::html(
                        $optionName(ConnectionChange::EpisodeOrders->label()) . ' is off in ' . ViewEscape::escape(AppVersion::NAME . "'s ") . $optionName($connection->name) . ' connection. Turn it on under ' . ViewEscape::escape(ConnectionChange::heading($connection->type)) . ' in ' . ViewEscape::escape(SettingsPath::Connections->value) . '.',
                        CalloutTone::Warning,
                        Icon::Locked,
                        small: true,
                        trailing: '<a class="btn btn--sm" href="' . ViewEscape::escape($connectionUrl) . '">Open Connections</a>',
                    ) ?>
                <?php endif; ?>
                <?php if (count($connections) > 1): ?>
                    <div class="field"<?= $several ? ' data-set-order-on="choose"' : '' ?>>
                        <label for="set-episode-order-connection-input">Media Server</label>
                        <?= ComboField::html(
                            array_map(static fn($choice): array => ['value' => $choice->id, 'label' => $choice->name], array_values($connections)),
                            $connection?->id ?? '',
                            ['className' => 'combobox--fit', 'changeEvent' => true],
                            ['id' => 'set-episode-order-connection', 'data-action-change' => 'set-episode-order.connection'],
                        ) ?>
                    </div>
                <?php endif; ?>
                <?php if ($several): ?>
                    <?php require __DIR__ . '/several.php'; ?>
                <?php elseif ($targets !== []): ?>
                    <div data-set-order-series="<?= (int) $targets[0]->titleId ?>" data-set-order-wish="<?= ViewEscape::escape($wish) ?>"><?= EmptyState::loading('Reading the series from ' . $serverType . '…', attributes: ['data-set-order-waiting' => 'Reading the series from ' . $serverType . '…']) ?></div>
                <?php endif; ?>
                <?php if ($targets !== [] && $refusal === ''): ?>
                    <?php if ($several): ?><div class="so-stack" data-set-order-on="confirm" hidden><?php endif; ?>
                    <?php /* `app/set-episode-order` shows the box once a series the dialog would send can have its watch marks moved, and the sentence once none can. */ ?>
                    <div class="so-checks" data-set-order-preserve-box hidden>
                        <div class="field">
                            <div class="so-preserve">
                                <label class="field-check"><input type="checkbox" id="set-episode-order-preserve" checked data-set-order-writes="<?= $putBackNote === '' ? '1' : '0' ?>"> <?= $several ? 'Preserve Watch History for These Series' : 'Preserve Watch History for This Series' ?></label>
                                <?= LearnMore::html(HelpSubject::EpisodeOrderWatchHistory->topic(), $helpTopics ?? null, 'Why do I need to save watch history?') ?>
                            </div>
                            <span class="field-help"><?= $several
                                ? 'Saves what every account watched of each series whose order change can move it, and puts back what the change moved.'
                                : 'Saves what every account watched of this series before the change, and puts back what the change moved.' ?> The save is listed on <?= OptionName::html(SettingsPath::Backups->value) ?>, and an account Tabularr cannot read is named when the order is set. <?= LearnMore::html(HelpSubject::EpisodeOrderUnreadAccounts->topic(), $helpTopics ?? null, 'Why can some accounts not be put back?') ?></span>
                            <?php if ($putBackNote !== ''): ?>
                                <span class="field-help"><?= OptionName::html(ConnectionChange::WatchHistory->label()) ?> is off in <?= ViewEscape::escape(AppVersion::NAME . "'s ") ?><?= OptionName::html($connection->name ?? '') ?> connection, so Tabularr saves the marks and puts nothing back. Turn it on under <?= ViewEscape::escape($putBackPlace) ?> before you set the order, and Tabularr puts back what the change moves.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <p class="field-help" data-set-order-untouched hidden><?= $several
                        ? 'Watch history stays as it is, because no file of the chosen series becomes a different episode.'
                        : 'Watch history stays as it is, because no file becomes a different episode.' ?></p>
                    <?php if ($several): ?></div><?php endif; ?>
                <?php endif; ?>
                <?php if ($mode === SetEpisodeOrderController::PIN): ?>
                    <?= Callout::html(ViewEscape::escape(EpisodeOrderLine::tvdbDataWarning($dates)), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                <?php endif; ?>
                <?= InlineStatus::html('', attributes: ['data-set-order-status' => true, 'role' => 'status']) ?>
            </div>
        </div>
        <?php if ($several): ?>
            <?php // Back leads on the left in step two and among one series' episodes, and Review and Set Order replace each other as the commit.?>
            <div class="modal-footer modal-footer--split">
                <button class="btn btn--ghost" type="button" data-action="set-episode-order.back" data-set-order-on="detail confirm" hidden><?= Icon::Back->html() ?> Back</button>
                <div class="modal-footer__actions">
                    <button class="btn btn--ghost" type="button" data-action="modal.remove" data-set-order-on="choose">Cancel</button>
                    <button class="btn btn--ghost" type="button" data-action="set-episode-order.dry-run" data-set-order-dry-run data-set-order-on="confirm" hidden disabled>Dry Run</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.review" data-set-order-review data-set-order-on="choose detail" hidden disabled>Review</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.start" data-set-order-commit data-set-order-label="<?= ViewEscape::escape($commit) ?>" data-set-order-on="confirm" hidden disabled><?= ViewEscape::escape($commit) ?></button>
                </div>
            </div>
        <?php else: ?>
            <?php // Back shows when Compare Episodes opened the dialog, and leads back to it on the same order.?>
            <div class="modal-footer modal-footer--split">
                <button class="btn btn--ghost" type="button" data-action="set-episode-order.to-compare" data-set-order-to-compare hidden><?= Icon::Back->html() ?> Back</button>
                <div class="modal-footer__actions">
                    <button class="btn btn--ghost" type="button" data-action="modal.remove">Cancel</button>
                    <button class="btn btn--primary" type="button" data-action="set-episode-order.start" data-set-order-commit data-set-order-label="<?= ViewEscape::escape($commit) ?>" disabled><?= ViewEscape::escape($commit) ?></button>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
