<?php
declare(strict_types=1);

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Web\Config\Icon;
use App\Web\Presenters\NotificationTargetMark;

/**
 * The Notifications settings page: every stored target, and the dialog that adds and edits
 * one.
 *
 * It is a wide page on the settings shell, with Refresh and Add Target in the header and no
 * rail and no page form. The section is `partials/settings/notifications/target-list.php`,
 * asked for again by `app/settings-notifications` after every write and every delivery the
 * hub reports. The target dialog and the delivery log follow.
 *
 * Variables injected by NotificationController:
 * @var list<array<string, mixed>> $rows the list partial's rows
 * @var string $error the list partial's read failure, or ''
 * @var list<NotificationTargetDescriptor> $targetTypes every installed target type, in module order
 * @var list<array{value: string, label: string, defaults: object, needs: string}> $eventOptions the events a target can receive, each with what it needs while no connection serves it, or ''
 * @var array{tasks: list<array{value: string, label: string, system: bool}>, libraries: list<array{value: string, label: string}>, changes: list<array{value: string, label: string}>} $conditionOptions
 * @var array{path: string, names: list<string>}|null $scriptFolder the scripts folder's path and files
 */

/** @var list<NotificationTargetDescriptor> $targetTypes */
$targetTypes = $targetTypes ?? [];

// The kind picker's cards are the groups an installed type belongs to, in the enum's order,
// and each card's tiles are its types.
$kindPickerId = 'notification-kind-picker';
$kindPickerLead = 'Choose how Tabularr sends its events.';
$kindPickerKinds = [];
foreach (NotificationTargetGroup::cases() as $group) {
    // A type with no logo of its own shows its group's icon, as a custom trigger source does.
    $groupIcon = NotificationTargetMark::groupIcon($group);
    $services = [];
    foreach ($targetTypes as $type) {
        if ($type->group === $group) {
            $services[] = ['value' => $type->kind, 'label' => $type->name, 'note' => '', 'logo' => $type->logo, 'icon' => $type->logo === '' ? $groupIcon : ''];
        }
    }
    if ($services === []) {
        continue;
    }
    $kindPickerKinds[] = [
        'key'      => $group->value,
        'name'     => $group->label(),
        'singular' => $group->label(),
        'title'    => 'Add ' . $group->label() . ' Target',
        'line'     => $group->line(),
        'services' => $services,
    ];
}
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Notifications</h1>
            <p class="settings-header-sub">A target receives the events it subscribes to as each one happens.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button type="button" class="btn btn--ghost" data-recheck="notifications-list"
                    hx-get="/settings/notifications/list" hx-target="#notifications-list" hx-swap="innerHTML">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
            </button>
            <button data-setting-key="notifications.add" type="button" class="btn btn--primary" data-action="notifications.add">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Target
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php // app/settings-notifications fires notifications-refresh after every write, and
        // data-live-morph patches each answer in place, so only the rows that changed are drawn again.?>
        <div id="notifications-list" data-live-morph
             hx-get="/settings/notifications/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="notifications-refresh"
             hx-swap="innerHTML">
            <?php include __DIR__ . '/../../partials/settings/notifications/target-list.php'; ?>
        </div>
    </div>

    <?php include __DIR__ . '/../../partials/settings/notifications/target-modal.php'; ?>
    <?php include __DIR__ . '/../../partials/settings/notifications/deliveries-modal.php'; ?>
</div>
