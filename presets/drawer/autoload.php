<?php

declare(strict_types=1);

/**
 * Loads what draws: the site's own drawing classes and the few of Tabularr's that the build put beside
 * them. The site's other scripts load `autoload.php` alone, which finds none of these.
 */

require dirname(__DIR__) . '/autoload.php';

spl_autoload_register(static function (string $class): void {
    foreach (['App\\' => '/src/', 'PresetSite\\Drawer\\' => '/site/Drawer/', 'PresetSite\\Preview\\' => '/site/Preview/'] as $prefix => $folder) {
        $file = str_starts_with($class, $prefix) ? __DIR__ . $folder . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php' : '';
        if ($file !== '' && is_file($file)) {
            require $file;

            return;
        }
    }
});
