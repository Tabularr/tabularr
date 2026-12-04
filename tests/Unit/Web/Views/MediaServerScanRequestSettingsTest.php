<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsPage;
use PHPUnit\Framework\TestCase;

/** Retired notification switches have no settings page or view owner. */
final class MediaServerScanRequestSettingsTest extends TestCase
{
    public function testRetiredKeysAreAbsentFromEveryViewAndSettingsPage(): void
    {
        $keys = ['library.watch_notify_media_servers', 'library.scan_notify_media_servers',
            'tasks.default_notify_media_servers', 'ui.media_server_notify_on_file_ops',
            'ui.media_manager_update_on_file_ops', 'tasks.default_update_media_manager',
            'ui.media_manager_monitor_on_restore'];
        foreach (SettingsPage::cases() as $page) {
            foreach ($keys as $key) {
                self::assertNotContains($key, $page->keys());
                self::assertArrayNotHasKey($key, SettingsRegistry::SETTING_DEFAULTS);
            }
        }
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src/Web/Views'));
        $count = 0;
        foreach ($views as $view) {
            if (!$view instanceof \SplFileInfo || !$view->isFile() || $view->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $source = file_get_contents($view->getPathname());
            self::assertIsString($source);
            foreach ($keys as $key) {
                self::assertStringNotContainsString($key, $source, $view->getPathname());
            }
        }
        self::assertGreaterThan(200, $count);
    }
}
