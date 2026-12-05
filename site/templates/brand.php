<?php

declare(strict_types=1);

use Site\Markdown\CodeSpan;
use Site\View\BrandView;
use Site\View\Html;

/**
 * The Brand page: the logo kit by part and version, the terms of use, the colors, and the sizes.
 *
 * Each version previews on the ground it is made for. Headings stay at Light or Regular, so
 * the wordmark in the previews is the heaviest type on the page, as the guide asks.
 *
 * @var BrandView $view
 */
?>
<section class="page-head center brand-head">
    <div class="wrap">
        <div class="kicker caps">Brand</div>
        <h1>The Tabularr logo</h1>
        <p>The mark, the wordmark, and both lockups in every version, avatars for round profile pictures, Tabularr's app icon, and the guide that shows how to use them.</p>
        <div class="brand-get">
            <a class="btn primary" href="<?= Html::e($view->zip->url) ?>" download>Download the kit</a>
            <a class="btn" href="<?= Html::e($view->guide->url) ?>" download>Brand guidelines</a>
        </div>
        <p class="brand-get-note">The kit is a zip of <?= Html::e($view->zip->sizeLabel()) ?> holding every file below and the guide. The guide alone is a PDF of <?= Html::e($view->guide->sizeLabel()) ?>.</p>
    </div>
</section>

<div class="wrap">
    <div class="brand-page">
        <h2 id="using-the-logo">Using the logo</h2>
        <p>You may use these files unchanged to refer to Tabularr, such as in an article, a review, a list of tools, a package, or a link to the project. The logo is not covered by the AGPL that covers Tabularr's code.</p>
        <ul class="brand-terms">
            <li>Don't alter the files, such as by stretching, recoloring, rotating, or retyping the wordmark.</li>
            <li>Don't combine the logo with another mark.</li>
            <li>Don't use it in a way that suggests the project endorses you or your product.</li>
        </ul>
        <p>The wordmark is outlined Rubik, by the Rubik Project Authors, under the <a href="<?= Html::e($view->licenseUrl) ?>">SIL Open Font License 1.1</a>. Using the logo needs no font.</p>

        <h2 id="using-the-name">Using the name</h2>
        <p>The name Tabularr means the releases of this project, and the AGPL grants no rights to it. You may use it to refer to Tabularr, such as in an article, a review, or a package of an unchanged release.</p>
        <ul class="brand-terms">
            <li>Give a modified version you distribute or host a name of its own. It may say that it is based on Tabularr.</li>
            <li>Don't use the name in a product, domain, or account name in a way that suggests it is this project.</li>
        </ul>

        <h2 id="downloads">Downloads</h2>
        <p>Every part comes in every version, as SVG and transparent PNG. Pick the version by the ground it sits on. The SVGs are the masters, with artboards tight to the ink, so add the clear space yourself.</p>
        <nav class="brand-parts" aria-label="Parts">
<?php foreach (BrandView::PARTS as $part => [$name]): ?>
            <a href="#<?= Html::e($part) ?>"><?= Html::e($name) ?></a>
<?php endforeach; ?>
            <a href="#avatar">Avatar</a>
            <a href="#app-icon">App icon</a>
        </nav>

<?php foreach ($view->parts as $part => $versions): ?>
        <h3 id="<?= Html::e($part) ?>"><?= Html::e(BrandView::PARTS[$part][0]) ?></h3>
        <p><?= Html::e(BrandView::PARTS[$part][1]) ?></p>
        <div class="brand-versions brand-<?= Html::e($part) ?>">
<?php foreach ($versions as $version => $files): ?>
            <article class="brand-version">
                <div class="brand-ground brand-on-<?= Html::e($version) ?>">
<?php if (BrandView::preview($files) !== ''): ?>
                    <img src="<?= Html::e(BrandView::preview($files)) ?>" alt="<?= Html::e(BrandView::PARTS[$part][0] . ', ' . strtolower(BrandView::VERSIONS[$version][0]) . ' version') ?>" loading="lazy">
<?php endif; ?>
                </div>
                <h4><?= Html::e(BrandView::VERSIONS[$version][0]) ?></h4>
                <p><?= Html::e(BrandView::VERSIONS[$version][1]) ?></p>
                <ul class="brand-files">
<?php foreach ($files as $file): ?>
                    <li><a href="<?= Html::e($file->url) ?>" download><?= Html::e($file->label) ?></a><small><?= Html::e($file->sizeLabel()) ?></small></li>
<?php endforeach; ?>
                </ul>
            </article>
<?php endforeach; ?>
        </div>
<?php endforeach; ?>

        <h3 id="avatar">Avatar</h3>
        <p>For profile pictures and app stores that crop to a circle. The mark's corners reach past a circle drawn on its square, so an avatar centers the mark on a square of its ground, sized so the circle keeps all of it. Upload the square, and let the platform crop it.</p>
        <div class="brand-versions brand-avatars">
<?php foreach ($view->avatars as $version => $files): ?>
            <article class="brand-version">
                <div class="brand-ground">
<?php if (BrandView::preview($files) !== ''): ?>
                    <img src="<?= Html::e(BrandView::preview($files)) ?>" alt="<?= Html::e('Avatar, ' . strtolower(BrandView::AVATARS[$version][0]) . ' version, cropped to a circle') ?>" loading="lazy">
<?php endif; ?>
                </div>
                <h4><?= Html::e(BrandView::AVATARS[$version][0]) ?></h4>
                <p><?= Html::e(BrandView::AVATARS[$version][1]) ?></p>
                <ul class="brand-files">
<?php foreach ($files as $file): ?>
                    <li><a href="<?= Html::e($file->url) ?>" download><?= Html::e($file->label) ?></a><small><?= Html::e($file->sizeLabel()) ?></small></li>
<?php endforeach; ?>
                </ul>
            </article>
<?php endforeach; ?>
        </div>

        <h3 id="app-icon">App icon</h3>
        <p>The dark mark on a slate rounded square, in every theme. The slate border is as wide as the gaps between the tiles, so every line has one weight. Under 48 px each size is its own drawing fitted to whole pixels, so use the PNG for the size you need rather than scaling one. The tray turns the middle row gray when the server is stopped, and spins one cell around the grid while it starts, stops, or runs a task. The brand guidelines show every frame.</p>
        <div class="brand-versions brand-icons">
<?php foreach ($view->icons as $version => $files): ?>
            <article class="brand-version">
                <div class="brand-ground brand-on-light">
<?php if (BrandView::iconPreview($files) !== ''): ?>
                    <img src="<?= Html::e(BrandView::iconPreview($files)) ?>" alt="<?= Html::e('App icon, ' . strtolower(BrandView::ICONS[$version][0]) . ' version') ?>" loading="lazy">
<?php endif; ?>
                </div>
                <h4><?= Html::e(BrandView::ICONS[$version][0]) ?></h4>
                <p><?= Html::e(BrandView::ICONS[$version][1]) ?></p>
                <ul class="brand-files">
<?php foreach ($files as $file): ?>
                    <li><a href="<?= Html::e($file->url) ?>" download><?= Html::e($file->label) ?></a><small><?= Html::e($file->sizeLabel()) ?></small></li>
<?php endforeach; ?>
                </ul>
            </article>
<?php endforeach; ?>
        </div>

        <h2 id="clear-space-and-size">Clear space and size</h2>
        <p>Keep one pitch clear on every side, measured from the ink. A pitch is one tile and one gap of the mark, three eighths of the mark's height. The mark alone takes the same margin.</p>
        <div class="brand-space">
            <div class="brand-space-box"><img src="/assets/brand/svg/horizontal/tabularr-horizontal-light.svg" alt="The horizontal lockup inside its clear space"></div>
        </div>
        <p>One drawing serves every size. On a screen, set the mark or the lockup in steps of 8 px, such as 16, 24, 32, or 48, which puts every tile and gap on whole pixels and keeps the edges sharp.</p>
        <div class="brand-sizes">
            <figure><div class="brand-sizes-row"><img class="brand-h48" src="/assets/brand/svg/mark/tabularr-mark-light.svg" alt="The mark at 48 px"><img class="brand-h32" src="/assets/brand/svg/mark/tabularr-mark-light.svg" alt="The mark at 32 px"><img class="brand-h24" src="/assets/brand/svg/mark/tabularr-mark-light.svg" alt="The mark at 24 px"><img class="brand-h16" src="/assets/brand/svg/mark/tabularr-mark-light.svg" alt="The mark at 16 px"></div><figcaption>The mark, down to 16 px</figcaption></figure>
            <figure><div class="brand-sizes-row"><img class="brand-h48" src="/assets/brand/svg/horizontal/tabularr-horizontal-light.svg" alt="The horizontal lockup at 48 px"><img class="brand-h32" src="/assets/brand/svg/horizontal/tabularr-horizontal-light.svg" alt="The horizontal lockup at 32 px"><img class="brand-h24" src="/assets/brand/svg/horizontal/tabularr-horizontal-light.svg" alt="The horizontal lockup at 24 px"></div><figcaption>The lockup, down to 24 px</figcaption></figure>
        </div>
        <ul class="brand-terms">
            <li>The smallest mark is 16 px, and the smallest lockup is 24 px tall.</li>
            <li>Use the lockup files as they are. Don't scale the mark or the wordmark inside a lockup, and don't rebuild one from the parts.</li>
            <li>Tabularr's app icon, the tray icon, and the favicon put the mark on a slate rounded square. A lockup never sits on that square. On a dark browser tab strip the favicon turns to a paper square with slate tiles.</li>
        </ul>

        <h2 id="colors">Colors</h2>
        <p>Slate ink, a teal row, and a gold cell. The black and white versions have one color, so the gold cell's tile is hollow.</p>
        <div class="brand-colors">
<?php foreach (BrandView::COLORS as $key => [$name, $hex, $rgb, $oklch, $use]): ?>
            <div class="brand-color">
                <div class="brand-swatch brand-swatch-<?= Html::e($key) ?>"><span><?= Html::e($name) ?></span></div>
                <?= CodeSpan::spanHtml($hex) ?>
                <?= CodeSpan::spanHtml('RGB ' . $rgb) ?>
<?php if ($oklch !== ''): ?>
                <?= CodeSpan::spanHtml($oklch) ?>
<?php endif; ?>
                <p><?= Html::e($use) ?></p>
            </div>
<?php endforeach; ?>
        </div>

        <h2 id="type-beside-the-logo">Type beside the logo</h2>
        <p>Rubik belongs to the logo alone. Set headings in IBM Plex Sans, Tabularr's own typeface.</p>

        <h2 id="keep-it-as-drawn">Keep it as drawn</h2>
        <p>Beyond the terms under <a href="#using-the-logo">Using the logo</a>:</p>
        <ul class="brand-terms">
            <li>Don't squash it, and don't add shadows, glows, or outlines.</li>
            <li>Don't use the light version on a dark ground, or any version on a ground that hides its tiles.</li>
            <li>Don't rearrange the lockup.</li>
        </ul>
        <p>The <a href="<?= Html::e($view->guide->url) ?>">brand guidelines</a> show each rule with its construction and examples.</p>
    </div>
</div>
