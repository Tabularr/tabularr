<?php
declare(strict_types=1);

use App\Web\Config\KeyboardShortcut;
use App\Web\Config\KeyboardShortcutGroup;
use App\Web\Config\KeyboardShortcutSurface;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\KeyCaps;
use App\Web\Presenters\ViewEscape;

/**
 * The body of the shortcuts dialog: every command and its keys, in the groups and order of
 * Settings → Keyboard, with each group's fixed keys last.
 *
 * A row's description is its tooltip. A desktop command's row carries
 * `shortcut-help-row--desktop`, which a browser tab dims, as Settings → Keyboard does.
 *
 * @var array<string, list<string>> $bindings The effective chords, keyed by command id.
 */
?>
<div class="shortcut-help">
    <?php foreach (KeyboardShortcutGroup::cases() as $group): ?>
        <section class="shortcut-help-group" aria-labelledby="shortcut-help-group-<?= ViewEscape::escape($group->value) ?>">
            <h3 class="shortcut-help-group-title" id="shortcut-help-group-<?= ViewEscape::escape($group->value) ?>"><?= ViewEscape::escape($group->label()) ?></h3>
            <dl class="shortcut-help-list">
                <?php foreach (KeyboardShortcut::cases() as $command): ?>
                    <?php if ($command->group() !== $group) {
                        continue;
                    } ?>
                    <?php $desktop = $command->surface() === KeyboardShortcutSurface::Desktop; ?>
                    <div class="shortcut-help-row<?= $desktop ? ' shortcut-help-row--desktop' : '' ?>" data-tooltip="<?= ViewEscape::escape($command->description()) ?>">
                        <dt class="shortcut-help-name">
                            <?= ViewEscape::escape($command->label()) ?>
                            <?php if ($desktop): ?>
                                <?= Badge::html('Desktop App', BadgeTone::Neutral, small: true) ?>
                            <?php endif; ?>
                        </dt>
                        <dd class="shortcut-help-keys"><?= KeyCaps::html($bindings[$command->value] ?? []) ?></dd>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($group->fixedKeys() as $fixed): ?>
                    <div class="shortcut-help-row" data-tooltip="<?= ViewEscape::escape($fixed['description']) ?>">
                        <dt class="shortcut-help-name"><?= ViewEscape::escape($fixed['label']) ?></dt>
                        <dd class="shortcut-help-keys"><?= KeyCaps::html($fixed['chords']) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>
    <?php endforeach; ?>
</div>
