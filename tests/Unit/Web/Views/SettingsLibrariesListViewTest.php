<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class SettingsLibrariesListViewTest extends TestCase
{
    public function testProviderActionsAreAbsentWithoutEnabledConnections(): void
    {
        $html = $this->render([]);

        self::assertStringContainsString('Re-read MediaInfo', $html);
        // Deep Scan & Update rechecks the metadata providers and the NFO files as well, so it
        // needs no media server.
        self::assertStringContainsString('Deep Scan', $html);
        self::assertStringNotContainsString('Get Latest Data', $html);
        self::assertStringNotContainsString('force-servarr', $html);
        self::assertStringNotContainsString('force-plex', $html);
    }

    public function testOnlyEnabledProviderActionsAreRendered(): void
    {
        $html = $this->render(['plex']);

        self::assertStringContainsString('Deep Scan', $html);
        self::assertStringContainsString('Get Latest Data', $html);
        self::assertStringContainsString('force-plex', $html);
        self::assertStringNotContainsString('force-servarr', $html);
        self::assertStringNotContainsString('force-jellyfin', $html);
        self::assertStringNotContainsString('force-emby', $html);
    }

    /**
     * The option labels reach the screen through combobox.js, which escapes each one on
     * the way into innerHTML and puts the selected one in an `<input>` value. A label
     * written as `Scan &amp; Update` therefore renders the entity literally, so every
     * label in this list is plain text.
     */
    public function testActionMenuLabelsArePlainText(): void
    {
        $html = $this->render(['plex']);

        self::assertSame(1, preg_match('/data-lib-combo="([^"]+)"/', $html, $matches));
        $config = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($config);
        self::assertIsArray($config['options'] ?? null);

        $labels = [];
        $options = $config['options'];
        foreach ($config['options'] as $option) {
            if (is_array($option) && is_array($option['children'] ?? null)) {
                array_push($options, ...$option['children']);
            }
        }
        foreach ($options as $option) {
            self::assertIsArray($option);
            $label = $option['label'] ?? '';
            self::assertIsString($label);
            self::assertSame(
                $label,
                html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'The label "' . $label . '" carries an HTML entity that combobox.js escapes a second time.',
            );
            $labels[] = $label;
        }

        self::assertContains('Scan & Update', $labels);
        self::assertContains('Deep Scan & Update', $labels);
    }

    /**
     * One library whose one path names a server of each media server type, so the enabled
     * providers alone decide which updates appear.
     *
     * @param list<string> $enabledProviders
     */
    private function render(array $enabledProviders): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/settings/libraries/master-detail.php', [
            'libraries' => [[
                'id' => 1,
                'config_key' => 'movies',
                'name' => 'Movies',
                'description' => '',
                'paths' => [[
                    'id' => 11,
                    'path' => '/media/movies',
                    'media_type' => 'movie',
                    'title_depth' => 1,
                    'media_servers' => ['plex_main', 'jellyfin_main', 'emby_main'],
                ]],
            ]],
            'enabled_provider_services' => $enabledProviders,
            'connection_types' => ['plex_main' => 'plex', 'jellyfin_main' => 'jellyfin', 'emby_main' => 'emby'],
            'inotify_supported' => false,
        ]);
    }
}
