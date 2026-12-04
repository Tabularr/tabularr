<?php

declare(strict_types=1);

/**
 * Serves a built tree on this machine, as `.htaccess` does on the host.
 *
 *   php presets/bin/build.php --preview --out=presets/build/preview
 *   php -S 127.0.0.1:8862 presets/bin/dev-router.php
 *
 * `PRESET_TREE` names another tree. Run tabularr.com beside it on port 8861, and the links between
 * the two stay on this machine.
 */

use Site\Http\StaticFiles;

$tree = getenv('PRESET_TREE');
$tree = is_string($tree) && $tree !== '' ? rtrim($tree, '/\\') : dirname(__DIR__) . '/build/preview';
require_once $tree . '/autoload.php';
require_once dirname(__DIR__, 2) . '/site/src/Http/StaticFiles.php';

$web    = $tree . (is_dir($tree . '/public') ? '/public' : '/public_html');
$path   = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$static = new StaticFiles($web, $web . '/assets/fonts', $web);
// A tree holds each file of the logo and every favicon at its own path, unlike the repository.
$file = is_string($path) && !str_starts_with($path, '/p/') ? $static->respond($path) : null;
if ($file === null) {
    require $web . '/index.php';

    return;
}
if (str_ends_with((string) $path, '.woff2')) {
    header('Access-Control-Allow-Origin: *');
}
// The previews' folder changes its name with its bytes, so .htaccess keeps it for a year. The host keeps
// every other static file for a week of its own accord.
header('Cache-Control: ' . (str_starts_with((string) $path, '/preview-assets/') ? 'public, max-age=31536000, immutable' : 'public, max-age=604800'));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
($method === 'HEAD' ? $file->withoutBody() : $file)->send();
