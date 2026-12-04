<?php
declare(strict_types=1);

use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Media Server Rescans section of the Scanning settings page: when Plex, Jellyfin and
 * Emby are asked to scan after a library scan. All variables and closures below are
 * inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="media-servers"<?= $adv('library.media_server_notify_gap_ms') ?>>
    <?= $sectionHead('media-servers') ?>
    <div class="card">

        <p class="settings-row-desc">Each connection sets which changes its media server is asked to scan, under <?= OptionName::html('Scan Requests') ?> in the connection's settings on the <?= AppLink::html(SettingsDestination::Connections) ?> page.</p>

        <div class="settings-row"<?= $adv('library.media_server_notify_gap_ms') ?>>
            <div class="settings-row-key">
                <strong>Scan Request Gap</strong>
                <span class="settings-row-desc">Two scan requests in a row to the same media server are sent at least this many milliseconds apart. 0 sends them back to back.</span>
            </div>
            <div class="settings-row-value">
                <div class="control-affix control-affix--with-unit">
                    <input type="number" class="control" name="library.media_server_notify_gap_ms"
                           min="<?= $bound('library.media_server_notify_gap_ms', 'min') ?>"
                           max="<?= $bound('library.media_server_notify_gap_ms', 'max') ?>"
                           value="<?= ViewEscape::escape($val('library.media_server_notify_gap_ms') ?? $def('library.media_server_notify_gap_ms')) ?>">
                    <?= SettingsUnitChip::html('ms') ?>
                </div>
            </div>
        </div>

    </div>
</section>
