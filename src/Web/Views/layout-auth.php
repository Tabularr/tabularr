<?php declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\Brand;
use App\Web\Presenters\StyleCascade;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

?>
<!doctype html>
<?php
/**
 * Minimal shell for the pre-authentication pages (currently just /login).
 *
 * Not layout.php. That shell publishes the Mercure subscribe URL, which carries the
 * hub's subscriber JWT, an import map of ~84 ES modules, the app-memory widget, and
 * the full settings sidebar. All of it would be served to someone who has not signed
 * in, and none of it is needed by a page with two inputs and a button.
 *
 * Eight stylesheets instead of ~48, no import map, no JS modules. The only script is a
 * few lines inline, because loading a module graph to detect caps-lock would undo the
 * point of the file.
 *
 * @var string $pageTitle
 * @var string $contentHtml
 */
$__theme = ViewEscape::escape(Cast::toString($theme ?? 'dark'));
$assetStamp = AssetVersionStamp::fromServer();
$assetRoot = $assetStamp->webRoot;
$cssDir = $assetRoot . '/assets/css/app';

// Same ?v=<hash of the file> stamping the app layout uses, so the Caddyfile's immutable-year
// rule applies here too (a changed file is a changed URL). fonts.css and tokens.css come first
// and the themes after them in the same layer, as in layout.php, because a theme overrides the
// defaults tokens.css gives on `:root` only by coming later.
$sheets = [];
foreach ([['fonts', 'tokens'], ['tokens', 'tokens']] as [$module, $layer]) {
    if (is_file($cssDir . '/' . $module . '.css')) {
        $sheets[] = ['href' => $assetStamp->url('/assets/css/app/' . $module . '.css'), 'layer' => $layer];
    }
}
$themesDir = $assetRoot . '/assets/css/themes';
foreach (['light', $__theme] as $themeName) {
    $themeFile = $themesDir . '/' . $themeName . '.css';
    if (is_file($themeFile)) {
        $sheets[] = ['href' => $assetStamp->url('/assets/css/themes/' . $themeName . '.css'), 'layer' => 'tokens'];
    }
}
foreach ([['base', 'base'], ['buttons', 'components'], ['forms', 'components'], ['badge', 'components'], ['card', 'components'], ['logo', 'components'], ['auth', 'features']] as [$module, $layer]) {
    $cssFile = $cssDir . '/' . $module . '.css';
    if (is_file($cssFile)) {
        $sheets[] = ['href' => $assetStamp->url('/assets/css/app/' . $module . '.css'), 'layer' => $layer];
    }
}
$csrfToken = Cast::toString($csrfToken ?? ($_SESSION['_csrf_token'] ?? ''));
?>
<html lang="en" data-theme="<?= $__theme; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= ViewEscape::escape(Cast::toString($pageTitle ?? 'Sign In')); ?></title>
    <?= Brand::faviconHtml($assetStamp); ?>
    <meta name="csrf-token" content="<?= ViewEscape::escape($csrfToken); ?>">
    <meta name="robots" content="noindex, nofollow">
    <?php
    echo '<style nonce="' . ViewEscape::escape(Cast::toString($cspNonce ?? '')) . '" id="auth-cascade">' . "\n";
    echo '@layer tokens, base, components, features;' . "\n";
    foreach ($sheets as $sheet) {
        echo StyleCascade::importRule($sheet['href'], $sheet['layer']);
    }
    echo '</style>' . "\n";
    ?>
</head>
<body class="standalone-shell">
<?php require __DIR__ . '/partials/old-browser.php'; ?>
<main class="auth-main"><?= Cast::toString($contentHtml ?? ''); ?></main>
</body>
</html>
