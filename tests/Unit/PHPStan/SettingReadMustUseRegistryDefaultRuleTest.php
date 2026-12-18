<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SettingReadMustUseRegistryDefaultRule;

/**
 * @extends RuleTestCase<SettingReadMustUseRegistryDefaultRule>
 */
final class SettingReadMustUseRegistryDefaultRuleTest extends RuleTestCase
{
    public function testWebRepositoryReadsUseHydratedConfig(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/web-settings-must-use-config.php'], [
            ["Web reads of registered setting 'ui.table_grid_lines' must use hydrated Config through WebSettingsReader instead of AppSettingsRepository::getByKey().", 10],
            ["Web reads of registered setting 'task_dashboard.page_size' must use hydrated Config through WebSettingsReader instead of AppSettingsRepository::getByKey().", 12],
        ]);
    }

    protected function getRule(): Rule
    {
        return new SettingReadMustUseRegistryDefaultRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\SettingReaderAllowlisted',
            ],
        );
    }

    /**
     * Both shapes, in one pass over the fixture.
     *
     * Shape 1. The four legacy-getter reads of a *registered* key. The wrapper reads, the
     * unregistered operational-key reads, the allowlisted class and the non-literal key are
     * all silent.
     *
     * Shape 2. The hydration coalesce. A non-empty scalar fallback on a registered key is
     * flagged whatever its type; `?? ''` (the "absent" sentinel), an unregistered key and a
     * `SettingsRegistry::default*()` fallback are not. The allowlist deliberately does not
     * reach this shape. Config is on it, and Config is where the tdarr_cache_ttl drift lived.
     */
    public function testFlagsBothRestatedDefaultShapes(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/setting-read-must-use-registry-default.php'],
            [
                [
                    "Config::getStringSetting('general.theme', …) restates the default for a registered setting. "
                    . 'Read it through Config::settingString() (no inline default), or — for a fresher-than-hydration '
                    . "read — a direct repo read with SettingsRegistry::default*('general.theme') as the fallback.",
                    16,
                ],
                [
                    "Config::getIntSetting('tasks.max_parallel_workers', …) restates the default for a registered setting. "
                    . 'Read it through Config::settingInt() (no inline default), or — for a fresher-than-hydration '
                    . "read — a direct repo read with SettingsRegistry::default*('tasks.max_parallel_workers') as the fallback.",
                    17,
                ],
                [
                    "Config::getBoolSetting('ui.check_file', …) restates the default for a registered setting. "
                    . 'Read it through Config::settingBool() (no inline default), or — for a fresher-than-hydration '
                    . "read — a direct repo read with SettingsRegistry::default*('ui.check_file') as the fallback.",
                    18,
                ],
                [
                    "Config::getDatabaseSetting('general.timezone', …) restates the default for a registered setting. "
                    . 'Read it through Config::settingString/settingInt/settingBool() (no inline default), or — for a fresher-than-hydration '
                    . "read — a direct repo read with SettingsRegistry::default*('general.timezone') as the fallback.",
                    19,
                ],
                [
                    "Config::getStringSetting('config_sync.path_choices_hash', …) restates the default for a registered setting. "
                    . 'Read it through Config::settingString() (no inline default), or — for a fresher-than-hydration '
                    . "read — a direct repo read with SettingsRegistry::default*('config_sync.path_choices_hash') as the fallback.",
                    31,
                ],
                [
                    "The fallback for 'tdarr_cache_ttl' restates the default for a registered setting. "
                    . "Read it through SettingsRegistry::defaultFor('tdarr_cache_ttl') — or default{Int,Bool}() "
                    . '— so the two cannot drift.',
                    78,
                ],
                [
                    "The fallback for 'minimum_log_level' restates the default for a registered setting. "
                    . "Read it through SettingsRegistry::defaultFor('minimum_log_level') — or default{Int,Bool}() "
                    . '— so the two cannot drift.',
                    79,
                ],
                [
                    "The fallback for 'ui.check_file' restates the default for a registered setting. "
                    . "Read it through SettingsRegistry::defaultFor('ui.check_file') — or default{Int,Bool}() "
                    . '— so the two cannot drift.',
                    80,
                ],
            ],
        );
    }
}
