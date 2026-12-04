<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Templating\ViewRenderer;

/** Renders settings navigation with the real template globals. */
final class SettingsLayout
{
    public static function render(string $activeNav = 'general', bool $developmentMode = true): string
    {
        $root = dirname(__DIR__, 3);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $root . '/web';

        try {
            $renderer = new CheckedViewRenderer($root . '/src/Web/Views');
            $renderer->setGlobal('developmentMode', $developmentMode);

            return $renderer->render('layout.php', [
                'activeNav' => $activeNav,
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Settings catalog test',
                'theme' => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }
}
