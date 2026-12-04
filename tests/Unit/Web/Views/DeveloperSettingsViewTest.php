<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Developer page is a searchable diagnostic inventory, never a shadow editor. */
final class DeveloperSettingsViewTest extends TestCase
{
    public function testGroupsExposeStoreAndMetadataWithoutSaveControls(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/settings/developer.php', [
                'settingGroups' => [
                    'General' => [[
                        'key' => 'general.theme', 'value' => 'dark', 'type' => 'string',
                        'default' => 'light', 'store' => 'app_settings', 'bounds' => '',
                    ]],
                    'Internal State' => [[
                        'key' => 'config_sync.schema_version', 'value' => '9', 'type' => 'int',
                        'default' => '', 'store' => 'internal state', 'bounds' => '',
                    ]],
                    'Ui' => [[
                        'key' => 'ui.table_pinned_columns', 'value' => '1', 'type' => 'bool',
                        'default' => '1', 'store' => 'app_settings', 'bounds' => '',
                    ]],
                ],
            ]);

        self::assertStringContainsString('developer-settings-search', $html);
        self::assertStringContainsString('ui.table_pinned_columns', $html);
        self::assertStringContainsString('app_settings', $html);
        self::assertStringContainsString('internal state', $html);
        self::assertStringContainsString('Default:', $html);
        self::assertStringNotContainsString('hx-post="/settings/save"', $html);
        self::assertStringNotContainsString('type="submit"', $html);
    }
}
