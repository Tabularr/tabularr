<?php

declare(strict_types=1);

/**
 * The preset website's one front controller. Every path that is not a file reaches it.
 *
 * It runs only in a built tree, which carries its classes, the drawings, and the data beside its web
 * root. `presets/bin/build.php` writes one. The operator's folder `private` beside them holds the config.
 */

use PresetSite\Host\Front;

// No error is shown, and a trace holds no argument.
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$root = dirname(__DIR__);
require $root . '/autoload.php';

Front::answer($root, time())->send();
