<?php

declare(strict_types=1);

/**
 * Draws every template again with the tree's own files alone, and compares each drawing with the one the
 * build made.
 *
 *   php presets/bin/check-drawer.php TREE
 *
 * `build.php` runs it in a process of its own. It prints the problems as JSON.
 */

use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Drawing;
use PresetSite\Drawer\DrawerFactory;

$root = rtrim($argv[1] ?? '', '/\\');
require $root . '/drawer/autoload.php';
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    fwrite(STDERR, "{$message} at {$file}:{$line}\n");
    exit(1);
});

$catalog  = Catalog::load($root);
$drawer   = DrawerFactory::create($root . '/' . DrawerFactory::FOLDER);
$problems = [];
$same     = 0;
foreach ($catalog->presets as $preset) {
    $answer = $drawer->draw($preset->json);
    if (!isset($answer['preset'])) {
        $problems[] = "{$preset->name} would not be taken: " . implode(' ', $answer['problems']);

        continue;
    }
    foreach ($answer['preset']['drawings'] as $name => $html) {
        $own = file_get_contents($root . '/' . Catalog::PREVIEW_DIR . '/' . Drawing::from($name)->fileName($preset->id));
        if ($own !== str_replace(Catalog::ASSETS_MARK, $catalog->assets, $html)) {
            $problems[] = "{$preset->name}: its {$name} is drawn otherwise.";
        }
        $same++;
    }
}
if (class_exists(App\Kernel\Bootstrap::class)) {
    $problems[] = 'The tree holds more of Tabularr than a drawing loads.';
}

print json_encode(['drawings' => $same, 'problems' => $problems], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
