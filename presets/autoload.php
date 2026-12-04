<?php

declare(strict_types=1);

/**
 * Loads the tree's own classes and nothing else. The preset website runs on no package.
 */

spl_autoload_register(static function (string $class): void {
    foreach (['PresetSite\\' => '/src/', 'Site\\' => '/site/src/'] as $prefix => $folder) {
        $file = str_starts_with($class, $prefix) ? __DIR__ . $folder . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php' : '';
        if ($file !== '' && is_file($file)) {
            require $file;

            return;
        }
    }
});
