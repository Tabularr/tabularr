<?php

declare(strict_types=1);

// The child process of MediaFieldColumnsRenameDrillTest boots here. The drill's column map
// is declared first, so the autoloader never loads src/MediaTable/Fields/MediaFieldColumns.php.
require __DIR__ . '/MediaFieldColumns.inc';
require dirname(__DIR__, 2) . '/bootstrap.php';
