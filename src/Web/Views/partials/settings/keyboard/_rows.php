<?php
declare(strict_types=1);

use App\Web\Config\CommandKey;
use App\Web\Config\Icon;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardShortcut;
use App\Web\Config\KeyboardShortcutGroup;
use App\Web\Config\KeyboardShortcutSurface;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\KeyCaps;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The rows of one section of Settings → Keyboard: each command in `$group` with its keys,
 * Change, and Reset when the keys differ from the defaults, then the section's fixed keys.
 *
 * @var KeyboardShortcutGroup $group The section being drawn.
 * @var array<string, list<string>> $bindings The effective chords, keyed by command id.
 */
?>
<?php foreach (KeyboardShortcut::cases() as $command): ?>
    <?php if ($command->group() !== $group) {
        continue;
    } ?>
    <?php
    $chords = $bindings[$command->value] ?? [];
    $desktop = $command->surface() === KeyboardShortcutSurface::Desktop;
    $changed = $chords !== $command->defaultChords();
    ?>
    <div class="settings-row keyboard-row<?= $desktop ? ' keyboard-row--desktop' : '' ?>"
         data-setting-key="<?= ViewEscape::escape($command->settingKey()) ?>"
         data-keyboard-command="<?= ViewEscape::escape($command->value) ?>"
         data-keyboard-label="<?= ViewEscape::escape($command->label()) ?>">
        <div class="settings-row-key">
            <span class="settings-row-heading">
                <strong><?= ViewEscape::escape($command->label()) ?></strong>
                <?php if ($desktop): ?>
                    <?= Badge::html('Desktop App', BadgeTone::Neutral, small: true, attributes: ['data-tooltip' => 'Runs only in the desktop app, because a browser tab leaves these keys to the browser.']) ?>
                <?php endif; ?>
            </span>
            <span class="settings-row-desc"><?= $command->shortcutDescriptionHtml() ?></span>
        </div>
        <div class="settings-row-value keyboard-row-value">
            <span class="keyboard-keys"><?= KeyCaps::html($chords) ?></span>
            <button type="button" class="btn btn--sm btn--ghost" data-keyboard-change
                    aria-haspopup="dialog" aria-controls="keyboard-capture">Change</button>
            <?php if ($changed): ?>
                <button type="button" class="btn btn--sm btn--ghost btn--icon" data-tooltip="Reset to <?= ViewEscape::escape($command->defaultChords() === [] ? 'No Key' : implode(' or ', array_map(static fn(string $chord): string => KeyboardChord::display($chord, CommandKey::current()), $command->defaultChords()))) ?>"
                        aria-label="Reset <?= ViewEscape::escape($command->label()) ?>"
                        hx-post="/settings/keyboard/bindings" hx-target="#keyboard-shortcuts" hx-swap="outerHTML"
                        hx-vals="<?= ViewEscape::jsonAttribute(['change' => 'reset', 'command' => $command->value]) ?>">
                    <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
<?php foreach ($group->fixedKeys() as $fixed): ?>
    <div class="settings-row keyboard-row" data-setting-key="<?= ViewEscape::escape($fixed['key']) ?>">
        <div class="settings-row-key">
            <strong><?= ViewEscape::escape($fixed['label']) ?></strong>
            <span class="settings-row-desc"><?= OptionName::marked($fixed['description']) ?></span>
        </div>
        <div class="settings-row-value keyboard-row-value">
            <span class="keyboard-keys"><?= KeyCaps::html($fixed['chords']) ?></span>
        </div>
    </div>
<?php endforeach; ?>
