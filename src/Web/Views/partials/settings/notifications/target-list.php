<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetDescriptor;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\NotificationTargetMark;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Targets section of the Notifications settings page, rendered into
 * `#notifications-list` and again after every write and every delivery the hub reports.
 *
 * One `.data-table` in a flush card. A row is `.notifications-row`, whose
 * `data-notification-target` holds the fields the dialog opens on. Stored secrets travel as
 * flags only. `app/settings-notifications` reads the row for its switch and its kebab:
 * Deliveries, Send Test, Edit and Delete. Latest Delivery is the target's newest delivery.
 *
 * Variables injected by NotificationController:
 * @var list<array{target: NotificationTarget, typeName: string, type: ?NotificationTargetDescriptor, events: list<string>, problem: string, latest: ?NotificationDelivery, dialog: array<string, mixed>}> $rows
 * @var string $error
 */

/** @var list<array{target: NotificationTarget, typeName: string, type: ?NotificationTargetDescriptor, events: list<string>, problem: string, latest: ?NotificationDelivery, dialog: array<string, mixed>}> $rows */
$rows = is_array($rows ?? null) ? $rows : [];
$error = Cast::toString($error ?? '');
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */

$rowActions = [
    'icon'    => Icon::MoreActions->classes(),
    'options' => [
        ['value' => 'deliveries', 'label' => 'Deliveries', 'icon' => Icon::History->classes()],
        ['value' => 'test', 'label' => 'Send Test', 'icon' => Icon::SendTest->classes()],
        ['value' => 'edit', 'label' => 'Edit', 'icon' => Icon::EditItem->classes()],
        ['value' => 'delete', 'label' => 'Delete', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()],
    ],
];
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>

<section class="settings-section" id="targets">
    <?= $sectionHead('targets') ?>
    <div class="card card--flush">
        <?php if ($rows === []): ?>
            <p class="data-table-caption">No targets yet. <?= OptionName::html('Add Target') ?> sends Tabularr's events to a webhook, a chat channel, a phone, or a script.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--inset">
                <thead>
                <tr>
                    <th class="notifications-target">Target</th>
                    <th class="data-table__fit">Type</th>
                    <th class="notifications-events settings-col-wide">Events</th>
                    <th class="data-table__fit settings-col-standard">Latest Delivery</th>
                    <th class="data-table__fit">Enabled</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $target = $row['target'];
                    $latest = $row['latest'];
                    ?>
                    <tr id="notification-target-<?= (int) $target->id ?>" class="notifications-row<?= $target->isEnabled ? '' : ' is-disabled' ?>"
                        data-notification-target="<?= ViewEscape::jsonAttribute($row['dialog']) ?>"<?= RowMenu::row('actions', $target->name) ?>>
                        <td class="data-table__fill notifications-target">
                            <span class="notifications-identity">
                                <?= NotificationTargetMark::html($row['type'], $target->kind) ?>
                                <span class="notifications-identity__text">
                                    <span class="data-table__line"<?= ValueTitle::attribute($target->name) ?>><span class="notifications-name"><?= ViewEscape::name($target->name) ?></span></span>
                                    <?php if ($row['problem'] !== ''): ?>
                                        <span class="data-table__line" role="note" tabindex="0" data-tooltip="<?= ViewEscape::escape($row['problem']) ?>"><span class="notifications-problem"><?= StateDot::html(StateDotTone::Warning) ?> <?= ViewEscape::escape($row['problem']) ?></span></span>
                                    <?php endif; ?>
                                </span>
                            </span>
                        </td>
                        <td class="data-table__fit data-table__muted"><?= ViewEscape::name($row['typeName']) ?></td>
                        <td class="data-table__fill notifications-events settings-col-wide">
                            <?php if ($row['events'] === []): ?>
                                <span class="data-table__none">No events</span>
                            <?php else: ?>
                                <span class="data-table__line"<?= ValueTitle::attribute(implode(', ', $row['events'])) ?>><?= ViewEscape::escape(implode(', ', $row['events'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit settings-col-standard">
                            <?php if ($latest === null): ?>
                                <span class="data-table__none">Never</span>
                            <?php else: ?>
                                <span class="data-table__line"<?= $latest->lastError !== null ? ' data-tooltip="' . ViewEscape::escape($latest->lastError) . '"' : '' ?>><span class="notifications-state"><?= StateDot::html(StateDotTone::forNotificationDelivery($latest->state)) ?><?= ViewEscape::escape($latest->state->label()) ?></span></span>
                                <span class="data-table__line data-table__muted"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($latest->finishedAt ?? $latest->createdAt) : ViewEscape::escape($latest->finishedAt ?? $latest->createdAt) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit">
                            <?= ToggleSwitch::html($target->isEnabled, [
                                'data-action-change' => 'notifications.toggle',
                                'aria-label'         => 'Enable ' . $target->name,
                            ], small: true) ?>
                        </td>
                        <td class="data-table__actions"><div id="notification-actions-<?= ViewEscape::escape($target->id) ?>" class="notifications-actions-combo" data-script-filled data-menu-name="<?= ViewEscape::escape($target->name) ?>" data-notification-combo="<?= ViewEscape::jsonAttribute($rowActions) ?>"></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
