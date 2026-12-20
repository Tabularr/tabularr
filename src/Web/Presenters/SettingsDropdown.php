<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;

/**
 * The `data-combo` config of a dropdown on a Settings page that stands for one setting, which
 * names the setting's default as SettingsRegistry holds it, so the option it names shows a
 * Default badge in the open menu and no view types which option is the default.
 *
 * The combobox shows Default in place of the option's own badge, because an option shows one
 * badge, and draws the badge of a described option on the line of its name. A multi-select whose
 * default is a list of values, such as a column picker, shows Default on each option of the list,
 * because each one is part of what a new installation shows.
 */
final class SettingsDropdown
{
    /**
     * The config as a `data-combo` attribute value.
     *
     * @param array<string, mixed> $config  The combobox config, whose `name` is the setting's key.
     * @param string               $setting The setting's key, when the config's `name` is a field name that is not the key.
     */
    public static function attribute(array $config, string $setting = ''): string
    {
        return ViewEscape::jsonAttribute(self::config($config, $setting));
    }

    /**
     * The config with `defaultValues`, the values the setting's default names.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function config(array $config, string $setting = ''): array
    {
        $name = $config['name'] ?? '';
        $key = $setting !== '' ? $setting : (is_string($name) ? $name : '');
        $default = SettingsRegistry::defaultFor($key);
        $config['defaultValues'] = ($config['multiSelect'] ?? false) === true
            ? array_values(array_filter(array_map(trim(...), explode(',', $default)), static fn(string $value): bool => $value !== ''))
            : [$default];

        return $config;
    }
}
