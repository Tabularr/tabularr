<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Config\SettingsNavigation;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Settings sidebar's disclosure state is read from `localStorage` by two pieces of
 * code, and this is the gate that keeps them reading the same box.
 *
 * `web/assets/js/app/settings-navigation.js` owns the state. layout.php carries a
 * parser-blocking snippet that applies it before first paint, because the module is
 * deferred and its correction otherwise lands after the sidebar is already on screen.
 * which is what made Diagnostics visibly open and snap shut on every Settings navigation.
 *
 * The snippet does not hardcode the key: it reads `data-nav-storage-key`, written from
 * {@see SettingsNavigation::STORAGE_KEY}. So there are exactly two literals to keep in
 * step, and a version bump on either side that forgets the other would silently split the
 * state in half. The pre-paint pass restoring one key while the module persists another.
 */
final class SettingsNavigationStorageKeyTest extends TestCase
{
    public function testTheJavascriptModuleUsesThePhpConstantsKey(): void
    {
        $module = file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/settings-navigation.js');
        self::assertIsString($module);

        $matches = [];
        preg_match('/const STORAGE_KEY = "([^"]+)";/', $module, $matches);

        self::assertSame(
            SettingsNavigation::STORAGE_KEY,
            $matches[1] ?? '',
            'settings-navigation.js must declare STORAGE_KEY with the same string as '
            . SettingsNavigation::class . '::STORAGE_KEY.',
        );
    }

    public function testTheLayoutHandsTheKeyToThePrePaintSnippet(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $html = (new CheckedViewRenderer($projectRoot . '/src/Web/Views'))->render('layout.php', [
                'activeNav' => 'general',
                'contentHtml'   => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Settings navigation storage key test',
                'theme'     => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }

        self::assertStringContainsString(
            'data-nav-storage-key="' . SettingsNavigation::STORAGE_KEY . '"',
            $html,
        );
        // The snippet reads the attribute rather than repeating the key, which is the
        // whole reason there are only two literals to keep in step.
        self::assertStringContainsString('nav.dataset.navStorageKey', $html);
        self::assertStringNotContainsString(
            'localStorage.getItem("' . SettingsNavigation::STORAGE_KEY . '")',
            $html,
        );
    }
}
