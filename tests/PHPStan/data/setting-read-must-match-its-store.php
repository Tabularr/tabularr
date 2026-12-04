<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Config\Config;

/**
 * Fixture for {@see \Tests\PHPStan\Rules\SettingReadMustMatchItsStoreRule}.
 *
 * `server.*` keys are `store => file`; `general.*` keys are `store => db`.
 */
final class SettingReadMustMatchItsStoreFixture
{
    public function __construct(private Config $config)
    {
    }

    /** OK: a config.json-owned key read through the config.json reader. */
    public function correctFileRead(): bool
    {
        return $this->config->fileSettingBool('server.worker_mode');
    }

    /** OK: an app_settings-owned key read through the app_settings reader. */
    public function correctDbRead(): string
    {
        return $this->config->settingString('general.theme');
    }

    /** FLAGGED: the shipped bug. A file-backed key read from app_settings. */
    public function fileKeyThroughDbReader(): bool
    {
        return $this->config->settingBool('server.worker_mode');
    }

    /** FLAGGED: same class of mistake for an int knob. */
    public function fileIntThroughDbReader(): int
    {
        return $this->config->settingInt('server.php_threads');
    }

    /** FLAGGED: the inverse. A db-backed key read from config.json. */
    public function dbKeyThroughFileReader(): string
    {
        return $this->config->fileSettingString('general.theme');
    }

    /**
     * OK: unregistered operational keys have no registry row and therefore no declared
     * store; the ownership test covers that inventory instead.
     */
    public function unregisteredKeyIsOutOfScope(): string
    {
        return $this->config->getStringSetting('media_table.last_path', '');
    }

    /** OK: a non-literal key cannot be checked against the registry. */
    public function variableKeyIsOutOfScope(string $key): string
    {
        return $this->config->settingString($key);
    }
}
