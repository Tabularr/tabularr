<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\SettingsPath;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * JavaScript receives the same encoded page URLs and reference markup as PHP views.
 */
final class AppLinksBootstrapTest extends TestCase
{
    public function testTheLayoutSuppliesTaskPickerReferencesAndOverlayDestinations(): void
    {
        $root = dirname(__DIR__, 4);
        $previousRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $root . '/web';
        try {
            $html = (new CheckedViewRenderer($root . '/src/Web/Views'))->render('layout.php', [
                'activeNav' => 'none', 'contentHtml' => '', 'csrfToken' => 'test-token', 'pageTitle' => 'App links', 'theme' => 'dark',
            ]);
        } finally {
            if ($previousRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousRoot;
            }
        }

        if (preg_match('/window\.mediaUiBootstrap\.runOptionReferences = (.*);/', $html, $match) !== 1) {
            self::fail('The layout must publish the task picker references.');
        }
        $references = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($references);
        foreach (['defaults', 'check_file_use', 'include_extensions', 'exclude_extensions', 'update_version_tag', 'ask_connections_to_rescan'] as $key) {
            self::assertArrayHasKey($key, $references);
            self::assertIsArray($references[$key]);
            self::assertArrayHasKey('html', $references[$key]);
            self::assertIsString($references[$key]['html']);
            self::assertStringContainsString('class="reference-link"', $references[$key]['html']);
        }
        self::assertStringContainsString('href="/settings/tasks?setting=tasks.defaults#run-options"', $references['defaults']['html']);
        self::assertStringContainsString('aria-label="' . SettingsPath::Tasks->value . '"', $references['defaults']['html']);
        if (preg_match('/window\.mediaUiBootstrap\.settingNameReferences = (.*);/', $html, $named) !== 1) {
            self::fail('The layout must publish the settings a task option names.');
        }
        $names = json_decode($named[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($names);
        self::assertIsString($names['Skip Hidden Paths'] ?? null);
        self::assertStringContainsString('class="text-emphasis"', $names['Skip Hidden Paths']);
        self::assertStringContainsString('href="/settings/scanning#indexing"', $names['Skip Hidden Paths']);
        self::assertStringContainsString('>Skip Hidden Paths</a>', $names['Skip Hidden Paths']);
        self::assertStringContainsString('window.mediaUiBootstrap.librarySettingsUrl = "/settings/libraries";', $html);
        self::assertStringContainsString('window.mediaUiBootstrap.setupWelcomeUrl = "/setup/welcome?run=first";', $html);
        self::assertStringContainsString('window.mediaUiBootstrap.connectionsSettingsUrl = "/settings/connections";', $html);
        self::assertStringContainsString('window.mediaUiBootstrap.dashboardUrl = "/tasks";', $html);
    }
}
