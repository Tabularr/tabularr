<?php
declare(strict_types=1);

use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\ViewEscape;

/**
 * Title Bar section of the Desktop settings page: whether the window draws its own title bar
 * in the top bar or keeps the system's. It is the shell's segmented control, two radios that
 * `app/desktop-settings` reads by their name. desktop/src/title_bar.rs applies a saved change
 * to every open window. A Mac window keeps the system's title bar, so `data-macos` holds the
 * words the macOS window shows and the choice stays disabled there.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="title-bar">
    <?= $sectionHead('title-bar') ?>
    <div class="card desktop-settings-card">
        <div class="desktop-settings-wait"><?= EmptyState::loading() ?></div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Title Bar</strong>
                <span class="settings-row-desc" data-macos="<?= ViewEscape::escape('A Mac window keeps the title bar macOS draws, with its buttons at the left.'); ?>"><?= OptionLines::html('Every open window changes to this title bar when you save.', [
                    'App' => 'puts Minimize, Maximize, and Close at the right end of the top bar, and the top bar moves the window.',
                    'System' => 'keeps the title bar the operating system draws, above the top bar.',
                ]) ?></span>
            </div>
            <div class="settings-row-value">
                <div class="segmented-control" id="desktop-title-bar" role="radiogroup" aria-label="Title bar">
                    <input type="radio" class="segmented-control__input" id="desktop-title-bar-app" name="desktop-title-bar" value="app" checked disabled>
                    <label class="segmented-control__item" for="desktop-title-bar-app">
                        <span>App</span>
                    </label>
                    <input type="radio" class="segmented-control__input" id="desktop-title-bar-system" name="desktop-title-bar" value="system" disabled>
                    <label class="segmented-control__item" for="desktop-title-bar-system">
                        <span>System</span>
                    </label>
                </div>
            </div>
        </div>

    </div>
</section>
