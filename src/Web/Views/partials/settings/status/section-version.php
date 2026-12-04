<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Brand;
use App\Web\Presenters\ViewEscape;

/**
 * The Version section of Settings → Status: the version identity as facts, then the license.
 *
 * Build and commit are the traceability pair. The version says which release this is,
 * and they say which tree it was built from, which is what makes a bug report answerable
 * when two builds of one version behave differently. The expected schema is shown only
 * when it disagrees with the live one, because a permanent "v55, expected v55" is noise
 * on every healthy install and the mismatch is the signal.
 *
 * The License entry closes the card, its text beside the app's logo. It is the app's Appropriate Legal
 * Notices in the AGPL's sense, and NOTICE requires every copy to keep it. The credits TMDB and
 * TheTVDB ask for are on Settings → About.
 *
 * Expects from pages/settings/status.php: `$sectionHead`, `$appVersion`,
 * `$appChannel`, `$appBuild`, `$appCommit`, `$appWithoutProviderKeys`, `$dbSchemaVersion`,
 * `$expectedSchemaVersion` and `$configSchemaVersion`.
 */

/** @var callable(string, string=): string $sectionHead */
$appVersion = Cast::toString($appVersion ?? '');
$appChannel = Cast::toString($appChannel ?? '');
$appBuild = Cast::toString($appBuild ?? '', AppVersion::UNSTAMPED);
$appCommit = Cast::toString($appCommit ?? '', AppVersion::UNSTAMPED);
$appWithoutProviderKeys = Cast::toBool($appWithoutProviderKeys ?? false);
$dbSchemaVersion = Cast::toInt($dbSchemaVersion ?? 0);
$expectedSchemaVersion = Cast::toInt($expectedSchemaVersion ?? 0);
$configSchemaVersion = Cast::toInt($configSchemaVersion ?? 0);
$schemaMismatch = $expectedSchemaVersion > 0 && $expectedSchemaVersion !== $dbSchemaVersion;
?>
<section class="settings-section" id="version">
    <?= $sectionHead('version') ?>
    <div class="card">
        <dl class="settings-facts">
            <div class="settings-fact">
                <dt class="settings-fact-key">Version</dt>
                <dd class="settings-fact-value"><code data-visual-nondeterministic="text"><?= ViewEscape::escape($appVersion !== '' ? $appVersion : '—') ?></code> <?= Badge::html($appChannel) ?></dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">Build</dt>
                <dd class="settings-fact-value"><code data-visual-nondeterministic="text"><?= ViewEscape::escape($appBuild) ?></code> <span class="settings-fact-caption">The number of commits, stamped in when the package is built. "dev" means Tabularr runs from a source folder.</span></dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">Commit</dt>
                <dd class="settings-fact-value"><code data-visual-nondeterministic="text"><?= ViewEscape::escape($appCommit) ?></code></dd>
            </div>
            <?php if ($appWithoutProviderKeys): ?>
                <div class="settings-fact">
                    <dt class="settings-fact-key">Provider keys</dt>
                    <dd class="settings-fact-value">None built in <span class="settings-fact-caption">A TMDB or TVDB connection needs a key of your own.</span></dd>
                </div>
            <?php endif; ?>
            <div class="settings-fact">
                <dt class="settings-fact-key">Database schema</dt>
                <dd class="settings-fact-value">
                    <code data-visual-nondeterministic="text">v<?= ViewEscape::escape($dbSchemaVersion) ?></code> <span class="settings-fact-caption">It changes separately from Tabularr's version.</span>
                    <?php if ($schemaMismatch): ?>
                        <span class="settings-fact-caption settings-row-desc--warn">The database has not finished migrating to v<?= ViewEscape::escape($expectedSchemaVersion) ?>, which this version of Tabularr expects.</span>
                    <?php endif; ?>
                </dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">Config schema</dt>
                <dd class="settings-fact-value"><code data-visual-nondeterministic="text">v<?= ViewEscape::escape($configSchemaVersion) ?></code></dd>
            </div>
        </dl>

        <dl class="settings-facts status-credits">
            <div class="settings-fact" id="license">
                <dt class="settings-fact-key status-license-key">License <?= Brand::logoHtml('status-license-logo') ?></dt>
                <dd class="settings-fact-value">
                    <p class="status-credit"><?= ViewEscape::escape(AppVersion::NAME) ?> is free software, copyright © <?= ViewEscape::escape(AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR) ?>. You may share and change it under the <a href="<?= ViewEscape::escape(AppVersion::LICENSE_URL) ?>" target="_blank" rel="noopener noreferrer">GNU Affero General Public License</a>, version 3 or later, with the additional terms in its NOTICE file. It comes with no warranty. The <?= AppLink::html(SettingsDestination::About) ?> page lists the open source projects it is built on and their licenses.</p>
                </dd>
            </div>
        </dl>
    </div>
</section>
