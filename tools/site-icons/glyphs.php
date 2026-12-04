<?php

declare(strict_types=1);

/**
 * Prints the Font Awesome glyphs a website page can show, one per line, for `build.py`.
 *
 *     php tools/site-icons/glyphs.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\View\SiteIcons;

/**
 * The glyphs `SiteIcons::glyphs()` lists for the site's content and names file.
 *
 * @return list<string>
 */
function site_icon_glyphs(string $siteRoot): array
{
    $groups = (new ContentScanner($siteRoot . '/content'))->scan()['groups'];
    $icons  = array_values(array_filter(array_column($groups, 'icon'), static fn(string $icon): bool => $icon !== ''));

    return SiteIcons::glyphs(AppNames::fromFile($siteRoot . '/' . AppNames::FILE), $icons);
}

$invokedAs = $_SERVER['argv'] ?? [];
if (PHP_SAPI === 'cli' && is_array($invokedAs) && is_string($invokedAs[0] ?? null) && realpath($invokedAs[0]) === realpath(__FILE__)) {
    fwrite(STDOUT, implode("\n", site_icon_glyphs(dirname(__DIR__, 2) . '/site')) . "\n");
}
