<?php

declare(strict_types=1);

/**
 * Draws one preset for the site's own request, in a process that never reads the config and holds no
 * password. `DrawerDoor` lets nobody else in.
 */

use PresetSite\Drawer\DrawerDoor;
use PresetSite\Http\WebRequest;

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
ini_set('memory_limit', '64M');
set_time_limit(5);

$root = dirname(__DIR__);
// The process opens what draws, the key of the seal, and the log, and no other file of the host.
ini_set('open_basedir', implode(PATH_SEPARATOR, [__FILE__, $root . '/autoload.php', $root . '/src', $root . '/site/src', $root . '/drawer', $root . '/private/draw.key', $root . '/private/log']));
require $root . '/drawer/autoload.php';

(new DrawerDoor($root, time()))->answer(WebRequest::fromGlobals([]))->send();
