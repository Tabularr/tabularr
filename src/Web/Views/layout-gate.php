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
 * Shell for the pages the app serves when it cannot serve itself.
 *
 * Not layout.php, and not layout-auth.php either. layout.php publishes the Mercure
 * subscribe URL, an import map of ~84 ES modules and the settings sidebar, none of which
 * a page that exists because the database is mid-migration can rely on, since several of
 * those globals are populated from settings this app reads out of that database.
 * layout-auth.php is closer but pulls in the sign-in styles and is a security-sensitive
 * file that should not grow a second purpose.
 *
 * The rule for anything rendered through here: no database, no container services, no
 * per-request globals. Stylesheets are read off disk, and everything else comes from the
 * caller. If this page needed the app to be healthy, it could never be shown.
 *
 * The theme a person chose lives in the database, which this page cannot read, so every
 * other page keeps that choice in the browser's storage (theme-switch.js writes it), and the
 * first script below puts it on `<html>` before anything is painted. Every theme on disk is
 * loaded for that reason, as layout.php loads them. A browser that holds no choice, or that
 * runs no script, gets the Auto theme, which follows the browser's light or dark setting.
 *
 * @var string $pageTitle
 * @var string $contentHtml
 * @var int    $refreshSeconds  Meta-refresh interval; 0 disables it.
 */
$__theme = 'auto';

// The storage key theme-switch.js writes the theme of every page Tabularr serves under.
$__rememberedThemeKey = 'tabularr-theme';

$assetStamp = AssetVersionStamp::fromServer();
$assetRoot = $assetStamp->webRoot;
$cssDir = $assetRoot . '/assets/css/app';
$refreshSeconds = Cast::toInt($refreshSeconds ?? 0);

// Same ?v=<hash of the file> stamping the other layouts use, so a changed file is a changed URL.
// fonts.css and tokens.css come first and the themes after them in the same layer, as in
// layout.php, because a theme overrides the defaults tokens.css gives on `:root` only by coming
// later. light.css is the `:root` fallback that every other theme overrides by coming later, so
// it is the first theme, and the rest follow by name.
$sheets = [];
foreach ([['fonts', 'tokens'], ['tokens', 'tokens']] as [$module, $layer]) {
    if (is_file($cssDir . '/' . $module . '.css')) {
        $sheets[] = ['href' => $assetStamp->url('/assets/css/app/' . $module . '.css'), 'layer' => $layer];
    }
}
$themeNames = [];
$themeFiles = glob($assetRoot . '/assets/css/themes/*.css');
foreach (is_array($themeFiles) ? $themeFiles : [] as $themeFile) {
    $themeNames[] = basename($themeFile, '.css');
}
sort($themeNames);
usort($themeNames, static fn(string $a, string $b): int => ($b === 'light') <=> ($a === 'light'));
foreach ($themeNames as $themeName) {
    $sheets[] = ['href' => $assetStamp->url('/assets/css/themes/' . $themeName . '.css'), 'layer' => 'tokens'];
}
foreach ([['base', 'base'], ['progress', 'components'], ['spinner', 'components'], ['card', 'components'], ['buttons', 'components'], ['gate', 'features']] as [$module, $layer]) {
    $cssFile = $cssDir . '/' . $module . '.css';
    if (is_file($cssFile)) {
        $sheets[] = ['href' => $assetStamp->url('/assets/css/app/' . $module . '.css'), 'layer' => $layer];
    }
}
?>
<html lang="en" data-theme="<?= $__theme; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= ViewEscape::escape(Cast::toString($pageTitle ?? 'Working')); ?></title>
    <?= Brand::faviconHtml($assetStamp); ?>
    <meta name="robots" content="noindex, nofollow">
    <?php if ($refreshSeconds > 0): ?>
        <?php
        // A meta refresh, not a fetch loop. This page is shown when the app may be
        // unable to answer anything at all, and a plain reload is the one recovery
        // mechanism that cannot itself break, because it needs no JavaScript, no route
        // and no running application. The polling script below is the nicer path when
        // it works, and this is the floor underneath it.
        ?>
        <meta http-equiv="refresh" content="<?= $refreshSeconds ?>">
    <?php endif; ?>
    <?php
    // A theme the shell did not load is never applied, so a theme file deleted since the
    // person chose it leaves the page on Auto rather than on no theme at all. The storage
    // read can throw when the browser refuses storage, which leaves Auto too.
    echo '<script nonce="' . ViewEscape::escape(Cast::toString($cspNonce ?? '')) . '" id="gate-theme">'
        . 'try{var t=localStorage.getItem(' . ViewEscape::jsonScript($__rememberedThemeKey) . ');'
        . 'if(t&&' . ViewEscape::jsonScript($themeNames) . '.indexOf(t)!==-1){document.documentElement.setAttribute("data-theme",t);}}catch(e){}'
        . '</script>' . "
";
    echo '<style nonce="' . ViewEscape::escape(Cast::toString($cspNonce ?? '')) . '" id="gate-cascade">' . "\n";
    echo '@layer tokens, base, components, features;' . "\n";
    foreach ($sheets as $sheet) {
        echo StyleCascade::importRule($sheet['href'], $sheet['layer']);
    }
    echo '</style>' . "\n";
    ?>
</head>
<body class="standalone-shell">
<?php require __DIR__ . '/partials/old-browser.php'; ?>
<main class="gate-shell<?= ($wideShell ?? false) === true ? ' gate-shell--wide' : '' ?>">
    <?= Cast::toString($contentHtml ?? ''); ?>
</main>
<?php
// The copy buttons of the commands a gate page gives, because the page loads none of the app's
// scripts. The clipboard API exists only in a secure context, so a page over plain HTTP on the
// network copies through a selected text area instead.
if (str_contains(Cast::toString($contentHtml ?? ''), 'gate-copy')): ?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    document.querySelectorAll('.gate-copy').forEach(function (button) {
        button.addEventListener('click', function () {
            var text = button.getAttribute('data-copy-text') || '';
            var label = button.textContent;
            var done = function (ok) {
                button.textContent = ok ? 'Copied' : 'Select and copy it';
                window.setTimeout(function () { button.textContent = label; }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
                return;
            }
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            var copied = false;
            try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
            document.body.removeChild(area);
            done(copied);
        });
    });
</script>
<?php endif; ?>
</body>
</html>
