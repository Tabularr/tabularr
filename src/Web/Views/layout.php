<?php declare(strict_types=1); ?>
<!doctype html>
<?php
use App\Config\Deployment\MercureHubIdentity;
use App\Config\Model\ClientFilesystem;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Health\SystemHealthService;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\LaunchId;
use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\AppDestination;
use App\Web\Config\CommandKey;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsMoves;
use App\Web\Config\SettingsNavigation;
use App\Web\Config\SettingsSidebarGroup;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Brand;
use App\Web\Presenters\FeedbackLink;
use App\Web\Presenters\HelpButton;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MediaServerTypes;
use App\Web\Presenters\MetadataProviderTypes;
use App\Web\Presenters\PathDisplay;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\QuitDetail;
use App\Web\Presenters\RestartEffect;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\SettingsNavLink;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\StyleCascade;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use App\Web\Services\TopbarCounts;
use App\Web\Setup\SetupStep;
use App\Web\Templating\AssetVersionStamp;

/**
 * The application shell every full page is rendered into.
 *
 * Three of its inputs are markup rather than values, and each says so in its name, the
 * convention this repository uses for anything that must not be escaped again on the way
 * out. Everything else the layout prints goes through ViewEscape::escape() or a cast.
 *
 * @param string $contentHtml The page body, already rendered by the controller.
 * @param string $helpMenuHtml The help's menu in the sidebar of a help page, already rendered by its controller.
 * @param string $matchesMenuHtml The Matches list in the sidebar of a Metadata Matches page, already rendered by its controller.
 */
/** @var TaskKeyRoles|null $taskKeyRoles The view global holding the task keys by role. */
$taskKeyRoles = $taskKeyRoles ?? null;
$__theme = ViewEscape::escape(Cast::toString($theme ?? 'dark'));

// The browser is on the machine the app runs on, and the app can show a file there, so it
// may be offered the desktop actions the row context menu otherwise shows only inside
// TabularrShell.exe (see context-menus.js, which offers the same items when
// `isDesktopShell()` says so). Rendered by the server, because only the server knows who it is talking to: the shell's own class is
// added by desktop-shell.js at startup, and a page has no way to ask "am I on the same
// computer as the thing that served me". A partial rendered outside the web runtime has
// no global and gets nothing, which is the safe direction.
$__hostClasses = ($localClient ?? false) ? 'is-local-client' : '';

// Settings → General → Appearance → "Slim scrollbars". base.css asks for
// `scrollbar-width: thin` on `*`, and this attribute is how the root element, which that
// `*` also matches, hands the whole page back to the OS bar. Written even when on, so
// the CSS has one attribute to key off rather than an absence. Missing on a partial
// rendered outside the web runtime, and the CSS reads that as "slim", which is the
// shipped appearance.
$__thinScrollbars = ($thinScrollbars ?? true) ? '1' : '0';

// Settings → General → Appearance → "Tag chips". tag-chip.css paints every title tag
// chip from this attribute. Missing on a partial rendered outside the web runtime, and the
// CSS reads that as Simple, which is the default.
$__titleTagStyle = ($titleTagStyle ?? 'simple') === 'colorful' ? 'colorful' : 'simple';
?>
<html lang="en" data-theme="<?= $__theme; ?>" data-thin-scrollbars="<?= $__thinScrollbars; ?>"
      data-tag-style="<?= $__titleTagStyle; ?>" data-command-key="<?= ViewEscape::escape(CommandKey::current()->label()) ?>"
      class="<?= $__hostClasses; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= ViewEscape::escape(Cast::toString($pageTitle ?? AppVersion::NAME)); ?></title>
    <?php $csrfToken = Cast::toString($csrfToken ?? ($_SESSION['_csrf_token'] ?? '')); ?>
    <meta name="csrf-token" content="<?= ViewEscape::escape($csrfToken); ?>">
    <?php $assetStamp = AssetVersionStamp::fromServer(); ?>
    <?php $assetRoot = $assetStamp->webRoot; ?>
    <?= Brand::faviconHtml($assetStamp); ?>
    <?php
    $cssDir = $assetRoot . '/assets/css/app';
    $cssLayers = [
            'tokens' => ['fonts', 'tokens'],
            'base' => ['base'],
            'components' => [
                    'buttons', 'segmented-control', 'tabs', 'progress', 'forms', 'search-field', 'menu', 'jump-list', 'popover', 'empty-state', 'spinner', 'badge', 'state-dot', 'experimental-notice', 'chip', 'hidden-line', 'diff-view', 'change-list', 'compare', 'language-field', 'track-flag', 'card', 'data-table', 'list-toolbar', 'sidebar', 'top-search', 'layout', 'mem-widget', 'path-nav', 'toolbar', 'table', 'media-grid', 'table-options', 'pagination',
                    'task-chips', 'chip-tooltip', 'copy-slot', 'breakdown', 'inline-status', 'media-panel', 'posters-view', 'shared-builder', 'preset-review', 'token-field',
                    'tag-chip', 'combobox', 'date-field', 'color-picker', 'icon-picker', 'folder-picker', 'modals', 'toast', 'bulk-bar', 'tooltip', 'help-panel', 'modal-art', 'system-menu', 'switch', 'reference-disclosure', 'issue-region', 'path-mapping', 'option-row', 'option-lines', 'condition-rows', 'columns-picker', 'style-when', 'style-display', 'template-input',
                    'section-nav', 'drop-zone', 'drop-line', 'choice-card', 'kind-picker', 'step-progress', 'icon-tile', 'logo', 'provider-credit', 'list-head', 'stat-tile', 'episode-orders', 'set-episode-order', 'growth-chart', 'code-token', 'key-caps', 'log-pane',
            ],
            'features' => [
                    'library-stats-panel', 'media-detail-panel', 'column-builder', 'task-picker', 'history-modal', 'preview', 'audio-player', 'cli-viewer', 'ctx-dialog', 'bulk-rename', 'upload',
                    'edit-tracks', 'edit-tracks-bulk', 'edit-tracks-presets', 'metadata-choices',
                    'filter-builder', 'style-builder', 'preset-merge', 'preset-browser', 'track-preset-builder', 'task-monitor', 'task-log',
                    'subtitle-preview', 'settings', 'settings-shell', 'settings-connections', 'settings-libraries', 'settings-security',
                    'settings-schedules', 'settings-task-presets', 'settings-script-tasks', 'settings-triggers', 'settings-notifications', 'settings-title-tags', 'settings-title-tags-page', 'settings-title-tags-sync', 'title-tag-editor', 'title-edit', 'settings-logs', 'settings-events',
                    'settings-trash', 'settings-status', 'settings-keyboard', 'shortcut-help', 'help-page', 'task-dashboard', 'staged-files', 'setup', 'provider-match', 'new-subtitles', 'subtitle-manager', 'subtitle-step', 'subtitle-step-layout', 'subtitle-step-lost', 'subtitle-step-sync', 'subtitle-step-convert', 'subtitle-step-cover', 'subtitle-step-spelling', 'default-apps',
            ],
            'states' => ['style-decorations', 'style-shapes', 'row-status', 'interaction-states'],
    ];

    // The cascade is collected first and emitted twice, because the two emissions
    // do different jobs. @import inside an inline <style> is invisible to the
    // browser's preload scanner, which reads raw markup, so it sees <link> hrefs
    // while the HTML is still streaming but never looks inside a stylesheet.
    // Without the hints below, none of these render-blocking sheets is
    // discovered until the <style> has been parsed, and then they queue behind
    // whatever the 141 ES modules have already claimed of HTTP/1.1's six connections.
    // The @imports stay, because they are what puts each sheet in its @layer.
    // <link> has no layer attribute in any shipping browser, and an unlayered
    // stylesheet would beat every layered one. Same URL both times, so the import
    // is served from the preload rather than fetched twice.
    /** @var list<array{href: string, layer: string}> $cascade */
    $cascade = [];
    $addToCascade = static function (string $href, string $layer) use (&$cascade): void {
        $cascade[] = ['href' => $href, 'layer' => $layer];
    };

    // Every same-origin asset URL carries ?v=<hash of the file's bytes> so that the Caddyfile
    // can hand it an immutable, never-revalidated year, because a changed file is a changed
    // URL, and a file an update leaves as it was keeps its URL and stays in the browser's cache.
    // See AssetVersionStamp.
    //
    // No player CSS here. Plyr is not loaded at all, and shaka's own controls.min.css
    // is loaded into this same `vendor` layer by app/player-runtime when a video
    // preview opens. Both were cross-origin @imports on the critical path of every
    // page, so first paint waited on cdn.plyr.io and cdn.jsdelivr.net.
    $addToCascade($assetStamp->url('/assets/fontawesome/css/all.min.css'), 'vendor');

    foreach ($cssLayers as $layer => $cssModules) {
        foreach ($cssModules as $css) {
            $cssFile = "$cssDir/$css.css";
            if (is_file($cssFile)) {
                $addToCascade($assetStamp->url('/assets/css/app/' . $css . '.css'), $layer);
            }
        }
    }

    // Auto-discovered theme CSS files. All are loaded, and the data-theme attribute on
    // <html> controls which applies. light.css uses :root (specificity 0,0,1,0) as the
    // default and all other themes use [data-theme="..."] (also 0,0,1,0), so light.css
    // must load first for the themed overrides to win by source order.
    $themesDir = $assetRoot . '/assets/css/themes';
    $themeFiles = glob($themesDir . '/*.css');
    if (is_array($themeFiles)) {
        sort($themeFiles);
        // Emit light.css first (the :root fallback), then all others.
        $addTheme = static function (string $themeFile) use ($addToCascade, $assetStamp): void {
            $themeName = basename($themeFile, '.css');
            $addToCascade($assetStamp->url('/assets/css/themes/' . $themeName . '.css'), 'tokens');
        };
        foreach ($themeFiles as $themeFile) {
            if (basename($themeFile) === 'light.css') {
                $addTheme($themeFile);
                break;
            }
        }
        foreach ($themeFiles as $themeFile) {
            if (basename($themeFile) !== 'light.css') {
                $addTheme($themeFile);
            }
        }
    }

    foreach ($cascade as $sheet) {
        echo '<link rel="preload" as="style" href="'
                . ViewEscape::escape($sheet['href']) . '">' . "\n";
    }

    // The two font files every page draws, so their downloads start with the stylesheets rather
    // than after the first layout. An icon takes its width from the icon font, so a late one
    // moves the top bar. They are unstamped because the stylesheets name them unstamped, and a
    // preload is reused only under the URL the stylesheet asks for. A font is fetched in CORS
    // mode even from this origin, so the preload needs `crossorigin` to match.
    echo '<link rel="preload" as="font" type="font/woff2" href="/assets/fonts/ibm-plex/IBMPlexSansVar-Roman-Latin1.woff2" crossorigin>' . "\n";
    echo '<link rel="preload" as="font" type="font/woff2" href="/assets/fontawesome/webfonts/fa-solid-900.woff2" crossorigin>' . "\n";

    echo '<style nonce="' . ViewEscape::escape(Cast::toString($cspNonce ?? '')) . '" id="app-cascade">' . "\n";
    echo '@layer vendor, tokens, base, components, features, states, overrides;' . "\n";
    foreach ($cascade as $sheet) {
        echo StyleCascade::importRule($sheet['href'], $sheet['layer']);
    }
    echo '</style>' . "\n";

    // htmx is served from this app, not unpkg.com. It is a render-blocking head script,
    // because the browser pins document.readyState at "loading" until it resolves, so a
    // CDN in front of it puts the whole first paint of every page behind a network round
    // trip. On an offline or LAN deployment that is a latent outage, and in the
    // Playwright visual suite it was a measured one: on the single-threaded `php -S`
    // fixture roughly one navigation in twenty never reached domcontentloaded
    // (docs/TESTING.md "The visual suite").
    //
    // Same ?v=<hash> stamp as every other same-origin asset, so the Caddyfile can
    // hand it the immutable year. The integrity hash is kept even though it is
    // same-origin, because it is what makes a corrupted or half-written vendored file
    // fail loudly instead of disabling every hx-* attribute in the app.
    // HtmxVendoringTest recomputes it from the file on disk, so a future htmx upgrade
    // fails the build here rather than in a browser.
    $htmxUrl = $assetStamp->url('/assets/htmx/htmx.min.js');
    ?>
    <?php
    // htmx reads this at load, so it has to precede the script tag above nothing and
    // follow nothing either: the element is what htmx looks for, and it looks once.
    //
    // `includeIndicatorStyles` is off because htmx otherwise appends a <style> element to
    // the head, which a Content Security Policy counts under style-src-elem and reports on
    // every page. Its two rules are owned in base.css instead, so the injection is gone
    // rather than permitted. See docs/SECURITY.md.
    //
    // `allowEval` off refuses htmx's own `new Function` compilation, which is what an
    // `hx-on` attribute and a `js:` expression are built with. A nonce policy refuses that
    // without `'unsafe-eval'`, which cannot be granted, because the same grant lets any
    // string the page can be made to hold run as code. No attribute in this app needs it:
    // `ViewInlineHandlerScanner` walks every view and holds the count at zero, and the
    // behavior those attributes carried lives in web/assets/js/app/actions.js.
    //
    // `selfRequestsOnly` off would let an injected `hx-get` reach another origin, carrying
    // whatever the page holds. It is htmx 2's default and is pinned here so an upgrade
    // that changes the default does not change this app.
    //
    // All three are set here rather than from main.js, because htmx reads this element at
    // load and this is the one place its configuration is decided.
    ?>
    <meta name="htmx-config" content="<?= ViewEscape::jsonAttribute([
            'includeIndicatorStyles' => false,
            'allowEval' => false,
            'selfRequestsOnly' => true,
    ]) ?>">
    <script src="<?= ViewEscape::escape($htmxUrl); ?>"
            integrity="sha384-H5SrcfygHmAuTDZphMHqBJLc3FhssKjG7w/CeCpFReSfwBWDTKpkzPP8c+cLsK+V"></script>
    <?php
    // Parser-blocking, so the desktop app's Back, Forward and Reload and its window buttons are
    // in the first paint and the search box beside them never shifts. A module runs too late for
    // that. The title bar mode is the shell's last answer, which desktop/src/title_bar.rs stores
    // after every page load and corrects here if it was wrong.
    ?>
    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
        if (window.__TAURI__) {
            document.documentElement.classList.add("is-desktop-shell");
            let titleBar = null;
            try {
                titleBar = window.localStorage.getItem("tabularr.title-bar");
            } catch {
                titleBar = null;
            }
            if (titleBar !== "system") {
                document.documentElement.classList.add("has-app-title-bar");
            }
        }
    </script>
    <style nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
        /* The row height comes from MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX.
           CSS files read var(--table-row-height) rather than a pixel value of their own. */
        :root {
            --table-row-height: <?= MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX ?>px;
        }
    </style>
</head>
<?php
// Client-mount map for JS (the row context menu's "copy path as your client sees it"
// actions). Set as a template global by WebRuntimeBootstrapper::beginRequest from the
// freshly-hydrated Config, so a Path Translation save propagates on the next request.
$clientMountsJson = ViewEscape::jsonAttribute(is_array($clientMounts ?? null) ? $clientMounts : []);
$clientFilesystemValue = (ClientFilesystem::tryFrom(
        Cast::toString($clientFilesystem ?? ''),
) ?? ClientFilesystem::Windows)->value;

// Which form the JS-built path surfaces (path-nav breadcrumbs, the move/copy live
// preview, the task chip) render in, the client mirror of PathDisplay, from the same
// per-request global. An absent global, on a partial rendered outside the web runtime,
// means the server form.
/** @var \App\Web\Presenters\PathDisplay|null $pathDisplay */
$pathDisplayMode = ($pathDisplay ?? null) instanceof PathDisplay && $pathDisplay->isClientMode()
        ? 'client'
        : 'server';
$topSearchTypeValues = GeneralSearchTypeCatalog::parse(
        isset($topSearchTypesStored) ? Cast::toString($topSearchTypesStored) : null,
);
// The full placeholder names everything a search can find, whichever result types are shown.
// The page arrives with Search, which fits any field, and top-search.js shows the full text only
// once it has measured that the field holds all of it.
$topSearchPlaceholder = 'Search files, titles, TVDB, TMDB, IMDb, MusicBrainz…';
$topSearchTypeCombo = ViewEscape::jsonAttribute([
        'name' => 'types',
        'options' => GeneralSearchTypeCatalog::options(),
        'value' => $topSearchTypeValues,
        'multiSelect' => true,
        'checkmark' => true,
        'closeOnSelect' => false,
        'className' => 'top-search-type-combo combobox--icon-menu combobox--icon-menu-nav',
        'icon' => Icon::SettingsGeneral->classes(),
        'ariaLabel' => 'Search Result Types',
        // The same setting as Settings, Media Table, Filters, offered where it acts. It is checked
        // while the stored ui.top_search_all_libraries is off.
        'footerToggle' => [
                'label' => 'Search Only Current Library and Folder',
                'checked' => !($topSearchAllLibraries ?? true),
                'action' => 'top-search.toggle-all-libraries',
                'title' => 'A search from the top bar looks only in the library and the folder that the Media Table shows.',
        ],
]);
?>
<?php
// CSRF for every HTMX request, declared once. `hx-headers` is an inherited attribute,
// so a descendant's hx-post picks this up without repeating it, including markup that
// HTMX itself swapped in, because inheritance is resolved from the live DOM ancestry at
// request time. That last property is why this is not a per-element attribute:
// partials/scan-button.php replaces the Scan Libraries button on every scan-state push,
// so an attribute written on the button in the page template would survive exactly one
// swap. Every HTMX target in this app is same-origin (no hx-* points at another host),
// so there is nowhere for the token to leak.
$__csrfHeaders = ViewEscape::jsonAttribute(['X-CSRF-Token' => $csrfToken]);
?>
<?php
// SettingsDestination assigns pages to the sidebar groups in catalog order.
// The topbar gear reads every page, including conditional links.
$__settingsActiveNav = Cast::toString($activeNav ?? '');
$__settingsNavGroups = [];
foreach (SettingsSidebarGroup::cases() as $__group) {
    $__settingsNavGroups[$__group->value] = array_map(
        static fn(SettingsDestination $page): string => $page->pageId(),
        $__group->pages(),
    );
}
$__settingsActive = in_array($__settingsActiveNav, SettingsDestination::pageIds(), true);
// The page's frame, which layout.css reads from <body> to size the sidebar and the content.
$__pageLayout = match (true) {
    $__settingsActiveNav === 'media-table' => 'media-table',
    $__settingsActiveNav === 'dashboard' => 'task-dashboard',
    $__settingsActiveNav === 'staged' => 'staged-files',
    $__settingsActiveNav === 'new-subtitles' => 'new-subtitles',
    $__settingsActiveNav === 'setup' => 'setup',
    $__settingsActive, $__settingsActiveNav === 'help', $__settingsActiveNav === 'review-matches' => 'canvas',
    default => '',
};
?>
<body class="app-shell"
      data-layout="<?= $__pageLayout ?>"
      hx-headers="<?= $__csrfHeaders ?>"
      data-page="<?= ViewEscape::escape(Cast::toString($activeNav ?? 'none')) ?>"
      data-client-mounts="<?= $clientMountsJson ?>"
      data-client-filesystem="<?= ViewEscape::escape($clientFilesystemValue) ?>"
      data-path-display="<?= ViewEscape::escape($pathDisplayMode) ?>"
      <?php // app/tooltip reports a native title outside a clipped value only in development mode.?>
      <?= ($developmentMode ?? false) ? 'data-development-mode' : '' ?>
        <?php
        // Whether the server runs on Windows, where a folder field that names a share on
        // another computer makes the server sign in to it. share-note.js warns there only.
        ?>
      data-server-windows="<?= HostPlatform::current()->isWindows() ? '1' : '0' ?>"
        <?php
        // Which launch of the server rendered this page. The restart overlay compares it
        // against what /api/health reports and reloads when they differ, because a restart
        // that finishes between two once-a-second polls is otherwise invisible to it. Read
        // statically here, as LifecycleSupervision is above: it describes the process, not
        // the request. Empty without a supervisor, and the overlay falls back to its
        // down-then-up rule then.
        ?>
      data-launch-id="<?= ViewEscape::escape(LaunchId::current()) ?>"
        <?php
        // Whether the app may change the user's files at all. Every module that disables a
        // control with the reason reads it here rather than fetching the setting, so one
        // request answers it once for the context menus, the task picker and the dashboard.
        // A partial rendered outside the web runtime carries no global, and reads as read
        // and write, which is what the app did before the setting existed.
        ?>
      data-library-read-only="<?= ($libraryReadOnly ?? false) ? '1' : '0' ?>">
<?php require __DIR__ . '/partials/old-browser.php'; ?>
<?php // The help's menu and the bar come before the text of a help page, so its first tab stop skips them.?>
<?php if ($__settingsActiveNav === 'help'): ?>
    <a class="topbar-skip" href="#help-text">Skip to the Text</a>
<?php endif; ?>
<header class="topbar">
    <div class="brand">
        <a href="/" class="brand-link">
            <?= Brand::logoHtml('brand-logo'); ?>
        </a>
    </div>
    <?php
    // Back, Forward and Reload for the desktop app, whose window has no browser controls. They
    // are hidden until `is-desktop-shell` is on <html>, because a browser has its own.
    ?>
    <div class="topbar-history" role="group" aria-label="History">
        <button type="button" class="topbar-history-btn" data-action="history.back" data-tooltip="Back" aria-label="Back">
            <?= Icon::Back->html(); ?>
        </button>
        <button type="button" class="topbar-history-btn" data-action="history.forward" data-tooltip="Forward" aria-label="Forward">
            <?= Icon::Forward->html(); ?>
        </button>
        <button type="button" class="topbar-history-btn" data-action="page.reload" data-tooltip="Reload" aria-label="Reload">
            <?= Icon::Reload->html(); ?>
        </button>
    </div>
    <div class="top-search-shell"
         data-search-all-libraries="<?= ($topSearchAllLibraries ?? true) ? '1' : '0' ?>"
         data-jump-keeps-filter-preset="<?= ($jumpKeepsFilterPreset ?? true) ? '1' : '0' ?>"
         data-title-keeps-filter-preset="<?= ($titleKeepsFilterPreset ?? false) ? '1' : '0' ?>">
        <?= SearchField::open(fill: true) ?>
        <input
                id="top-search"
                class="search-field-input"
                type="search"
                name="q"
                aria-label="Search"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="top-search-suggestions"
                aria-expanded="false"
                value="<?= ViewEscape::escape(Cast::toString($topSearchValue ?? '')); ?>"
                placeholder="Search"
                data-full-placeholder="<?= $topSearchPlaceholder; ?>"
                autocomplete="off"
                hx-get="/media/search"
                hx-target="#top-search-suggestions"
                hx-trigger="input delay:250ms"
                hx-sync="this:replace"
                hx-include="closest .top-search-shell"
        >
        <?= SearchField::close() ?>
        <label class="sr-only" for="top-search-type-filter-input">Filter Search Result Types</label>
        <div id="top-search-type-filter"
             class="top-search-type-filter"
             data-tooltip="Filter search result types"
             data-combo="<?= $topSearchTypeCombo; ?>"></div>
        <div id="top-search-suggestions" class="search-suggestions" role="listbox" aria-label="Search Suggestions"></div>
    </div>
    <div class="topbar-actions">
        <?php
        // The read-only indicator, before the health badge and never inside it.
        require __DIR__ . '/partials/topbar-library-access.php';
        require __DIR__ . '/partials/topbar-plain-http.php';
        ?>
        <?php
        // System health badge.
        // The badge's mere presence carries the signal; when nothing is wrong the
        // partial still emits a hidden #topbar-health node so an HTMX OOB swap
        // from Status (dismiss / clear boot errors) has something to replace.
        //
        // Issues come from SystemHealthService (a template global set per request
        // by WebRuntimeBootstrapper). The null-guard keeps the layout renderable
        // in isolation, e.g. the 404 path. One issues() call, and count, worst and
        // tooltip are all derived from that list inside the partial.
        $__health = ($systemHealth ?? null) instanceof SystemHealthService
                ? $systemHealth
                : null;
        $healthIssues = $__health?->issues() ?? [];
        $oob = false;
        require __DIR__ . '/partials/topbar-health.php';
        ?>
        <?php
        // The alerts and the three-dot More Pages button, with every alert page's count read here
        // so the bar is settled in the first paint and never shifts. The null-guard keeps the
        // layout renderable in isolation, as the health badge's does. The More Pages menu sits
        // beside the region rather than in it, because the region's refresh would close an open menu.
        $__topbarCounts = ($topbarCounts ?? null) instanceof TopbarCounts ? $topbarCounts : null;
        $__alerts = $__topbarCounts?->alerts(($matchesFigures ?? null) instanceof MatchesFigures ? $matchesFigures : null);
        $alertCounts = $__alerts->counts ?? [];
        $alertPages = $__alerts->pages ?? AppDestination::alertPages();
        $alertLinks = $__alerts->links ?? [];
        $alertNames = $__alerts->names ?? [];
        $alertWatched = $__alerts->watched ?? $alertPages;
        ?>
        <div class="topbar-pages" id="topbar-pages">
            <?php
            $withMenuRows = false;
            require __DIR__ . '/partials/topbar-alerts.php';
            ?>
            <div class="menu menu--end topbar-pages-menu" id="topbar-pages-menu" role="menu" aria-label="More Pages" hidden>
                <?php
                // Only the pages that wait for a person. Setup, which a person uses once, leads the
                // Settings sidebar, and Help is the bar's help button and the system menu's item.
                require __DIR__ . '/partials/topbar-pages-rows.php';
                ?>
            </div>
        </div>
        <?php
        // Tasks is its icon alone while nothing runs, and its name and count while something
        // does, which layout.css draws from the count's being hidden. The count comes before the
        // name for that, and `order` draws it last. The link is named Tasks, and the count, whose
        // own name says how many run, is its description, so a screen reader hears the link
        // first and the count after it. The name is the word the bar shows, and the tooltip the
        // page's full name.
        ?>
        <a href="<?= ViewEscape::escape(AppLink::url(AppDestination::Tasks)) ?>" class="topbar-tasks-btn<?= ($activeNav ?? '') === 'dashboard' ? ' is-active' : ''; ?>"
           data-tooltip="<?= ViewEscape::escape(AppDestination::Tasks->label()) ?>"
           aria-label="<?= ViewEscape::escape(AppDestination::Tasks->shortLabel()) ?>"
           aria-describedby="topbar-task-count">
            <i class="<?= ViewEscape::escape(AppDestination::Tasks->icon()->classes()) ?>" aria-hidden="true"></i>
            <?php
            // The indexed count, read here so the badge is in the first paint. Task lifecycle
            // events refresh the same partial, and progress ticks do not. It leaves out a run that
            // waits for its start time, and reads itself again when the first such run starts.
            $activeRuns = $__topbarCounts?->activeTasks();
            $activeTaskCount = $activeRuns->count ?? 0;
            $activeTaskNextStartMs = $activeRuns?->msUntilNextStart(time()) ?? 0;
            require __DIR__ . '/partials/topbar-task-count.php';
            ?>
            <span class="topbar-btn-label"><?= ViewEscape::escape(AppDestination::Tasks->shortLabel()) ?></span>
        </a>
        <a href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Index)) ?>"
           class="topbar-settings-btn<?= $__settingsActive ? ' is-active' : ''; ?>"
           data-tooltip="Settings">
            <i class="<?= Icon::Settings->classes() ?>" aria-hidden="true"></i>
            <span class="topbar-btn-label">Settings</span>
        </a>
        <?php
        // App-wide memory, not this process's. See App\Core\Diagnostics\AppMemorySnapshot.
        // The globals are injected by WebRuntimeBootstrapper::beginRequest(); the
        // fallbacks keep the layout renderable in isolation (e.g. the 404 path,
        // which renders before any per-request global is set).
        // cachedSnapshot() rather than snapshot(), because this runs before the page is
        // sent and taking a reading is not free everywhere. On Windows it spawns
        // PowerShell, measured at 1,450 ms of an otherwise 20 ms page inside the installed
        // app on 2026-09-20. This asks for the reading only if it is already in hand, and
        // partials/mem-summary.php fetches a fresh one once the page has painted.
        $__memSnapshot = (($appMemoryProbe ?? null) instanceof AppMemoryProbe
                && ($byteFormatter ?? null) instanceof ByteFormatter)
                ? $appMemoryProbe->cachedSnapshot()
                : null;
        $memSummary = $__memSnapshot !== null && ($byteFormatter ?? null) instanceof ByteFormatter
                ? $byteFormatter->formatCompact($__memSnapshot->totalBytes)
                : '—';
        // Collapsed tooltip: process count is the one thing a glance needs. The
        // metric label (PSS / RSS / PHP arena) is how the number was measured, not
        // what it is. That lives in the expanded panel under development_mode.
        $memTitle = $__memSnapshot !== null
                ? sprintf('Tabularr memory across %s', CountFormatter::withNoun($__memSnapshot->processCount(), 'process', 'processes'))
                : 'Tabularr memory';
        ?>
        <?php
        // Sign-out control. Only rendered when authentication is on, because with
        // method=none there is no session to end and the button would be a lie.
        // $authState is set per request by WebRuntimeBootstrapper::beginRequest().
        $__authState = is_array($authState ?? null) ? $authState : ['enabled' => false, 'username' => ''];
        $__authUsername = Cast::toString($__authState['username'] ?? '');
        // Restart and shutdown are only offered when something is watching that can carry
        // them out, because the app cannot stop itself. See
        // App\Core\Lifecycle\PowerIntentFile.
        $__supervised = LifecycleSupervision::isSupervised();
        // In the Desktop shape the same action is called "Quit", because that is what
        // stopping a program you opened is called, and "Shut down … it must be started
        // again" describes a server this user does not administer, which a
        // Desktop-shape install is not. The endpoint and the consequence are identical,
        // and only the words the user reads change.
        //
        // The wording follows the shape, not the window. This is rendered for a browser
        // tab pointed at a Desktop-shape install too, and "Quit" is still the right word
        // there, because what stops is the Server this user starts and quits, whichever
        // client asked.
        // $installShape is set per request by WebRuntimeBootstrapper::beginRequest().
        $__desktopShape = ($installShape ?? null) === InstallShape::Desktop;
        ?>
        <?php
        // One button opens the panel from a press anywhere on it, as the System Menu's does. The
        // panel is its sibling rather than its child, because a button cannot hold the panel's
        // own buttons. The hidden name keeps the button named when the bar is so short of room
        // that the figure leaves it.
        ?>
        <div class="mem-widget" id="mem-widget">
            <button type="button" class="mem-widget-toggle" id="mem-toggle" data-tooltip="Tabularr Memory" aria-expanded="false" aria-controls="mem-panel">
                <i class="fa-solid fa-microchip mem-widget-icon" aria-hidden="true"></i>
                <span class="sr-only">Tabularr Memory</span>
                <?php
                // Asked for only when the layout had no reading to render, so a host where one
                // is free (Linux, /proc) issues no request at all and a host where it is not
                // pays one probe per memo window however much the user navigates inside it.
                $memLazy = $__memSnapshot === null;
                require __DIR__ . '/partials/mem-summary.php';
                ?>
            </button>
            <div class="popover popover--end mem-widget-panel" id="mem-panel" hidden data-live-morph
                 hx-get="/partials/mem-widget-panel"
                 hx-target="this" hx-disinherit="hx-target" hx-trigger="refresh"
                 hx-swap="innerHTML"></div>
        </div>
        <?= HelpButton::topbar($__settingsActiveNav, $helpTopics ?? null) ?>
        <?php
        // System Menu.
        //
        // One icon-only menu holding sign-out and the power actions, rather than a
        // row of topbar buttons.
        //
        // Rendered whether or not authentication is on. The power half stands on its
        // own, and with auth off the menu has no identity section.
        ?>
        <div class="system-menu" id="system-menu">
            <button type="button" class="system-menu-toggle" id="system-menu-toggle"
                    aria-haspopup="menu" aria-expanded="false" aria-controls="system-menu-panel"
                    data-tooltip="System">
                <i class="fa-solid fa-power-off" aria-hidden="true"></i>
                <span class="sr-only">System Menu</span>
            </button>
            <div class="menu menu--end system-menu-panel" id="system-menu-panel" role="menu" hidden>
                <?php if (!empty($__authState['enabled'])): ?>
                    <?php if ($__authUsername !== ''): ?>
                        <div class="menu-note system-menu-header">
                            <span>Signed in as <b><?= ViewEscape::name($__authUsername); ?></b></span>
                        </div>
                        <div class="menu-sep" role="none"></div>
                    <?php endif; ?>
                    <?php /*
                         A real form, not a fetch: POST-only so no <img> in this host's shared
                         cookie jar can trigger it, and it still works with JS disabled.
                    */ ?>
                    <form class="system-menu-form" method="post" action="/logout" role="none">
                        <input type="hidden" name="_csrf"
                               value="<?= ViewEscape::escape($csrfToken); ?>">
                        <button type="submit" class="menu-item system-menu-item" role="menuitem">
                            <i class="fa-solid fa-right-from-bracket"></i>
                            <span>Sign Out</span>
                        </button>
                    </form>
                    <div class="menu-sep" role="none"></div>
                <?php endif; ?>
                <?php
                // Website and Send Feedback take target="_blank", so a browser opens a new tab and
                // the desktop window hands them to the user's own browser through its new-window
                // guard. Help is a page of the app.
                ?>
                <a class="menu-item system-menu-item" role="menuitem"
                   href="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)); ?>">
                    <?= Icon::Help->html(); ?>
                    <span><?= ViewEscape::escape(AppDestination::Help->label()); ?></span>
                </a>
                <a class="menu-item system-menu-item" role="menuitem"
                   href="<?= ViewEscape::escape(AppVersion::WEBSITE); ?>"
                   target="_blank" rel="noopener noreferrer">
                    <?= Icon::Website->html(); ?>
                    <span>Website</span>
                </a>
                <a class="menu-item system-menu-item" role="menuitem"
                   href="<?= ViewEscape::escape(FeedbackLink::ofThisInstall()->url()); ?>"
                   target="_blank" rel="noopener noreferrer">
                    <?= Icon::Feedback->html(); ?>
                    <span>Send Feedback</span>
                </a>
                <div class="menu-sep" role="none"></div>
                <?php if ($__supervised): ?>
                    <?php
                    // These repeat the token that <body> already publishes to every HTMX
                    // request. Kept explicit, because a power action is the worst place to
                    // lose the header, and HTMX merges an inherited hx-headers with a local
                    // one rather than choosing between them.
                    //
                    // CSRF rides in the header rather than hx-vals: CsrfService checks
                    // X-CSRF-Token first, and a header cannot be confused with a body
                    // parameter the endpoint also reads.
                    ?>
                    <button type="button" class="menu-item system-menu-item" role="menuitem"
                            data-power-action="restart"
                            hx-post="/ui/system/power/restart"
                            hx-swap="none"
                            hx-headers="<?= $__csrfHeaders ?>"
                            hx-confirm="Tabularr stops and starts again. Open pages reconnect when it is back."
                            data-confirm-title="Restart"
                            data-confirm-variant="warning"
                            data-confirm-ok="Restart"
                            data-confirm-detail="<?= ViewEscape::escape(RestartEffect::onTasks(HostPlatform::current())) ?>">
                        <i class="fa-solid fa-rotate-right"></i>
                        <span>Restart</span>
                    </button>
                    <?php
                    // Both variants post to /shutdown rather than /quit. The quit
                    // endpoint's running-task guard exists for the window-close reflex in
                    // TabularrShell.exe, and this is a danger menu item behind a confirm
                    // dialog, pressed by someone who came looking for it, so a second
                    // refusal in front of a deliberate press would be noise.
                    ?>
                    <button type="button" class="menu-item menu-item--danger system-menu-item" role="menuitem"
                            data-power-action="shutdown"
                            hx-post="/ui/system/power/shutdown"
                            hx-swap="none"
                            hx-headers="<?= $__csrfHeaders ?>"
                            hx-confirm="<?= $__desktopShape
                                    ? 'Tabularr stops serving until you open it again.'
                                    : 'Tabularr stops until it is started again on the computer it runs on.' ?>"
                            data-confirm-title="<?= $__desktopShape ? 'Quit' : 'Shut Down' ?>"
                            <?php
                            // Danger in the row and in the dialog, because red marks every
                            // destructive action, though starting Tabularr again undoes this one.
                            ?>
                            data-confirm-variant="danger"
                            data-confirm-ok="<?= $__desktopShape ? 'Quit' : 'Shut Down' ?>"
                            data-confirm-detail="<?= $__desktopShape
                                    ? ViewEscape::escape(QuitDetail::text(HostPlatform::current()))
                                    : 'Running tasks are interrupted, and nothing in the browser can bring Tabularr back.' ?>">
                        <i class="fa-solid fa-power-off"></i>
                        <span><?= $__desktopShape ? 'Quit' : 'Shut Down' ?></span>
                    </button>
                <?php else: ?>
                    <?php
                    // No supervisor: the intent file would be written and never read, so
                    // the items are inert rather than misleading. No hx-* attributes on
                    // this variant, because a disabled button that still carried them
                    // would fire the moment anything re-enabled it.
                    ?>
                    <div class="menu-note" role="none">
                        <?= Icon::StatusInfo->html(); ?>
                        <span>Tabularr cannot restart or shut down from here, because nothing would start it again. Stop it the way it was started.</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php require __DIR__ . '/partials/topbar-window-controls.php'; ?>
</header>
<?php
/*
 * The script that fits the top bar to its window, written right after the bar.
 *
 * It is an inline script in the app's chrome, as the Settings sidebar's is, and it earns the
 * exception the same way: a module is deferred and runs after the first paint, and this one has
 * to run before it, so the bar is drawn once at the step it keeps and never jumps. It carries the
 * page's nonce, which the Content Security Policy asks of an inline script.
 *
 * The bar gives way in steps, widest first, and keeps the first step that leaves the search box
 * at least 340 pixels, or 280 in the desktop app, whose window buttons and Back, Forward, and
 * Reload take room a browser does not spend. The bar's `data-fit-steps` lists the steps it took,
 * which layout.css reads, and each step keeps the steps before it:
 *
 * 1. `idle-folded`: the alerts where nothing waits fold into the three-dot More Pages button.
 * 2. `alert-icons`: the alerts where something waits drop their names and keep their counts.
 * 3. `mark-icons`: the Read only and Not encrypted marks drop their words.
 * 4. `alerts-folded`: every alert folds into the More Pages button, which shows their sum.
 * 5. `control-icons`: Tasks and Settings drop their names.
 * 6. `brand-mark`: the brand shows only its mark.
 * 7. `memory-icon`: the memory widget shows only its icon.
 * 8. `history-keys`: the desktop app's Back, Forward, and Reload leave the bar, as they do below
 *    960 pixels, because Alt+Left, Alt+Right, and F5 still do what they do. A browser has none.
 *
 * Tasks and Settings never fold, and Tasks shows its name as Settings does. The bar measures with
 * the Tasks count held in place while it is hidden, which layout.css draws unseen while the bar
 * carries `is-fitting`, so a task starting or ending never changes the step. Once it has its step, the script gives the More Pages button the
 * name and the tooltip the alerts render for that step, More Pages alone while only the idle
 * alerts fold, and with what waits once every alert folds, because only this script knows the step.
 *
 * It measures again when the bar's width changes, when anything in the bar is added, removed,
 * shown, hidden, retitled, or rewritten, which is how a count's change arrives, when the icon font
 * has loaded, and when the desktop app changes the classes on the page. Each of those is an event
 * the browser raises, so it polls nothing. A mutation observer runs before the next paint, so a
 * count that arrives is drawn at the step it needs, and a refresh that gives the More Pages button
 * its first name again is answered before it is seen.
 *
 * tests/js/topbar-fit.test.js runs this script.
 */
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" data-topbar-fit>
    (function () {
        var bar = document.querySelector("header.topbar");
        var shell = bar ? bar.querySelector(".top-search-shell") : null;
        if (!bar || !shell) {
            return;
        }
        var steps = ["idle-folded", "alert-icons", "mark-icons", "alerts-folded", "control-icons", "brand-mark", "memory-icon", "history-keys"];
        var root = document.documentElement;

        function room() {
            var style = window.getComputedStyle(shell);
            return shell.clientWidth - parseFloat(style.paddingLeft || "0") - parseFloat(style.paddingRight || "0");
        }

        function rename(button, attribute, value) {
            if (value !== null && button.getAttribute(attribute) !== value) {
                button.setAttribute(attribute, value);
            }
        }

        function fit() {
            var least = root.classList.contains("is-desktop-shell") ? 280 : 340;
            var taken = 0;
            // The Tasks count is measured as if it showed, so a task starting or ending keeps the step.
            bar.classList.add("is-fitting");
            bar.setAttribute("data-fit-steps", "");
            while (taken < steps.length && room() < least) {
                taken += 1;
                bar.setAttribute("data-fit-steps", steps.slice(0, taken).join(" "));
            }
            bar.classList.remove("is-fitting");
            var more = bar.querySelector(".topbar-more-btn");
            if (more) {
                var held = taken >= steps.indexOf("alerts-folded") + 1 ? "all" : "idle";
                rename(more, "data-tooltip", more.getAttribute("data-tooltip-" + held));
                rename(more, "aria-label", more.getAttribute("data-name-" + held));
            }
        }

        fit();

        if (typeof MutationObserver === "function") {
            var changes = new MutationObserver(function () {
                fit();
                changes.takeRecords();
            });
            changes.observe(bar, {subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ["hidden", "data-tooltip", "aria-label"]});
            changes.observe(root, {attributes: true, attributeFilter: ["class"]});
        }
        if (typeof ResizeObserver === "function") {
            new ResizeObserver(fit).observe(bar);
        }
        if (document.fonts && typeof document.fonts.addEventListener === "function") {
            document.fonts.addEventListener("loadingdone", fit);
        }
    })();
</script>
<div class="app-layout">
    <?php
    // Full-bleed pages (no sidebar): the Media Table, the task dashboard, Staged Files,
    // New Subtitles, and Setup. Metadata Matches has the settings pages' frame with its own list.
    $__fullBleedNav = in_array($activeNav ?? '', ['media-table', 'dashboard', 'staged', 'new-subtitles', 'setup'], true);
    ?>
    <?php if (!$__fullBleedNav): ?>
        <aside class="sidebar">
            <?php if ($__settingsActiveNav === 'help'): ?>
                <?= Cast::toString($helpMenuHtml ?? ''); ?>
            <?php elseif ($__settingsActiveNav === 'review-matches'): ?>
                <?= Cast::toString($matchesMenuHtml ?? ''); ?>
            <?php else: ?>
            <div class="sidebar-settings-header">
                <i class="<?= Icon::Settings->classes() ?>"></i>
                <span>Settings</span>
                <?php
                // The one global search trigger, at the end of the header of the navigation
                // it searches. Every settings page header carried its own before this, and
                // the popover it opens is rendered once, further down this same branch.
                include __DIR__ . '/partials/settings/search-box.php';
                ?>
            </div>
            <?php // The group page ids are computed above the topbar.?>
            <nav class="settings-nav" aria-label="Settings navigation"
                 data-nav-storage-key="<?= ViewEscape::escape(SettingsNavigation::STORAGE_KEY); ?>"
                 data-nav-place-key="<?= ViewEscape::escape(SettingsNavigation::PLACE_KEY); ?>">
                <?php // Setup leads the sidebar for good, and opens the setup on its Summary. It names the settings
                // page it is on, so Exit Setup returns to that page.
                $__setupFrom = array_values(array_filter(SettingsDestination::cases(), static fn(SettingsDestination $page): bool => $page->pageId() === $__settingsActiveNav))[0] ?? null; ?>
                <a aria-label="<?= ViewEscape::escape(AppDestination::Setup->label()) ?>" href="<?= ViewEscape::escape(SetupStep::Summary->url(false, $__setupFrom === null ? '' : AppLink::url($__setupFrom))) ?>"
                   class="nav-link" data-icon-name="<?= ViewEscape::escape(AppDestination::Setup->label()) ?>"><i class="<?= ViewEscape::escape(AppDestination::Setup->icon()->classes()) ?>" aria-hidden="true"></i><span><?= ViewEscape::escape(AppDestination::Setup->label()) ?></span></a>
                <?php foreach (SettingsSidebarGroup::cases() as $__group): ?>
                    <?php $__groupActive = in_array($__settingsActiveNav, $__settingsNavGroups[$__group->value], true); ?>
                    <details class="sidebar-nav-group"
                             data-settings-nav-group="<?= ViewEscape::escape($__group->value) ?>"<?= $__group->opensByDefault() || $__groupActive ? ' open' : ''; ?><?= $__group->opensByDefault() ? ' data-open-by-default' : ''; ?><?= $__groupActive ? ' data-active-group' : ''; ?>>
                        <summary class="sidebar-nav-group-summary"><i
                                    class="<?= ViewEscape::escape($__group->icon()->classes()) ?>"
                                    aria-hidden="true"></i><span><?= ViewEscape::escape($__group->label()) ?></span></summary>
                        <div class="sidebar-nav-group-links" role="group" aria-label="<?= ViewEscape::escape($__group->label()) ?>">
                            <?php foreach ($__group->pages() as $__destination): ?>
                                <?php if (!$__destination->showsInSidebar((bool) ($developmentMode ?? false))) {
                                    continue;
                                } ?>
                                <?= SettingsNavLink::html($__destination, $__settingsActiveNav) ?>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
                <?php // About stands alone after the groups.?>
                <div class="sidebar-nav-alone">
                    <?php foreach (SettingsDestination::pagesOutsideGroups() as $__destination): ?>
                        <?= SettingsNavLink::html($__destination, $__settingsActiveNav) ?>
                    <?php endforeach; ?>
                </div>
            </nav>
            <?php /*
                 An inline script in this app's chrome, and it earns the exception:
                 everything else the sidebar needs is an ES module, and an ES module is
                 deferred, so it runs after first paint. This restores the visitor's stored
                 disclosure state BEFORE the sidebar is painted, so a group the server
                 guessed wrong about is simply drawn correctly instead of being drawn open
                 and then snapped shut a frame later. That snap was visible on every
                 Settings navigation.

                 Below 960px the menu shows only icons, and every group is open there so that
                 every page is reachable.

                 It then puts the list back where the last page left it, which the module keeps
                 in sessionStorage as it leaves a page. When that page was left by choosing an
                 entry of the list, the entry of this page stands where it stood when it was
                 chosen, so the list does not move under the pointer even when the groups open
                 differently here. Otherwise the list keeps how far it was scrolled. Either way
                 the page you are on is brought into view when its entry is above or below it,
                 such as after a link from elsewhere.

                 It does nothing else: no binding, no writing, no remembering. The module
                 app/settings-navigation owns all of that, and re-applies the same
                 state harmlessly when it loads. The active group is never touched, so the
                 page you are on cannot be collapsed by stale storage.
            */ ?>
            <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
                (function () {
                    var nav = document.querySelector(".settings-nav[data-nav-storage-key]");
                    if (!nav) {
                        return;
                    }
                    var groups = nav.querySelectorAll("details[data-settings-nav-group]");
                    if (window.matchMedia("(width < 960px)").matches) {
                        groups.forEach(function (group) {
                            group.open = true;
                        });
                    } else {
                        try {
                            var open = JSON.parse(localStorage.getItem(nav.dataset.navStorageKey));
                            if (Array.isArray(open)) {
                                groups.forEach(function (group) {
                                    if (!group.hasAttribute("data-active-group")) {
                                        group.open = open.indexOf(group.dataset.settingsNavGroup) !== -1;
                                    }
                                });
                            }
                        } catch (e) {
                            // A blocked or full storage area leaves the nav as the server rendered it.
                        }
                    }
                    var sidebar = nav.closest(".sidebar");
                    var active = nav.querySelector(".nav-link.is-active");
                    if (!sidebar) {
                        return;
                    }
                    try {
                        var place = JSON.parse(sessionStorage.getItem(nav.dataset.navPlaceKey));
                        if (place && typeof place.scroll === "number") {
                            if (active && typeof place.top === "number" && place.href === active.getAttribute("href")) {
                                sidebar.scrollTop += active.getBoundingClientRect().top - sidebar.getBoundingClientRect().top - place.top;
                            } else {
                                sidebar.scrollTop = place.scroll;
                            }
                        }
                    } catch (e) {
                        // A blocked storage area or a place it cannot read leaves the list at its top.
                    }
                    if (active) {
                        var box = sidebar.getBoundingClientRect();
                        var entry = active.getBoundingClientRect();
                        var below = entry.bottom + 40 - box.bottom;
                        if (below > 0) {
                            sidebar.scrollTop += below;
                        } else if (entry.top < box.top) {
                            sidebar.scrollTop -= box.top - entry.top + 8;
                        }
                    }
                })();
            </script>
            <?php endif; ?>
            <div class="sidebar-foot">
                <div id="sidebar-scan-activity"
                     hx-get="/partials/scan-activity"
                     hx-target="this" hx-disinherit="hx-target" hx-trigger="load, refresh"
                     hx-swap="outerHTML"
                     data-live-morph
                     style="display:none"></div>
                <?php
                // The version as plain text, and, when the last check found one, a dot saying a
                // newer release exists. It sits on the version because that is where someone goes
                // to ask "what am I running?". A dot alone tells nobody what it means, and pages
                // without this sidebar show none, so the top bar's health badge also carries a
                // dismissable reminder that names the new version, which
                // App\Updates\UpdateAvailableHealthCheck gives.
                //
                // $updateAvailable is a template global set per request by
                // WebRuntimeBootstrapper from persisted state, and it never touches the network.
                ?>
                <?php
                // The dot itself is aria-hidden and the whole message lives in aria-label:
                // a decorative span has nothing to announce, and this repo has no
                // visually-hidden helper class to invent one for.
                $__updateAvailable = (bool) ($updateAvailable ?? false);
                $__versionLabel = $__updateAvailable
                        ? 'Tabularr version ' . AppVersion::display() . '. A newer version is available in ' . SettingsPath::Status->value . '.'
                        : 'Tabularr version ' . AppVersion::display();
                ?>
                <?php
                // The visual suite paints this one in transparent ink. The version's fourth segment
                // is the repository's commit count (docs/VERSIONING.md), so the string here changes
                // with every commit, and this link is in the sidebar of every page the suite
                // photographs. Left visible it would put the commit count into all 116 baselines and
                // turn the next commit into 116 failures.
                //
                // The bare marker, not the clipped "text" one, because this is a flex child pinned
                // with margin-top:auto in a column whose width it does not set, so hiding it moves
                // nothing, while the clipped form would have to override its display and width.
                ?>
                <div class="sidebar-version<?= $__updateAvailable ? ' sidebar-version--update' : ''; ?>"
                     data-visual-nondeterministic
                     role="note"
                     aria-label="<?= ViewEscape::escape($__versionLabel); ?>"
                     data-tooltip="<?= ViewEscape::escape($__versionLabel) ?>"><?= ViewEscape::escape(AppVersion::display()); ?><?php if ($__updateAvailable): ?>
                        <?= StateDot::html(StateDotTone::Accent, extra: 'sidebar-version-dot') ?><?php endif; ?></div>
            </div>
        </aside>
        <?php
        // The global settings search popover, one per document and outside every settings
        // form, because its field would otherwise post with the next save and Enter would
        // submit the page. Each settings page header renders the box that opens it.
        ?>
        <?php if ($__settingsActiveNav !== 'help' && $__settingsActiveNav !== 'review-matches'): ?>
            <?php include __DIR__ . '/partials/settings/search-popover.php'; ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php
    $__contentClass = 'content';
    if (($activeNav ?? '') === 'media-table') {
        $__contentClass .= ' page-media-table';
    }
    if (($activeNav ?? '') === 'dashboard') {
        $__contentClass .= ' page-task-dashboard';
    }
    if (($activeNav ?? '') === 'staged') {
        $__contentClass .= ' page-staged-files';
    }
    if ($__settingsActive || $__settingsActiveNav === 'help' || $__settingsActiveNav === 'review-matches') {
        $__contentClass .= ' page-canvas';
    }
    ?>
    <main class="<?= $__contentClass ?>"><?= Cast::toString($contentHtml ?? ''); ?></main>
</div>
<?php /* Modal anchor – task logs and other HTMX-triggered modals render here */ ?>
<div id="task-log-modal-anchor"></div>
<?php /* A modal opened from the task monitor, such as a file's log, stacks here above it */ ?>
<?php include __DIR__ . '/partials/task-monitor-stack-anchor.php'; ?>
<?php /* ctx-dialog anchor – rename / move / copy overlays rendered by HTMX */ ?>
<div id="ctx-dialog-anchor"></div>
<?php /* The Watch History dialogs, which Settings → Backups opens and Edit Options on a dry run of Restore Watch History opens on any page */ ?>
<?php include __DIR__ . '/partials/settings/backups/watch-history-modals.php'; ?>
<?php include __DIR__ . '/partials/shortcut-help-modal.php'; ?>
<?php include __DIR__ . '/partials/help/panel-frame.php'; ?>
<?php
// The video-player runtime is not loaded here. app/player-runtime fetches it on
// first open, for a player only the video preview modal can show. This list is
// only the URLs. Versioning stays server-owned, because only PHP reads the files a
// stamp is a hash of, and only a ?v= stamp earns the immutable year the Caddyfile grants.
// libbitsub and libpgs-js are optional.
//
// Shaka Player 5.1.12 is vendored under web/assets/shaka/ rather than fetched from
// cdn.jsdelivr.net. The CDN spelling put a whole third-party origin in `script-src`,
// which is a grant to every package jsdelivr serves and undoes the nonce for anyone
// who can inject one tag, and it left an install with no outbound network unable to
// play a video at all. PlayerVendoringTest holds the player to its upstream bytes and the
// corrections tools/shaka.json lists.
$webRoot = $assetStamp->webRoot;
clearstatcache(true);
$playerScriptUrl = static function (string $file) use ($webRoot, $assetStamp): ?string {
    $path = $webRoot . '/assets/js/' . $file;

    return is_file($path) ? $assetStamp->url('/assets/js/' . $file) : null;
};
$playerAssetUrl = static function (string $file) use ($webRoot, $assetStamp): ?string {
    $path = $webRoot . '/assets/' . $file;

    return is_file($path) ? $assetStamp->url('/assets/' . $file) : null;
};
$playerAssets = [
        'styles' => array_values(array_filter([$playerAssetUrl('shaka/controls.min.css')])),
        'scripts' => array_values(array_filter([
                $playerAssetUrl('shaka/shaka-player.ui.min.js'),
                $playerScriptUrl('jassub.js'),
                $playerScriptUrl('libbitsub.js'),
                $playerScriptUrl('libpgs-js.js'),
                $playerScriptUrl('bitmap-subtitle-adapter.js'),
        ])),
        // What JASSUB loads once it draws. Each carries a stamp as well, so a page never pairs a
        // script of one JASSUB with a module the browser kept from another.
        'jassub' => array_filter([
                'workerUrl' => $playerScriptUrl('jassub-worker-bundle.js'),
                'wasmUrl' => $playerScriptUrl('jassub-worker.wasm'),
                'wasmWorkerUrl' => $playerScriptUrl('jassub-worker.js'),
                'modernWasmUrl' => $playerScriptUrl('jassub-worker-modern.wasm'),
                'modernWasmWorkerUrl' => $playerScriptUrl('jassub-worker-modern.js'),
                'fontUrl' => $playerScriptUrl('jassub-default.woff2'),
        ]),
];
?>
<?php
$mods = ['count-formatter', 'list-words', 'option-reason', 'byte-formatter', 'import-limit', 'shared', 'core', 'icons', 'client-paths', 'state', 'selection-model', 'selection-summary', 'selection-count-text', 'dom', 'dom-morph', 'focus-place', 'live-morph', 'region-refresh', 'control-registry', 'library-view', 'title-place', 'mercure-stream', 'mercure-worker', 'mercure', 'bootstrap', 'library-scope', 'presets', 'preset-lists', 'preset-list-sync', 'preset-hide', 'preset-check', 'preset-collection', 'preset-review', 'preset-share', 'preset-source', 'preset-description', 'preset-merge', 'preset-merge-rules', 'template-add', 'template-preview', 'scroll-edges', 'online-preset-link', 'online-presets', 'preset-browser-list', 'preset-browser-cards', 'preset-browser-details', 'preset-browser', 'tried-again',
        'settings-watch-history', 'settings-plex-provider', 'settings-task-option-values',
        'set-episode-order',
        'recheck-button', 'actions', 'builder-actions', 'builder-keys', 'task-monitor-actions',
        'column-room', 'table-layout', 'column-draft', 'header-columns', 'task-monitor', 'task-stage-monitor', 'task-picker', 'task-dashboard-choices', 'task-picker-fields', 'task-options-editor', 'task-field-defaults', 'task-run-summary', 'task-preset-name-dialog', 'join-names', 'task-preset-dialog', 'task-preset-menu', 'task-picker-outside', 'task-picker-pin-order', 'task-picker-view', 'drop-line', 'task-pins', 'restore-job', 'history-modal', 'tooltip-edge', 'tooltip-lines', 'value-title', 'pcre-pattern', 'rename-rules', 'rename-edits', 'rename-edit-recorder', 'filename-template', 'filename-template-input', 'filename-token-builder', 'bulk-rename-selection-preview', 'bulk-rename-editor', 'bulk-rename', 'context-menus', 'convert-to-mkv', 'dialog-commit', 'release-info', 'ctx-busy', 'title-template', 'title-template-input', 'track-editor-batch', 'track-editor-model', 'track-editor-view', 'track-editor-selection', 'track-editor-selected', 'track-editor-selector', 'track-editor-state', 'track-editor-drafts', 'track-editor-issues', 'track-editor-modified', 'track-editor-ordering', 'track-editor-rows', 'language-field', 'track-editor-filter', 'track-editor-fast-read', 'track-editor-history', 'track-editor-title-format', 'track-editor-title-panel', 'track-editor-presets', 'track-editor', 'track-editor-actions', 'track-editor-actions-title', 'track-editor-actions-flags', 'track-editor-actions-move', 'track-editor-row-menu', 'row-menus', 'row-menu-lists', 'track-editor-reload', 'narrow-window', 'global-events', 'path-nav', 'jump-list', 'path-lists', 'destination-field', 'share-note', 'media-table-scan', 'grid-geometry', 'grid-shapes', 'grid-cells', 'grid-blocks', 'grid-store', 'grid-probe', 'grid-rowmap', 'grid-folders', 'grid-tree', 'media-grid', 'grid-selection', 'grid-keys', 'grid-mirror', 'grid-tooltips', 'grid-row-element', 'grid-pending', 'grid-removal', 'poster-queue', 'picture-retry', 'picture-failure', 'title-lanes', 'posters-grid', 'table-sort', 'posters-view', 'folder-sort', 'folder-values', 'disk-check', 'copy-rows',
        'row-focus', 'table-narrowing', 'folder-coverage', 'row-selection', 'folder-task-totals', 'row-status', 'row-mutation', 'table-footer-count', 'filters', 'temp-filter', 'filter-chips', 'panel-layout', 'task-activity-refresh', 'top-search', 'tag-chip', 'combobox', 'date-field', 'color-picker', 'css-named-colors', 'field-population', 'episode-ordinal', 'task-result-conditions', 'builder-catalogs', 'source-options', 'service-icons', 'logo', 'service-icon-catalog', 'path-media-servers', 'illustrations', 'confirm', 'htmx-origin', 'htmx-json-body', 'fresh-requests', 'page-sent-requests', 'modal-focus', 'escape-layers', 'shortcuts', 'table-keys', 'outside-click', 'menu-controller', 'submenus', 'htmx-confirm', 'after-options', 'library-access', 'theme-switch', 'clipboard', 'folder-picker', 'column-builder',
        'detail-panel', 'episode-compare', 'tree-view', 'options-menu', 'table-options', 'filter-options', 'player-runtime', 'player-volume', 'subtitle-fonts', 'player-seek-note', 'player-mount', 'playback-consent', 'graphics-acceleration', 'audio-player', 'audio-conversion', 'track-label', 'preview-modals', 'subtitle-cue-table', 'subtitle-audio', 'subtitle-preview', 'condition-catalog', 'date-value-popover', 'condition-values', 'condition-rows', 'value-catalogs', 'token-field-menu', 'token-field-order', 'token-field-selection', 'token-field', 'builder-rows', 'builder-columns', 'column-picker', 'resting-combobox', 'filter-builder', 'automatic-icons', 'style-columns', 'style-when', 'style-display', 'style-display-picker', 'style-builder', 'title-tag-rule-conditions', 'tag-chip', 'tag-set-arrival', 'tag-token-picker', 'title-tag-app-sections',
        'settings-scanning', 'metadata-choices', 'metadata-matches',
        'task-chip-fit', 'widgets', 'menu-button', 'system-menu', 'topbar-pages', 'modal-chrome', 'modal-art', 'toggle-switch', 'search-field', 'empty-state', 'hidden-line', 'spinner', 'badge', 'progress', 'data-table', 'inline-status', 'callout', 'help-tips', 'no-break-text', 'modal-resize', 'modal-hold', 'page-restore', 'popover-anchor', 'builder-modes', 'builder-io', 'template-list', 'templates', 'template-import', 'removes-tracks', 'track-preset-tokens', 'track-preset-rank', 'track-preset-template', 'track-preset-templates', 'track-preset-builder',
        'csrf', 'csrf-recovery', 'json-request', 'json-payload', 'dialog-removal', 'selection-paths', 'desktop-shell', 'desktop-history', 'desktop-window', 'desktop-drag', 'desktop-events', 'desktop-open', 'desktop-settings', 'desktop-server', 'opening-rules', 'drop-import', 'file-upload', 'desktop-notify', 'file-clipboard', 'tab-clipboard', 'key-caps', 'shortcut-help', 'help-topics', 'help-body', 'help-panel', 'row-menu-keys', 'control-affix', 'settings-defaults', 'settings-advanced', 'settings-rail', 'settings-navigation', 'icon-names', 'settings-moves', 'settings-developer', 'settings-form', 'settings-header-lines', 'settings-page-catalog', 'settings-suggestion', 'settings-extension-groups', 'default-apps', 'opening-rule-dialog', 'your-apps', 'settings-directory-picker', 'settings-editor-core', 'kind-picker', 'fill-guard', 'connection-autofill', 'queued-read', 'settings-connections', 'settings-metadata-priority', 'settings-libraries', 'settings-media-location', 'settings-version-tag', 'confirm-lines', 'settings-database', 'settings-bundle', 'settings-api-tokens', 'settings-security', 'settings-schedules', 'settings-task-presets', 'settings-script-tasks', 'settings-triggers', 'trigger-wizard', 'settings-notifications', 'notification-target-dialog', 'settings-title-tags-dialogs', 'settings-title-tags-confirms', 'settings-title-tags-definitions', 'settings-title-tags-tag-menu', 'settings-title-tags-transfer', 'settings-title-tags-sets', 'settings-title-tags-page', 'settings-title-tags-selection', 'settings-title-tags-sync', 'title-tag-editor', 'title-tag-modal', 'settings-logs', 'log-tail', 'log-lines', 'log-pane', 'task-log', 'settings-trash', 'settings-storage', 'settings-health', 'events-page', 'settings-automatic', 'title-edit-modal', 'title-tag-panel', 'trash-dialog', 'title-tag-fit', 'media-panel-sheet', 'strip-fold', 'peek-intent', 'library-band', 'growth-chart', 'stacked-modal', 'selection-band', 'settings-path-translation', 'settings-tools', 'settings-update', 'page-init', 'utf-symbols', 'font-awesome-solid-catalog', 'font-awesome-icons', 'icon-picker-iconify', 'icon-picker-validation', 'icon-picker', 'debug', 'toast', 'tooltip', 'option-lines', 'task-dashboard-bulk', 'staged-files', 'timeline-preview', 'timeline-adjust', 'choose-items', 'subtitle-arrival-toast', 'subtitle-request-toast', 'received-subtitles', 'subtitle-filters', 'subtitle-tree', 'new-subtitle-walk', 'subtitle-step-table', 'subtitle-ass-file', 'subtitle-step-player', 'diff-view', 'subtitle-diff', 'subtitle-step-options', 'subtitle-step-layout', 'subtitle-step-lost', 'subtitle-step-sync', 'subtitle-step-speech', 'subtitle-step-convert', 'subtitle-step-cover', 'subtitle-step-follow', 'subtitle-step-cue-list', 'subtitle-step-rows', 'subtitle-step-waveform', 'subtitle-cue-text', 'subtitle-word-places', 'subtitle-step-edit', 'subtitle-cue-images', 'subtitle-step-spelling', 'subtitle-manager', 'title-folder-choices', 'provider-match-credits', 'review-matches-details', 'review-matches-refill', 'pinned-focus', 'review-matches-search', 'review-matches-seasons', 'new-subtitles', 'settings-search', 'settings-keyboard', 'setup', 'setup-connections', 'setup-events', 'setup-libraries', 'open-on-arrival', 'setup-automation', 'main'];
$importMap = ['imports' => []];
foreach ($mods as $m) {
    $importMap['imports']["app/$m"] = $assetStamp->url("/assets/js/app/$m.js");
}
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>"
        type="importmap"><?= ViewEscape::jsonElement($importMap) ?></script>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>"
        type="application/json" id="task-keys"><?= ViewEscape::jsonElement($taskKeyRoles instanceof TaskKeyRoles ? $taskKeyRoles->map() : []) ?></script>
<script type="module"
        src="<?= ViewEscape::escape($assetStamp->url('/assets/js/app/main.js')); ?>"></script>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    window.mediaUiBootstrap = window.mediaUiBootstrap || {};
    window.mediaUiBootstrap.settingsMoves = <?= ViewEscape::jsonScript(SettingsMoves::map()); ?>;
    window.mediaUiBootstrap.settingsPageIds = <?= ViewEscape::jsonScript(SettingsDestination::pageIds()); ?>;
    window.mediaUiBootstrap.csrfToken = <?= ViewEscape::jsonScript($csrfToken); ?>;
    window.mediaUiBootstrap.mercureUrl = <?= ViewEscape::jsonScript(Cast::toString($mercureUrl ?? '')); ?>;
    window.mediaUiBootstrap.theme = <?= ViewEscape::jsonScript(Cast::toString($theme ?? 'dark')); ?>;
    window.mediaUiBootstrap.showFilterChipsInPathBar = <?= ViewEscape::jsonScript((bool) ($showFilterChipsInPathBar ?? true)); ?>;
    window.mediaUiBootstrap.jumpKeepsFilterPreset = <?= ViewEscape::jsonScript((bool) ($jumpKeepsFilterPreset ?? true)); ?>;
    window.mediaUiBootstrap.jumpKeepsSearch = <?= ViewEscape::jsonScript((bool) ($jumpKeepsSearch ?? false)); ?>;
    window.mediaUiBootstrap.jumpKeepsTempFilter = <?= ViewEscape::jsonScript((bool) ($jumpKeepsTempFilter ?? false)); ?>;
    window.mediaUiBootstrap.titleKeepsFilterPreset = <?= ViewEscape::jsonScript((bool) ($titleKeepsFilterPreset ?? false)); ?>;
    window.mediaUiBootstrap.titleKeepsTempFilter = <?= ViewEscape::jsonScript((bool) ($titleKeepsTempFilter ?? false)); ?>;
    window.mediaUiBootstrap.tagsAllLibraries = <?= ViewEscape::jsonScript((bool) ($tagsAllLibraries ?? true)); ?>;
    window.mediaUiBootstrap.illustrations = <?= ViewEscape::jsonScript(($showIllustrations ?? true) ? $assetStamp->urlPools(SettingsRegistry::illustrationUrls()) : new stdClass()); ?>;
    window.mediaUiBootstrap.mediaServers = <?= ViewEscape::jsonScript(MediaServerTypes::forBrowser()); ?>;
    window.mediaUiBootstrap.previewFormats = <?= ViewEscape::jsonScript(PreviewableMedia::forBrowser()); ?>;
    window.mediaUiBootstrap.editedByFfmpeg = <?= ViewEscape::jsonScript(VideoContainers::editedByFfmpeg()); ?>;
    window.mediaUiBootstrap.movTrackLimits = <?= ViewEscape::jsonScript(MovTrackLimits::forBrowser()); ?>;
    window.mediaUiBootstrap.metadataProviders = <?= ViewEscape::jsonScript(MetadataProviderTypes::forBrowser()); ?>;
    window.mediaUiBootstrap.keyboardShortcuts = <?= ViewEscape::jsonScript(($keyboardShortcutBindings ?? null) instanceof KeyboardShortcutBindings ? $keyboardShortcutBindings->effective() : KeyboardShortcutBindings::defaults()); ?>;
    window.mediaUiBootstrap.presetMenuDescriptions = <?= ViewEscape::jsonScript(Cast::toString($presetMenuDescriptions ?? 'automatic')); ?>;
    window.mediaUiBootstrap.helpTopics = <?= ViewEscape::jsonScript(($helpTopics ?? null) instanceof HelpTopics ? $helpTopics->all() : []); ?>;
    <?php
    $runOptionDestinations = [
        'defaults' => [SettingsDestination::Tasks, 'run-options', 'tasks.defaults'],
        'check_file_use' => [SettingsDestination::Tasks, 'file-use-checks', ''],
        'include_extensions' => [SettingsDestination::Scanning, 'extension-groups', ''],
        'exclude_extensions' => [SettingsDestination::Scanning, 'extension-groups', ''],
        'update_version_tag' => [SettingsDestination::FileNaming, 'version-tag', ''],
        'ask_connections_to_rescan' => [SettingsDestination::Connections, '', ''],
    ];
    $runOptionReferences = [];
    foreach ($runOptionDestinations as $key => [$destination, $section, $setting]) {
        $runOptionReferences[$key] = ['text' => AppLink::text($destination), 'html' => AppLink::html($destination, setting: $setting, section: $section)];
    }
    ?>
    window.mediaUiBootstrap.runOptionReferences = <?= ViewEscape::jsonScript($runOptionReferences) ?>;
    <?php
    // A setting a task option's description or warning names by its own name, which the
    // option draws bold and linked to the setting, as a setting reference is drawn elsewhere.
    $settingNameReferences = [
        'Skip Hidden Paths' => AppLink::html(SettingsDestination::Scanning, section: 'indexing', label: 'Skip Hidden Paths'),
    ];
    ?>
    window.mediaUiBootstrap.settingNameReferences = <?= ViewEscape::jsonScript($settingNameReferences) ?>;
    window.mediaUiBootstrap.setupWelcomeUrl = <?= ViewEscape::jsonScript(SetupStep::Welcome->url(firstRun: true)) ?>;
    window.mediaUiBootstrap.librarySettingsUrl = <?= ViewEscape::jsonScript(AppLink::url(SettingsDestination::Libraries)) ?>;
    window.mediaUiBootstrap.connectionsSettingsUrl = <?= ViewEscape::jsonScript(AppLink::url(SettingsDestination::Connections)) ?>;
    window.mediaUiBootstrap.dashboardUrl = <?= ViewEscape::jsonScript(AppLink::url(AppDestination::Tasks)) ?>;
    window.mediaUiBootstrap.playerAssets = <?= ViewEscape::jsonScript($playerAssets); ?>;
    window.mediaUiBootstrap.player = <?= ViewEscape::jsonScript(is_array($playerPreferences ?? null) ? $playerPreferences : ['videoTranscode' => 'ask', 'defaultVolume' => 0.5, 'transcodeResolution' => 'source', 'bitmapSubtitleMode' => 'js']); ?>;
    window.mediaUiBootstrap.mercure = {
        events: {
            TASK_PROGRESS: <?= ViewEscape::jsonScript(MercureEvents::TASK_PROGRESS) ?>,
            TASK_JOBS_MUTATED: <?= ViewEscape::jsonScript(MercureEvents::TASK_JOBS_MUTATED) ?>,
            TASK_WORKER: <?= ViewEscape::jsonScript(MercureEvents::TASK_WORKER) ?>,
            TASK_FILE_UPDATED: <?= ViewEscape::jsonScript(MercureEvents::TASK_FILE_UPDATED) ?>,
            TASK_UNIT_UPDATED: <?= ViewEscape::jsonScript(MercureEvents::TASK_UNIT_UPDATED) ?>,
            TASK_FILES_DISCOVERED: <?= ViewEscape::jsonScript(MercureEvents::TASK_FILES_DISCOVERED) ?>,
            FILE_SCANNING: <?= ViewEscape::jsonScript(MercureEvents::FILE_SCANNING) ?>,
            ROW_MUTATION: <?= ViewEscape::jsonScript(MercureEvents::ROW_MUTATION) ?>,
            FILE_STATUS: <?= ViewEscape::jsonScript(MercureEvents::FILE_STATUS) ?>,
            MEM_SUMMARY: <?= ViewEscape::jsonScript(MercureEvents::MEM_SUMMARY) ?>,
            LIBRARY_STATS_READY: <?= ViewEscape::jsonScript(MercureEvents::LIBRARY_STATS_READY) ?>,
            TITLE_TAGS_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::TITLE_TAGS_CHANGED) ?>,
            STAGED_OUTPUTS_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::STAGED_OUTPUTS_CHANGED) ?>,
            SUBTITLE_ARRIVED: <?= ViewEscape::jsonScript(MercureEvents::SUBTITLE_ARRIVED) ?>,
            SUBTITLE_REQUEST_FAILED: <?= ViewEscape::jsonScript(MercureEvents::SUBTITLE_REQUEST_FAILED) ?>,
            SUBTITLE_REQUESTS_ENDED: <?= ViewEscape::jsonScript(MercureEvents::SUBTITLE_REQUESTS_ENDED) ?>,
            NEW_SUBTITLES_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::NEW_SUBTITLES_CHANGED) ?>,
            SUBTITLE_DOWNLOADS_READ: <?= ViewEscape::jsonScript(MercureEvents::SUBTITLE_DOWNLOADS_READ) ?>,
            NEW_SUBTITLES_READ: <?= ViewEscape::jsonScript(MercureEvents::NEW_SUBTITLES_READ) ?>,
            TOPBAR_PAGES_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::TOPBAR_PAGES_CHANGED) ?>,
            CONNECTIONS_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::CONNECTIONS_CHANGED) ?>,
            HEALTH_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::HEALTH_CHANGED) ?>,
            PROVIDER_MATCHES_CHANGED: <?= ViewEscape::jsonScript(MercureEvents::PROVIDER_MATCHES_CHANGED) ?>,
            EVENTS_FLUSHED: <?= ViewEscape::jsonScript(MercureEvents::EVENTS_FLUSHED) ?>,
            SCRIPT_TASKS_UPDATED: <?= ViewEscape::jsonScript(MercureEvents::SCRIPT_TASKS_UPDATED) ?>,
            SETUP_WEBHOOKS_UPDATED: <?= ViewEscape::jsonScript(MercureEvents::SETUP_WEBHOOKS_UPDATED) ?>,
            EMBEDDED_TEXT_EXTRACTED: <?= ViewEscape::jsonScript(MercureEvents::EMBEDDED_TEXT_EXTRACTED) ?>,
            SPEECH_CHECKED: <?= ViewEscape::jsonScript(MercureEvents::SPEECH_CHECKED) ?>,
            SPEECH_READ_PROGRESS: <?= ViewEscape::jsonScript(MercureEvents::SPEECH_READ_PROGRESS) ?>,
            WAVEFORM_READ_PROGRESS: <?= ViewEscape::jsonScript(MercureEvents::WAVEFORM_READ_PROGRESS) ?>,
            WAVEFORM_READ_ENDED: <?= ViewEscape::jsonScript(MercureEvents::WAVEFORM_READ_ENDED) ?>,
            MEDIAINFO_READ: <?= ViewEscape::jsonScript(MercureEvents::MEDIAINFO_READ) ?>,
            NOTIFICATION_DELIVERED: <?= ViewEscape::jsonScript(MercureEvents::NOTIFICATION_DELIVERED) ?>,
        },
        topics: {
            TASKS: <?= ViewEscape::jsonScript(MercureTopics::tasks()) ?>,
            MEM: <?= ViewEscape::jsonScript(MercureTopics::mem()) ?>,
            EVENTS: <?= ViewEscape::jsonScript(MercureTopics::events()) ?>,
            LIBRARY_STATS: <?= ViewEscape::jsonScript(MercureTopics::libraryStats()) ?>,
            TITLE_TAGS: <?= ViewEscape::jsonScript(MercureTopics::titleTags()) ?>,
        },
        <?php
        /**
         * The script app/mercure-stream hands to `new SharedWorker`, which is where the
         * browser's one Mercure socket lives. Nothing imports it, and it sits in `$mods`
         * only to take the same `?v=<hash>` stamp every other asset URL carries. That
         * stamp is what lets the Caddyfile promise the file an immutable year, because a
         * changed worker is then a changed URL. A worker fetched from an unstamped URL
         * would be served from cache after an upgrade, and the tabs would keep talking to
         * the previous version's protocol.
         */
        ?>
        workerUrl: <?= ViewEscape::jsonScript($importMap['imports']['app/mercure-worker'] ?? '') ?>,
        <?php
        /**
         * Where and how often the worker renews the hub cookie. The token lasts an hour and
         * the hub ends a subscription when it expires, so an open page renews it while the
         * sign-in lasts, and a browser no longer signed in stops within the hour.
         */
        ?>
        renewUrl: <?= ViewEscape::jsonScript(MercureHubIdentity::RENEW_PATH) ?>,
        renewSeconds: <?= ViewEscape::jsonScript(SettingsRegistry::MERCURE_SUBSCRIBER_RENEW_SECONDS) ?>,
    };
</script>
</body>
</html>
