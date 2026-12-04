<?php

declare(strict_types=1);

/**
 * Draws everything a preset can hold, and prints which of the app's files that loaded and which classes,
 * attributes, and custom properties the drawings use, as JSON.
 *
 *   php presets/bin/record-drawing.php APP DRAWER
 *
 * `build.php` runs it in a process of its own, with no package loaded, so a drawing that needs one ends
 * here with its error. APP is the folder of the app that draws, and DRAWER the tree's folder that draws, with its library.
 */

use PresetSite\Drawer\DrawerFactory;
use PresetSite\Preview\DrawingCorpus;
use PresetSite\Preview\UsedRules;

$repository = dirname(__DIR__, 2);
$app        = rtrim($argv[1] ?? '', '/\\');
$folder     = rtrim($argv[2] ?? '', '/\\');
spl_autoload_register(static function (string $class) use ($repository, $app): void {
    foreach (['App\\' => $app . '/src/', 'PresetSite\\' => $repository . '/presets/src/', 'Site\\' => $repository . '/site/src/'] as $prefix => $root) {
        $file = str_starts_with($class, $prefix) ? $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php' : '';
        if ($file !== '' && is_file($file)) {
            require $file;
        }
    }
});
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    fwrite(STDERR, "{$message} at {$file}:{$line}\n");
    exit(1);
});

$drawer  = DrawerFactory::create($folder);
$drawn   = 0;
$refused = [];
$used    = new UsedRules();
foreach (DrawingCorpus::files() as $json) {
    $answer = $drawer->draw($json);
    isset($answer['preset']) ? $drawn++ : $refused[] = $answer['problems'][0] ?? '';
    foreach ($answer['preset']['drawings'] ?? [] as $html) {
        $used->addDrawing($html);
    }
}
// What the corpus itself reads the catalog with is loaded by a drawing as well, or is too small to matter.
$root  = str_replace('\\', '/', (string) realpath($app)) . '/';
$files = [];
foreach (get_included_files() as $file) {
    $file = str_replace('\\', '/', $file);
    if (str_starts_with($file, $root . 'src/')) {
        $files[] = substr($file, strlen($root));
    }
}
sort($files);

print json_encode(['files' => $files, 'drawn' => $drawn, 'refused' => array_values(array_unique($refused)), 'names' => $used->names()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
