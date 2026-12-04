<?php

declare(strict_types=1);

namespace Tests\Support\Web;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** Prints the Export Settings and Import Settings dialogs as the page renders them, for tests/js. */
final class SettingsBundleModalsMarkup
{
    public static function html(): string
    {
        $csrfToken = 'csrf-token';
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/src/Web/Views/partials/settings-bundle-modals.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}

echo SettingsBundleModalsMarkup::html();
