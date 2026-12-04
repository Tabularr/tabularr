<?php

declare(strict_types=1);

use Site\Markdown\NavigationPaths;
use Site\View\AboutView;
use Site\View\Html;
use Site\View\Logo;
use Site\View\ProductView;

/**
 * The About page: how it began, what the app holds to, the name, the open source projects it
 * thanks and learned from, its metadata providers, and how to get involved.
 *
 * The timeline names no person and carries no byline.
 * The metadata section carries the attribution TMDB's and TVDB's API terms ask for: TMDB's logo
 * with its notice in its exact words, and TVDB's credit by its own name, TheTVDB, with a direct
 * link to TheTVDB.com. That credit is the one line of the website that says TheTVDB, because
 * TVDB's terms ask for the credit in those words, and the rest of the website says TVDB.
 *
 * @var AboutView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">About</div>
        <h1>Built for your library</h1>
        <p>Tabularr grew out of years of fixing one file at a time.</p>
    </div>
</section>

<div class="wrap">
    <div class="about">
        <h2>How it began</h2>
        <p>Every step below solved what the step before it could not, and each one left something behind in Tabularr.</p>
        <ol class="timeline">
            <li><div class="when">Before 2018</div><div><h3>Desktop tools</h3><p>MKVToolNix, HandBrake, and other GUI tools fixed one file at a time, by hand.</p></div></li>
            <li><div class="when">2020</div><div><h3>Bash scripts</h3><p>Batch scripting began, though each fix was still a command typed by hand, with the path pasted in.</p></div></li>
            <li><div class="when">2023</div><div><h3>PHP scripts</h3><p>Scripts cached the MediaInfo output in JSON files, which made larger batches and clearer console output possible.</p></div></li>
            <li><div class="when">2024</div><div><h3>A lookup database</h3><p>JSON data moved to SQLite, and any question became a quick query, such as every episode with Japanese audio and no English subtitles.</p></div></li>
            <li><div class="when">2026</div><div><h3>Tabularr</h3><p>A table with columns you choose and data from every source made a whole library easy to manage.</p></div></li>
        </ol>
<?php /* The sentence on AI use goes here, in the maintainer's own words. */ ?>

        <h2>What it holds to</h2>
        <p>These are the rules Tabularr keeps, whatever task is running.</p>
        <div class="promises">
            <div class="promise"><h3>Read only until you say so</h3><p>A new installation changes no file until you switch Library Access to Read and Write.</p></div>
            <div class="promise"><h3>A dry run before a real one</h3><p>A task can list every file it would change, and why, before it writes anything.</p></div>
            <div class="promise"><h3>Trash, not deletion</h3><p>A replaced or removed file goes to the trash first, and a restore puts it back.</p></div>
            <div class="promise"><h3>Durable identity</h3><p>A missing drive or a renamed folder never deletes a title or a file record.</p></div>
        </div>

        <h2>The name</h2>
        <div class="about-name">
            <?= Logo::lockupHtml(56) ?>
            <p>A table at its heart, and a neighbor of Sonarr, Radarr, and Lidarr. The gold cell in the mark is the one file you are looking for.</p>
        </div>
        <p class="about-brand">The logo files, the brand colors, and the terms for using them are on the <a href="/brand">brand page</a>.</p>

        <h2 id="thanks">Thank you</h2>
        <p>Tabularr is built on these open source projects. Every package carries THIRD-PARTY-NOTICES.txt with each license in full, and <?= Html::e(NavigationPaths::of('Settings', 'About')) ?> in Tabularr opens it.</p>
        <dl class="credits">
<?php foreach ($view->credits->thanks as $credit): ?>
            <div class="credit"><dt><a href="<?= Html::e($credit['url']) ?>" rel="noopener"><?= Html::e($credit['name']) ?></a></dt><dd><?= Html::e($credit['role']) ?> <span class="credit-license"><?= Html::e($credit['license']) ?></span></dd></div>
<?php endforeach; ?>
        </dl>

        <h2 id="inspired">Inspired by</h2>
        <p>These projects shaped how Tabularr works, through their ideas or their code.</p>
        <dl class="credits">
<?php foreach ($view->credits->inspiredBy as $credit): ?>
            <div class="credit"><dt><a href="<?= Html::e($credit['url']) ?>" rel="noopener"><?= Html::e($credit['name']) ?></a></dt><dd><?= Html::e($credit['role']) ?> <span class="credit-license"><?= Html::e($credit['license']) ?></span></dd></div>
<?php endforeach; ?>
        </dl>

        <h2 id="metadata">Metadata providers</h2>
        <p>A TMDB or TVDB connection reads each title's metadata from that provider's API.</p>
        <div class="about-providers">
            <div class="about-provider"><a href="https://www.themoviedb.org" rel="noopener"><?= ProductView::logoHtml('tmdb', 'TMDB') ?></a><p>This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</p></div>
            <div class="about-provider"><a href="https://thetvdb.com" rel="noopener"><?= ProductView::logoHtml('tvdb', 'TheTVDB') ?></a><p>Metadata provided by <a href="https://thetvdb.com" rel="noopener">TheTVDB</a>. You can add missing information there, or <a href="https://thetvdb.com/subscribe" rel="noopener">subscribe</a> to support it.</p></div>
        </div>

        <h2>Get involved</h2>
        <p>Tabularr is in beta. Try it on a copy of your library, read the <a href="/changelog">changelog</a> to see what has changed, and start with <a href="/guides/getting-started/your-first-hour">your first hour</a>.</p>
    </div>
</div>
