<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Desktop settings page: what opening a file does, and the knobs that belong to Tabularr
 * Desktop rather than to the Server.
 *
 * Default Apps is the `opening_rules` setting (`OpeningRulesService`, `OpeningRulesController`),
 * which every computer and browser shares. Its card posts to its own controller, and
 * `opening-rule-modal.php` is its dialog.
 *
 * The sections under it belong to one computer. Their controls are read from and written to the
 * desktop shell over the Tauri bridge (`web/assets/js/app/desktop-settings.js`,
 * `get_shell_settings` and `set_shell_settings`), because they are per-machine, per-user facts
 * about a client:
 *
 *   - "Your Apps" is the programs a rule's "One of Your Apps" choice names. It is kept in the
 *     desktop app's own settings file, and its changes take effect at once.
 *   - "Keep Running When I Close the Window" is a decision about this desktop. Stored on
 *     the Server it would follow the Server, so closing a window on one machine would
 *     change what closing a window does on another, and a browser tab that has no window
 *     to close would read it too.
 *   - "Show the Still-Running Notification" is the note that closing leaves the Server
 *     running, which only this desktop raises.
 *   - "Start the Server When I Sign In" is a Startup shortcut in this user's profile. There
 *     is nothing for the Server to store, because the shortcut is the setting, and the shell
 *     answers by looking for it rather than by remembering.
 *   - "Title Bar" is the window's own frame, and a browser tab has the browser's.
 *
 * A key belongs in a Tauri-bridge section here when it is per-machine, client-only and
 * meaningless to a browser. Anything else belongs in `SettingsRegistry`. See
 * docs/DESKTOP.md "The Desktop app's settings".
 *
 * The route is not gated, and the page hides nothing. The server cannot tell a shell from a
 * browser, because it renders the same HTML for both, and the shell adds `is-desktop-shell` to
 * <html> at startup. A browser tab sees every Tauri-bridge section with its controls disabled
 * and set to the defaults, under a callout that says where the settings are changed. A browser
 * cannot know any machine's values. Inside the shell `app/desktop-settings` fills those
 * controls, enables what applies, and puts the reason for anything still disabled in a
 * callout. Each of those sections shows a loading line until then.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md) without an HTTP form: the header
 * has the same Reset Defaults and Save rhythm as the other settings pages, while
 * `app/desktop-settings` keeps those edits local until Save sends the complete machine-local
 * state over the shell bridge.
 */

// A browser tab has no computer of its own to name, so those sections say what they need there.
$thisComputer = ['tag' => 'Desktop app only', 'shellTag' => 'This computer', 'group' => 'Desktop App Only', 'shellGroup' => 'This Computer'];
$shellSections = [
    'default-apps' => ['title' => 'Default Apps', 'icon' => Icon::TransportPlay, 'description' => "What opening a file does. The first rule that lists the file's extension decides which program opens it.", 'tag' => 'Every computer', 'group' => 'Every Computer'],
    'your-apps'    => ['title' => 'Your Apps', 'icon' => Icon::YourApps, 'description' => 'Programs on this computer that a ' . OptionName::html('Default Apps') . ' rule can open files with.', ...$thisComputer],
    'window'       => ['title' => 'Window', 'icon' => Icon::DesktopPage->glyph(), 'description' => 'What closing the window and signing in do to the Server.', ...$thisComputer],
    'title-bar'    => ['title' => 'Title Bar', 'icon' => Icon::TitleBar, 'description' => 'Which title bar the window has.', ...$thisComputer],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */
?>
<div class="settings-page" data-desktop-settings>

    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Desktop</h1>
            <p class="settings-header-sub">Changes in the <?= OptionName::html('Default Apps') ?> and <?= OptionName::html('Your Apps') ?> sections apply at once. Changes in the <?= OptionName::html('Window') ?> and <?= OptionName::html('Title Bar') ?> sections wait for the <?= OptionName::html('Save') ?> button.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button id="desktop-settings-reset" type="button" class="btn btn--ghost" disabled>
                <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i> Reset Defaults
            </button>
            <button id="desktop-settings-save" type="button" class="btn btn--primary" disabled>
                <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save
            </button>
            <span class="settings-save-status"><?= InlineStatus::html('', attributes: ['id' => 'desktop-settings-status', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?></span>
        </div>
    </header>

    <div class="settings-page-main" data-desktop-settings-main>
        <?php include __DIR__ . '/../../partials/settings/desktop/section-default-apps.php'; ?>
        <?php
        // A browser tab shows this, and the shell hides it. It names where the settings under
        // it are changed, because their controls cannot be.
        ?>
        <?= Callout::open(icon: Icon::StatusInfo, small: true, extra: 'desktop-settings-note desktop-settings-browser-note') ?>
            <span>
                <?= OptionName::html('Your Apps') ?>, <?= OptionName::html('Window') ?>, and <?= OptionName::html('Title Bar') ?> are kept on each computer that runs <?= ViewEscape::escape(AppVersion::NAME); ?> Desktop, not on the Server.
                Open <?= ViewEscape::escape(AppVersion::NAME); ?> Desktop on a computer to change them there. In a browser, this page shows their default values.
            </span>
        <?= Callout::close() ?>
        <?php // `app/desktop-settings` fills this when the window can change nothing on this computer or cannot read its settings.?>
        <?= Callout::html('', small: true, extra: 'desktop-settings-note', attributes: ['id' => 'desktop-settings-machine-note']) ?>

        <?php include __DIR__ . '/../../partials/settings/desktop/section-your-apps.php'; ?>
        <?php include __DIR__ . '/../../partials/settings/desktop/section-window.php'; ?>
        <?php include __DIR__ . '/../../partials/settings/desktop/section-title-bar.php'; ?>
    </div>

    <?= $shellRail() ?>

</div>

<?php include __DIR__ . '/../../partials/opening-rule-modal.php'; ?>
