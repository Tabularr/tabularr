<?php

declare(strict_types=1);

use Site\View\Html;
use Site\View\SmallCaps;
use Site\View\LicenseText;
use Site\View\ProductView;
use Site\View\SiteUrls;

/**
 * The download page, one panel per platform built from `content/releases.yaml`.
 *
 * Every panel renders, and `site.js` shows the one the picker or the address names. A platform
 * with no file shows its steps without a download button.
 *
 * @var ProductView $view
 */
$releases = $view->releases;
?>
<section class="page-head center">
    <div class="wrap">
        <div class="<?= Html::e(SmallCaps::classes('kicker', ['Version ' . $releases->label])) ?>">Version <?= Html::e($releases->label) ?></div>
        <h1>Download Tabularr</h1>
        <p>Pick your platform. Every package runs the same Tabularr, which opens in your browser on port 7676.</p>
    </div>
</section>

<div class="wrap">
    <div class="picker" role="tablist" aria-label="Platform">
<?php foreach ($releases->platforms as $platform): ?>
        <button class="pick" type="button" role="tab" id="pick-<?= Html::e($platform->id) ?>" aria-controls="<?= Html::e($platform->id) ?>" data-os="<?= Html::e($platform->id) ?>"><b><?= Html::e($platform->name) ?></b><span><?= Html::e($platform->picker) ?></span><span class="detected">Your system</span></button>
<?php endforeach; ?>
    </div>

<?php foreach ($releases->platforms as $platform): ?>
    <section class="download-panel" id="<?= Html::e($platform->id) ?>" role="tabpanel" aria-labelledby="pick-<?= Html::e($platform->id) ?>" data-panel="<?= Html::e($platform->id) ?>">
        <div class="panel-head">
            <div>
                <h2><?= Html::e($platform->title) ?></h2>
                <p><?= $view->summaryHtml($platform) ?></p>
<?php if ($platform->tested !== ''): ?>
                <p class="tested">Tested on <?= Html::e($platform->tested) ?></p>
<?php endif; ?>
<?php $guide = $view->guideUrl($platform); ?>
<?php if ($guide !== null): ?>
                <p class="guide-link"><a href="<?= Html::e($guide) ?>">The install guide</a> walks through each step, with what to do when one goes wrong.</p>
<?php endif; ?>
            </div>
<?php foreach ($platform->files as $i => $file): ?>
            <div class="download-file"><small><?= Html::e($file->name) ?><br><?= Html::e($file->detail === '' ? $file->sizeLabel() : $file->detail . ', ' . $file->sizeLabel()) ?></small><a class="btn<?php if ($i === 0): ?> primary<?php endif; ?>" href="<?= Html::e($file->url) ?>">Download</a></div>
<?php endforeach; ?>
<?php if ($platform->files === [] && $platform->image !== ''): ?>
            <div class="download-file"><small><?= Html::e($platform->image) ?><br>64-bit Intel, AMD, or ARM</small></div>
<?php elseif ($platform->files === []): ?>
            <div class="download-file"><small>Published with the<br>first public release</small></div>
<?php endif; ?>
        </div>
<?php foreach ($platform->files as $file): ?>
        <p class="checksum">SHA-256 of <?= Html::e($file->name) ?> <code><?= Html::e($file->sha256) ?></code></p>
<?php endforeach; ?>
<?php if ($view->stepsHtml($platform) === ''): ?>
        <p class="note">The steps show here once the image is published.</p>
<?php else: ?>
        <?= $view->stepsHtml($platform) ?>

<?php if ($platform->note !== ''): ?>
        <p class="note"><?= $view->noteHtml($platform) ?></p>
<?php endif; ?>
<?php endif; ?>
    </section>
<?php endforeach; ?>

    <section class="desk-band">
<?php require __DIR__ . '/desktop.php'; ?>
    </section>

    <div class="after">
        <div><h3>Nothing changes yet</h3><p>A new install is read only. It scans and reads your library and writes no file until you allow it.</p></div>
        <div><h3>Your first hour</h3><p>Eight steps from here to a library Tabularr knows, with nothing on disk changed. <a href="/guides/getting-started/your-first-hour">Start the guide &#8594;</a></p></div>
        <div><h3>What's new</h3><p>Every change in this version, by area. <a href="/changelog">Read the changelog &#8594;</a></p></div>
    </div>

    <section class="needs">
        <h2>What it needs</h2>
        <table>
            <tr><td>A browser</td><td>Chrome or Edge 123 or later, Firefox 128 or later, or Safari 17 or later, on any computer on your network. An older browser gets a message that says so.</td></tr>
            <tr><td>Media tools</td><td>MediaInfo, FFmpeg, and MKVToolNix, which do the work on files. Tabularr starts and browses your library without them. Each install gets them its own way:
                <ul>
                    <li>The Windows installer downloads them.</li>
                    <li>The Mac app takes them from Homebrew, as its steps above show.</li>
                    <li>The Debian and Ubuntu package installs them.</li>
                    <li>The Fedora and openSUSE package installs MediaInfo and MKVToolNix, and FFmpeg comes from RPM Fusion on Fedora and from Packman on openSUSE.</li>
                    <li>Rocky takes all three from extra repositories, such as EPEL.</li>
                    <li>Arch Linux leaves them to you.</li>
                    <li>The Docker image carries them.</li>
                </ul>
                Each package's install report names a tool that is missing and the command that adds it.</td></tr>
            <tr><td>Memory</td><td>At least 256 MB for Tabularr itself, and 512 MB or 1 GB is comfortable.</td></tr>
            <tr><td>Connections</td><td>Optional. Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, and Emby each connect on their own. <a href="/guides/connections/sonarr-radarr-and-lidarr#versions-it-works-with">Tested with</a> Sonarr 4 and 5, Radarr 6 and 7, and Lidarr 3, and <a href="/guides/connections/bazarr#what-each-release-runs-on">with</a> Bazarr 1.5.4 and 1.6.2.</td></tr>
        </table>
        <div class="links">
<?php if ($releases->checksums !== ''): ?>
            <a href="<?= Html::e($releases->checksums) ?>">SHA256SUMS</a>
            <a href="<?= Html::e($releases->checksums) ?>.sig">SHA256SUMS.sig</a>
            <a href="/guides/getting-started/check-a-download">Check a download</a>
<?php endif; ?>
            <a href="/changelog">Earlier versions</a>
<?php if ($view->firstGuideUrl() !== null): ?>
            <a href="<?= Html::e((string) $view->firstGuideUrl()) ?>">Install guides</a>
<?php endif; ?>
        </div>
    </section>

    <section class="needs" id="license">
        <h2>License and no warranty</h2>
<?php foreach (LicenseText::PARAGRAPHS as $paragraph): ?>
        <p><?= Html::e($paragraph) ?></p>
<?php endforeach; ?>
        <p>The license is in <a href="<?= Html::e(SiteUrls::GITHUB . '/blob/master/LICENSE') ?>">LICENSE</a>, and <a href="<?= Html::e(SiteUrls::GITHUB . '/blob/master/NOTICE') ?>">NOTICE</a> holds its three additional terms: a copy keeps the author's credit, a modified version says that it is modified, and the license grants no rights to the Tabularr name or logo, which the <a href="/brand">brand page</a> covers.</p>
    </section>
</div>
