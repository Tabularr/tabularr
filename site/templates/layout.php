<?php

declare(strict_types=1);

use Site\View\Html;
use Site\View\LayoutView;
use Site\View\Logo;
use Site\View\ShareCard;
use Site\View\SiteUrls;

/**
 * The page around every answer: the head, the header, the footer and the lightbox.
 *
 * @var LayoutView $view
 */
?>
<!doctype html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Html::e($view->documentTitle()) ?></title>
<?php if ($view->description !== ''): ?>
<meta name="description" content="<?= Html::e($view->description) ?>">
<?php endif; ?>
<?php if ($view->share !== null): ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Tabularr">
<meta property="og:title" content="<?= Html::e($view->share->title) ?>">
<meta property="og:description" content="<?= Html::e($view->share->description) ?>">
<meta property="og:url" content="<?= Html::e($view->share->url) ?>">
<?php if ($view->share->picture !== ''): ?>
<meta property="og:image" content="<?= Html::e($view->share->picture) ?>">
<meta property="og:image:width" content="<?= Html::e(ShareCard::WIDTH) ?>">
<meta property="og:image:height" content="<?= Html::e(ShareCard::HEIGHT) ?>">
<meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<?php endif; ?>
<link rel="preload" href="/assets/fonts/IBMPlexSansVar-Roman-Latin1.woff2" as="font" type="font/woff2" crossorigin>
<?php foreach ($view->preloads as $preload): ?>
<link rel="preload" href="<?= Html::e($preload) ?>" as="style">
<?php endforeach; ?>
<link rel="icon" href="<?= Html::e(Logo::FAVICON_PNG) ?>" sizes="32x32" type="image/png">
<link rel="icon" href="<?= Html::e(Logo::FAVICON) ?>" type="image/svg+xml">
<link rel="stylesheet" href="/assets/site.css">
<link rel="stylesheet" href="/assets/icons.css">
<?php foreach ($view->styles as $style): ?>
<link rel="stylesheet" href="<?= Html::e($style) ?>">
<?php endforeach; ?>
<script src="/assets/theme.js"></script>
</head>
<body data-page="<?= Html::e($view->page) ?>">
<header class="site">
    <div class="wrap">
        <a class="brand" href="<?= Html::e($view->urls->main('/')) ?>"><?= Logo::lockupHtml(32) ?></a>
        <nav class="main" aria-label="Site">
<?php foreach ($view->nav() as $key => [$label, $href]): ?>
            <a href="<?= Html::e($href) ?>"<?php if ($key === $view->current): ?> aria-current="page"<?php endif; ?>><?= Html::e($label) ?></a>
<?php endforeach; ?>
            <a class="nav-search" href="<?= Html::e($view->urls->main('/search')) ?>"<?php if ($view->page === 'search'): ?> aria-current="page"<?php endif; ?>>Search</a>
        </nav>
        <div class="head-right">
<?php if ($view->page !== 'search'): ?>
            <a class="search-pill" href="<?= Html::e($view->urls->main('/search')) ?>">Search the docs <kbd>/</kbd></a>
<?php endif; ?>
            <a class="head-icon" href="<?= Html::e(SiteUrls::GITHUB) ?>" title="Tabularr on GitHub" aria-label="Tabularr on GitHub">
                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0c4.42 0 8 3.58 8 8a8.013 8.013 0 0 1-5.45 7.59c-.4.08-.55-.17-.55-.38 0-.27.01-1.13.01-2.2 0-.75-.25-1.23-.54-1.48 1.78-.2 3.65-.88 3.65-3.95 0-.88-.31-1.59-.82-2.15.08-.2.36-1.02-.08-2.12 0 0-.67-.22-2.2.82-.64-.18-1.32-.27-2-.27-.68 0-1.36.09-2 .27-1.53-1.03-2.2-.82-2.2-.82-.44 1.1-.16 1.92-.08 2.12-.51.56-.82 1.28-.82 2.15 0 3.06 1.86 3.75 3.64 3.95-.23.2-.44.55-.51 1.07-.46.21-1.61.55-2.33-.66-.15-.24-.6-.83-1.23-.82-.67.01-.27.38.01.53.34.19.73.9.82 1.13.16.45.68 1.31 2.69.94 0 .67.01 1.3.01 1.49 0 .21-.15.45-.55.38A7.995 7.995 0 0 1 0 8c0-4.42 3.58-8 8-8Z"/></svg>
            </a>
            <button class="theme-btn head-icon" type="button" id="theme-btn" title="Switch theme" aria-label="Switch theme">
                <svg class="moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                <svg class="sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4.5"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></svg>
            </button>
            <a class="btn primary small" href="<?= Html::e($view->urls->main('/download')) ?>">Download</a>
        </div>
    </div>
</header>

<?= $view->bodyHtml ?>

<footer>
    <div class="wrap">
        <div><a class="brand" href="<?= Html::e($view->urls->main('/')) ?>"><?= Logo::lockupHtml(24) ?></a><p class="tag">Every file. Every track. Every source. One table.</p><p class="made-by"><span class="made-by-parts"><span>Created by Christian Malazarte</span> <span>&copy; 2023&ndash;2026</span></span> <span>Free software under the <a href="<?= Html::e($view->urls->main('/download#license')) ?>">GNU AGPL</a></span></p></div>
        <div><h4 class="caps">Product</h4><?php foreach ($view->product() as [$label, $href]): ?><a href="<?= Html::e($href) ?>"><?= Html::e($label) ?></a><?php endforeach; ?></div>
        <div><h4 class="caps">Docs</h4><?php foreach ($view->docs() as [$label, $href]): ?><a href="<?= Html::e($href) ?>"><?= Html::e($label) ?></a><?php endforeach; ?></div>
        <div><h4 class="caps">Project</h4><a href="<?= Html::e($view->urls->main('/about')) ?>">About</a><a href="<?= Html::e($view->urls->main('/brand')) ?>">Brand</a><a href="<?= Html::e($view->urls->main('/download#license')) ?>">License</a><a href="<?= Html::e($view->urls->main('/feedback')) ?>">Feedback</a><a href="<?= Html::e($view->urls->main(LayoutView::PRIVACY)) ?>">Privacy</a></div>
        <p class="trademarks"><?= Html::e($view->trademarkLine()) ?></p>
    </div>
</footer>

<dialog id="lightbox" class="lightbox" aria-label="Screenshot"><div class="lightbox-view"><img alt="" draggable="false"></div><div class="lightbox-bar"><p class="lightbox-caption"></p><button type="button" class="lightbox-close" aria-label="Close">&#10005;</button></div></dialog>
<script src="/assets/site.js" defer></script>
<?php foreach ($view->scripts as $script): ?>
<script src="<?= Html::e($script) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
