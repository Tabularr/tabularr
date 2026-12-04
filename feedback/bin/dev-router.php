<?php

declare(strict_types=1);

/**
 * Serves a built tree on this machine, as `.htaccess` does on the host, and keeps messages in a folder.
 *
 *   php feedback/bin/build.php --preview --out=feedback/build/preview
 *   php -S 127.0.0.1:8871 feedback/bin/dev-router.php
 *
 * Each message is a JSON file in `feedback/build/messages`, and `FEEDBACK_MESSAGES` names another folder.
 * `FEEDBACK_TREE` names another tree. No MariaDB is needed, and no mail leaves this machine.
 */

use FeedbackSite\Dev\FolderMessageStore;
use Site\Http\StaticFiles;

$named = static function (string $variable, string $otherwise): string {
    $value = getenv($variable);

    return is_string($value) && $value !== '' ? rtrim($value, '/\\') : $otherwise;
};
$tree = $named('FEEDBACK_TREE', dirname(__DIR__) . '/build/preview');
require_once $tree . '/autoload.php';
require_once dirname(__DIR__, 2) . '/site/src/Http/StaticFiles.php';
require_once dirname(__DIR__) . '/src/Dev/FolderMessageStore.php';

$web    = $tree . (is_dir($tree . '/public') ? '/public' : '/public_html');
$path   = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$static = new StaticFiles($web, $web . '/assets/fonts', $web);
$file   = is_string($path) ? $static->respond($path) : null;
if ($file === null) {
    $store = new FolderMessageStore($named('FEEDBACK_MESSAGES', dirname(__DIR__) . '/build/messages'));
    require $web . '/index.php';

    return;
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
($method === 'HEAD' ? $file->withoutBody() : $file)->send();
