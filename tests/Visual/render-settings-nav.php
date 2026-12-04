<?php

declare(strict_types=1);

/**
 * Prints the settings sidebar as the browser receives it, for tests/Visual/settings-pages.js.
 *
 * The layout's `<nav class="settings-nav">` block runs with the layout's own `use` imports,
 * so each link's URL and label come from AppLink and SettingsDestination rather than from a
 * parser that restates them. `$developmentMode` is on, so the Developer link is listed. The
 * script exits 1 with a reason on stderr when the block cannot be found.
 */

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$layoutFile = dirname(__DIR__, 2) . '/src/Web/Views/layout.php';
$layout = file_get_contents($layoutFile);
if ($layout === false) {
    fwrite(STDERR, "Could not read {$layoutFile}.\n");
    exit(1);
}

$start = strpos($layout, '<nav class="settings-nav"');
$end = $start === false ? false : strpos($layout, '</nav>', $start);
if ($start === false || $end === false) {
    fwrite(STDERR, "Could not find <nav class=\"settings-nav\"> in {$layoutFile}.\n");
    exit(1);
}

$imports = preg_match_all('/^use\s+[^;]+;/m', substr($layout, 0, $start), $matches) > 0
    ? implode("\n", $matches[0])
    : '';
$nav = substr($layout, $start, $end + strlen('</nav>') - $start);

$renderNav = static function (string $imports, string $nav): void {
    $developmentMode = true;
    $__settingsActiveNav = '';
    $__settingsNavGroups = [];
    foreach (\App\Web\Config\SettingsSidebarGroup::cases() as $group) {
        $__settingsNavGroups[$group->value] = array_map(
            static fn(\App\Web\Config\SettingsDestination $page): string => $page->pageId(),
            $group->pages(),
        );
    }

    eval($imports . "\n?>" . $nav);
};

$renderNav($imports, $nav);
