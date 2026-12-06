<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * The Keyboard settings page: every command, the keys that run it, and the controls that change them.
 *
 * There is no form and no Save button. Change, Reset and Reset All each save at once through
 * `POST /settings/keyboard/bindings`, which answers with the list. `ui.keyboard_shortcuts` stores
 * only what differs from the defaults, and {@see \App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings}
 * is its one reader and writer. docs/KEYBOARD_SHORTCUTS.md, "Rebinding".
 *
 * @var array<string, list<string>> $bindings The effective chords, keyed by command id.
 */

require __DIR__ . '/../../partials/settings/keyboard/_sections.php';
/** @var callable(string=): string $shellRail */
?>
<div class="settings-page">

    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Keyboard</h1>
            <p class="settings-header-sub">The keys that run each command. A change saves at once.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button data-setting-key="keyboard.reset_all" type="button" class="btn btn--ghost"
                    hx-post="/settings/keyboard/bindings" hx-vals='{"change":"reset-all"}'
                    hx-target="#keyboard-shortcuts" hx-swap="outerHTML"
                    hx-confirm="Every command gets its default keys back."
                    data-confirm-title="Reset All Keys" data-confirm-ok="Reset All" data-confirm-variant="danger">
                <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i> Reset All
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php include __DIR__ . '/../../partials/settings/keyboard/shortcuts.php'; ?>
    </div>

    <?= $shellRail() ?>

    <?php include __DIR__ . '/../../partials/settings/keyboard/capture-popover.php'; ?>

</div>
