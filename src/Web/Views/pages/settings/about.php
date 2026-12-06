<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\About\ProjectCredit;
use App\Web\About\ProjectCredits;
use App\Web\Config\Icon;
use App\Web\Presenters\Logo;
use App\Web\Presenters\ViewEscape;

/**
 * The About settings page: the open source projects the app is built on, the metadata sources
 * it credits, the projects it learned from, and its licenses.
 *
 * It is read-only, with no form and no Save button. Every list comes from
 * {@see ProjectCredits}, which also feeds the website, and Third-Party Notices opens the
 * `THIRD-PARTY-NOTICES.txt` this install carries.
 */

$shellSections = [
    'thanks'   => ['title' => 'Thank You', 'icon' => Icon::AboutPage, 'description' => 'Each name opens the home page of a project Tabularr is built on.'],
    'data'     => ['title' => 'Metadata', 'icon' => Icon::MetadataProviderSettings, 'description' => 'Where the titles, texts, and pictures you see come from.'],
    'inspired' => ['title' => 'Inspired By', 'icon' => 'fa-lightbulb', 'description' => 'Projects whose ideas or code shaped a part of Tabularr.'],
    'licenses' => ['title' => 'Licenses', 'icon' => Icon::AboutLicenses, 'description' => 'The terms Tabularr and everything it bundles are shared under.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

/** One project as a settings row: its linked name and role, then its license. */
$creditRow = static fn(ProjectCredit $credit): string => '<div class="settings-row">'
    . '<div class="settings-row-key">'
    . '<strong><a class="reference-link" href="' . ViewEscape::escape($credit->url) . '" target="_blank" rel="noopener noreferrer">' . ViewEscape::escape($credit->name) . '</a></strong>'
    . '<span class="settings-row-desc">' . ViewEscape::escape($credit->role) . '</span>'
    . '</div>'
    . '<div class="settings-row-value"><span class="settings-fact-caption">' . ViewEscape::escape($credit->license) . '</span></div>'
    . '</div>';
?>
<div class="settings-page">

    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">About</h1>
            <p class="settings-header-sub">The open source projects <?= ViewEscape::escape(AppVersion::NAME) ?> is built on, with their licenses.</p>
        </div>
    </header>

    <div class="settings-page-main">
        <section class="settings-section" id="thanks">
            <?= $sectionHead('thanks') ?>
            <div class="card">
                <?php foreach (ProjectCredits::thanks() as $credit): ?>
                    <?= $creditRow($credit) ?>
                <?php endforeach; ?>
            </div>
        </section>

        <?php
        // TMDB's API Terms of Use require its logo and its notice in the application, and TheTVDB
        // requires a link to TheTVDB.com. Both are owed even with neither connected, because
        // Sonarr, Radarr and Plex pass their data through. Each is a row as a project above is:
        // its name, its notice, and its mark, which TheTVDB does not require but carries so the two
        // rows read alike.
        ?>
        <section class="settings-section" id="data">
            <?= $sectionHead('data') ?>
            <div class="card">
                <div class="settings-row" data-setting-key="about.tmdb">
                    <div class="settings-row-key">
                        <strong>TMDB</strong>
                        <span class="settings-row-desc">This application uses <a class="reference-link" href="https://www.themoviedb.org" target="_blank" rel="noopener noreferrer">TMDB</a> and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</span>
                    </div>
                    <div class="settings-row-value"><img class="status-credit-logo" src="/assets/img/tmdb-attribution.svg" alt="TMDB" width="108" height="14"></div>
                </div>
                <div class="settings-row" data-setting-key="about.thetvdb">
                    <div class="settings-row-key">
                        <strong>TheTVDB</strong>
                        <span class="settings-row-desc">Metadata provided by <a class="reference-link" href="https://thetvdb.com" target="_blank" rel="noopener noreferrer">TheTVDB</a>.</span>
                    </div>
                    <div class="settings-row-value"><?= Logo::html('tvdb', 'TheTVDB', 'status-credit-mark') ?></div>
                </div>
            </div>
        </section>

        <section class="settings-section" id="inspired">
            <?= $sectionHead('inspired') ?>
            <div class="card">
                <?php foreach (ProjectCredits::inspiredBy() as $credit): ?>
                    <?= $creditRow($credit) ?>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="settings-section" id="licenses">
            <?= $sectionHead('licenses') ?>
            <div class="card">
                <div class="settings-row">
                    <div class="settings-row-key">
                        <strong><?= ViewEscape::escape(AppVersion::NAME) ?></strong>
                        <span class="settings-row-desc">Free software, copyright © <?= ViewEscape::escape(AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR) ?>, under the GNU Affero General Public License, version 3 or later, with the additional terms in its NOTICE file.</span>
                    </div>
                    <div class="settings-row-value">
                        <a class="reference-link" href="<?= ViewEscape::escape(AppVersion::LICENSE_URL) ?>" target="_blank" rel="noopener noreferrer">GNU AGPL 3.0</a>
                    </div>
                </div>
                <div class="settings-row" data-setting-key="about.third_party_notices">
                    <div class="settings-row-key">
                        <strong>Third-Party Notices</strong>
                        <span class="settings-row-desc">Opens the license text of every project this install bundles, as the package carries it.</span>
                    </div>
                    <div class="settings-row-value">
                        <a class="reference-link" href="<?= ViewEscape::escape(ProjectCredits::NOTICES_URL) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape(ProjectCredits::NOTICES_FILE) ?></a>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <?= $shellRail() ?>

</div>
