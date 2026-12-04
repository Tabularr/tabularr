<?php
declare(strict_types=1);

use App\Web\Config\KeyboardShortcutGroup;
use App\Web\Presenters\ViewEscape;

/**
 * Every command on Settings → Keyboard, by group, with its keys and the buttons that change them.
 *
 * It is the page's swap target. Each save answers with this partial, and `app/settings-keyboard`
 * hands `data-keyboard-bindings` to `app/shortcuts`, so the tab that saved uses the new keys at once.
 * A desktop command's row carries `keyboard-row--desktop`, which a browser tab dims. There is
 * one section per {@see KeyboardShortcutGroup} case, named here so the rail can reach each id.
 *
 * @var array<string, list<string>> $bindings The effective chords, keyed by command id.
 */

require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */
?>
<div id="keyboard-shortcuts" class="keyboard-shortcuts" data-keyboard-bindings="<?= ViewEscape::jsonAttribute($bindings) ?>">
    <section class="settings-section" id="page-navigation">
        <?= $sectionHead('page-navigation') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Navigation; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>

    <section class="settings-section" id="table">
        <?= $sectionHead('table') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Table; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>

    <section class="settings-section" id="selection">
        <?= $sectionHead('selection') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Selection; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>

    <section class="settings-section" id="files">
        <?= $sectionHead('files') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Files; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>

    <section class="settings-section" id="builders">
        <?= $sectionHead('builders') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Builders; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>

    <section class="settings-section" id="window">
        <?= $sectionHead('window') ?>
        <div class="card">
            <?php $group = KeyboardShortcutGroup::Window; include __DIR__ . '/_rows.php'; ?>
        </div>
    </section>
</div>
