<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Web\Presenters\SettingsDropdown;
use PHPUnit\Framework\TestCase;

/**
 * A Settings dropdown names its setting's default from SettingsRegistry, so the open menu shows
 * Default on the option the registry names and no view types it.
 */
final class SettingsDropdownTest extends TestCase
{
    public function testTheDefaultComesFromTheRegistryByTheConfigName(): void
    {
        $config = SettingsDropdown::config(['name' => 'general.date_format', 'options' => [], 'value' => 'iso']);

        self::assertSame([SettingsRegistry::defaultFor('general.date_format')], $config['defaultValues']);
        self::assertSame('iso', $config['value']);
    }

    /** A field whose name is not the key, such as the Security page's, names the key itself. */
    public function testAFieldNamedOtherwiseNamesItsSetting(): void
    {
        $config = SettingsDropdown::config(['name' => 'network_access', 'options' => []], 'security_network_access');

        self::assertSame([SettingsRegistry::defaultFor('security_network_access')], $config['defaultValues']);
        self::assertSame('network_access', $config['name']);
    }

    /** A multi-select whose default is a list shows Default on each option of the list. */
    public function testAMultiSelectDefaultNamesEachValueOfItsList(): void
    {
        $config = SettingsDropdown::config(['name' => 'ui.media_panel_episode_columns', 'options' => [], 'multiSelect' => true]);

        self::assertSame(
            explode(',', SettingsRegistry::defaultFor('ui.media_panel_episode_columns')),
            $config['defaultValues'],
        );
        self::assertGreaterThan(1, count($config['defaultValues']));
    }

    public function testTheAttributeIsTheConfigAsJson(): void
    {
        $attribute = SettingsDropdown::attribute(['name' => 'general.date_format', 'options' => []]);

        self::assertStringContainsString('&quot;defaultValues&quot;:[&quot;' . SettingsRegistry::defaultFor('general.date_format') . '&quot;]', $attribute);
    }
}
