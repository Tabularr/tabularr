<?php
declare(strict_types=1);
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * This Install section of the General settings page: the address people open the app at, the
 * release channel this copy follows for updates, and the data directory this copy of the app
 * runs from. Update Channel shows only while this install follows a release feed, because a
 * source folder or a feed that is turned off has no channel to follow, and the Status page says
 * which channel is followed and whether a newer release is out. The data directory is the shell's
 * read-only field: an `<input readonly>` with no name, so it can be selected and copied and
 * never posts. Its value resolves against this machine, so the visual suite blanks it. All
 * variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var callable(string): mixed $val
 * @var callable(string): mixed $def
 * @var string $dataDir
 * @var bool $updatesConfigured Whether this install follows a release feed.
 * @var list<array{value: string, label: string, description?: string}> $channelChoices The Update Channel options.
 */

$channelChoices = is_array($channelChoices ?? null) ? array_values($channelChoices) : [];
?>
<section class="settings-section" id="install">
    <?= $sectionHead('install') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Tabularr Address</strong>
                <span class="settings-row-desc">Chat and push notifications link to Tabularr at this address, and Tabularr accepts requests sent to this address's host name. When this is blank, notifications carry no link to Tabularr.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="text" inputmode="url" id="server-app-address" name="server.app_address"
                       class="control control--mono settings-input-path" autocomplete="off" spellcheck="false"
                       aria-label="Tabularr Address" aria-describedby="server-app-address-hint"
                       value="<?= ViewEscape::escape(Cast::toString($val('server.app_address') ?? $def('server.app_address'))) ?>">
                <p class="field-help" id="server-app-address-hint">The address in the browser's address bar, with <code>http://</code> or <code>https://</code>.</p>
            </div>
        </div>

        <?php if (($updatesConfigured ?? false) === true): ?>
        <div class="settings-row" data-setting-key="updates.channel">
            <div class="settings-row-key">
                <strong>Update Channel</strong>
                <span class="settings-row-desc">Tabularr follows the named channel of the release feed, and the <?= AppLink::html(SettingsDestination::Status) ?> page says which release is the latest on it. Leave it on <?= OptionName::html('Automatic') ?> unless you mean to switch, because a channel you choose keeps pointing at that name after the publisher stops using it, and updates then stop or each check fails.</span>
            </div>
            <div class="settings-row-value">
                <div id="updates-channel"
                     data-combo="<?= SettingsDropdown::attribute(['name' => 'updates.channel', 'options' => $channelChoices, 'value' => Cast::toString($val('updates.channel') ?? $def('updates.channel')), 'ariaLabel' => 'Update Channel']) ?>"></div>
            </div>
        </div>
        <?php endif; ?>

        <div class="settings-row" data-setting-key="install.data_dir">
            <div class="settings-row-key">
                <strong>Data Folder</strong>
                <span class="settings-row-desc">This folder holds the config file, and the databases, logs, and backups that no other setting places in another folder. The TABULARR_DATA_DIR environment variable sets it before Tabularr starts.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">
                    <input type="text" dir="auto" class="control control--mono settings-input-path" value="<?= ViewEscape::escape($dataDir) ?>"
                           readonly aria-label="Data folder" data-visual-nondeterministic="value">
                    <span class="control-affix__lock" aria-label="Read only"><i class="<?= Icon::Locked->classes() ?>" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>

    </div>
</section>
