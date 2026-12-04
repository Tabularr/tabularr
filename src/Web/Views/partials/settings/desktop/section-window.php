<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\Presenters\Callout;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * Window section of the Desktop settings page: what closing the window and signing in do
 * to the Server. Every switch is read and written over the Tauri bridge by
 * `app/desktop-settings`. On an install where no switch has an effect, that module keeps them
 * disabled and fills `#desktop-window-note` with the reason. The switches render the defaults
 * and carry no hidden field, because Save sends their state over the bridge.
 *
 * On Linux the Server is a system service and the switches are about the window's tray icon,
 * so each row carries its Linux label in `data-linux-label` and each description its Linux
 * words in `data-linux`, which that module shows in the Linux window. The macOS window shows
 * `data-macos-label` and `data-macos` the same way, because a Mac app stays in the Dock. The
 * sign-in row's `data-service-label` and `data-service` are its words on a Windows service,
 * where the switch opens the window and the tray icon because the Server starts with Windows.
 * The tray menus offer the sign-in switch in the same words.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="window">
    <?= $sectionHead('window') ?>
    <?= Callout::html('', small: true, attributes: ['id' => 'desktop-window-note']) ?>
    <div class="card desktop-settings-card">
        <div class="desktop-settings-wait"><?= EmptyState::loading() ?></div>

        <div class="settings-row" data-setting-key="desktop.keep_running">
            <div class="settings-row-key" data-linux-label="<?= ViewEscape::escape('Keep in the Tray When I Close the Window'); ?>">
                <strong id="setting-title-desktop-keep-running">Keep Running When I Close the Window</strong>
                <span class="settings-row-desc" data-macos="<?= ViewEscape::escape('Closing the last window leaves ' . AppVersion::NAME . ' in the Dock and the menu bar, and ' . AppVersion::NAME . ' Server keeps running. Quit ' . AppVersion::NAME . ' from its menu to close it.'); ?>" data-linux="<?= ViewEscape::escape('Closing the last window leaves ' . AppVersion::NAME . ' in the tray, and the tray icon opens it again. ' . AppVersion::NAME . ' Server runs as a system service either way. When this is off, closing the last window quits.'); ?>">Closing the last window leaves <?= ViewEscape::escape(AppVersion::NAME); ?> Server running, so scans, tasks, and schedules carry on and reopening is instant. When this is off, closing the last window stops the Server too, and asks first while a task is running.</span>
            </div>
            <div class="settings-row-value">
                <?= ToggleSwitch::html(true, ['id' => 'desktop-keep-in-tray', 'disabled' => true, 'aria-labelledby' => ToggleSwitch::titleId('desktop.keep_running')], small: true) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="desktop.running_notification">
            <div class="settings-row-key" data-linux-label="<?= ViewEscape::escape('Show the Still-in-the-Tray Notification'); ?>">
                <strong id="setting-title-desktop-running-notification">Show the Still-Running Notification</strong>
                <span class="settings-row-desc" data-macos="<?= ViewEscape::escape('A Mac shows no notification when the last window closes, because ' . AppVersion::NAME . ' stays in the Dock.'); ?>" data-linux="<?= ViewEscape::escape('Closing the last window shows a notification saying ' . AppVersion::NAME . ' is still in the tray.'); ?>">Closing the last window shows a Windows notification saying <?= ViewEscape::escape(AppVersion::NAME); ?> is still running. The notification's Don't Show Again button turns this off too.</span>
            </div>
            <div class="settings-row-value">
                <?= ToggleSwitch::html(true, ['id' => 'desktop-still-running-notice', 'disabled' => true, 'aria-labelledby' => ToggleSwitch::titleId('desktop.running_notification')], small: true) ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="desktop.start_at_sign_in">
            <div class="settings-row-key" data-linux-label="<?= ViewEscape::escape('Start in the Tray When I Sign In'); ?>" data-macos-label="<?= ViewEscape::escape('Open in the Menu Bar When I Sign In'); ?>" data-service-label="<?= ViewEscape::escape('Open the Window and Tray Icon When I Sign In'); ?>">
                <strong id="setting-title-desktop-start-at-sign-in">Start the Server When I Sign In</strong>
                <span class="settings-row-desc" data-service="<?= ViewEscape::escape(AppVersion::NAME . ' opens its window and tray icon when you sign in. ' . AppVersion::NAME . ' Server runs as a Windows service and starts with the computer either way.'); ?>" data-macos="<?= ViewEscape::escape(AppVersion::NAME . ' opens in the menu bar when you sign in, without opening a window. ' . AppVersion::NAME . ' Server starts when you sign in either way.'); ?>" data-linux="<?= ViewEscape::escape(AppVersion::NAME . ' starts in the tray when you sign in, without opening a window. ' . AppVersion::NAME . ' Server starts with the computer either way.'); ?>"><?= ViewEscape::escape(AppVersion::NAME); ?> Server starts in the background when you sign in, without opening a window. Turn this off to start it yourself, from the desktop app or the tray icon.</span>
            </div>
            <div class="settings-row-value">
                <?= ToggleSwitch::html(true, ['id' => 'desktop-start-at-logon', 'disabled' => true, 'aria-labelledby' => ToggleSwitch::titleId('desktop.start_at_sign_in')], small: true) ?>
            </div>
        </div>

    </div>
</section>
