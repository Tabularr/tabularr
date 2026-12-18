<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Config\Config;

// BAD: reads registered keys through the legacy getters, restating each default inline.
class SettingReaderBad
{
    public function __construct(private Config $config) {}

    public function read(): void
    {
        $theme   = $this->config->getStringSetting('general.theme', 'dark');
        $workers = $this->config->getIntSetting('tasks.max_parallel_workers', 4);
        $check   = $this->config->getBoolSetting('ui.check_file', true);
        $raw     = $this->config->getDatabaseSetting('general.timezone', 'UTC');
    }
}

// GOOD: unregistered operational keys are exactly what the legacy getters are for.
class SettingReaderOperational
{
    public function __construct(private Config $config) {}

    public function read(): void
    {
        $last = $this->config->getStringSetting('media_table.last_path', '');
        $sync = $this->config->getStringSetting('config_sync.path_choices_hash', '');
    }
}

// GOOD: the registry-backed wrappers are the sanctioned replacement.
class SettingReaderWrapped
{
    public function __construct(private Config $config) {}

    public function read(): void
    {
        $theme   = $this->config->settingString('general.theme');
        $workers = $this->config->settingInt('tasks.max_parallel_workers');
        $check   = $this->config->settingBool('ui.check_file');
    }
}

// GOOD: an allowlisted class may read a registered key through the legacy getter
// (LogClock's '' timezone sentinel is the real-world case).
class SettingReaderAllowlisted
{
    public function __construct(private Config $config) {}

    public function read(): void
    {
        $tz = $this->config->getStringSetting('general.timezone', '');
    }
}

// GOOD: a non-literal key is out of this rule's scope.
class SettingReaderVariableKey
{
    public function __construct(private Config $config) {}

    public function read(string $key): void
    {
        $value = $this->config->getStringSetting($key, '');
    }
}

// BAD: a hydration-style array read whose fallback restates the registry default. This is
// the shape App\Config\Config used, and the one that let tdarr_cache_ttl drift to 60.
class SettingHydratorBad
{
    /** @param array<string, mixed> $globalConfig */
    public function hydrate(array $globalConfig): void
    {
        $ttl     = $globalConfig['tdarr_cache_ttl'] ?? 3600;
        $level   = $globalConfig['minimum_log_level'] ?? 'info';
        $enabled = $globalConfig['ui.check_file'] ?? true;
    }
}

// GOOD: '' is the app's "absent" sentinel, not a claim about the default; an unregistered
// key is not this rule's business; and the registry call is the fix the message asks for.
class SettingHydratorGood
{
    /** @param array<string, mixed> $globalConfig */
    public function hydrate(array $globalConfig): void
    {
        $trash   = $globalConfig['trash_dir'] ?? '';
        $tdarr   = $globalConfig['tdarr_base_url'] ?? 'http://localhost:8265';
        $ttl     = $globalConfig['tdarr_cache_ttl'] ?? \App\Config\SettingsRegistry::defaultInt('tdarr_cache_ttl');
        $level   = $globalConfig['minimum_log_level'] ?? \App\Config\SettingsRegistry::defaultFor('minimum_log_level');
    }
}
