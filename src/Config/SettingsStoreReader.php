<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Reads setting values from whichever store owns them, for display in a form.
 *
 * Every setting key has one owner. See the settings storage section of
 * docs/CODING_STANDARDS.md, which names one owner per key. config.json's `global_config`
 * owns the deployment-shaped keys and `app_settings` owns the user preferences. This is the
 * one place that resolves a key to its store and formats the raw value for a form field, so
 * a settings page cannot read the wrong store. Without it, two controllers disagree about
 * where `skip_hidden` lives.
 *
 * Values are read raw and never through a Config getter, because several getters apply a
 * fallback, such as getDbBackupDir() resolving to `{data_dir}/backups`, and a form has to
 * show what is configured, where '' means the default applies.
 */
final class SettingsStoreReader
{
    public function __construct(
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly ConfigDocumentLoader  $configDocumentLoader,
        private readonly Config                $config,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /**
     * Values for a list of keys, each from its owning store, falling back to
     * SETTING_DEFAULTS for missing/empty values. The config document is loaded at
     * most once per call.
     *
     * @param string[] $keys
     * @return array<string, string>
     */
    public function loadForPage(array $keys): array
    {
        $globalConfig = $this->loadGlobalConfig();

        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->isFileBackedIn($key, $globalConfig)
                ? $this->readFileSetting($key, $globalConfig)
                : $this->readDbSetting($key);
        }

        return $values;
    }

    /**
     * A key is file-backed when SETTING_DEFAULTS declares it so, or when the live document
     * carries it. The second arm covers global keys with no form field and so no
     * SETTING_DEFAULTS entry, such as log_dir, db_dir and the mercure_* set, which the
     * generic developer save() route can still edit.
     */
    public function isFileBacked(string $key): bool
    {
        return $this->isFileBackedIn($key, $this->loadGlobalConfig());
    }

    /**
     * Every key owned by config.json, which is the declared ones plus whatever the live
     * document carries. It rejects config-owned rows on a settings import.
     *
     * @return array<string, true>
     */
    public function fileBackedKeyLookup(): array
    {
        $lookup = [];
        foreach (SettingsRegistry::fileBackedKeys() as $key) {
            $lookup[$key] = true;
        }
        foreach (array_keys($this->loadGlobalConfig()) as $key) {
            $lookup[Cast::toString($key)] = true;
        }

        return $lookup;
    }

    /**
     * The live document's `global_config`, or an empty array when it cannot be read
     * (each key then falls back to its declared default).
     *
     * @return array<string, mixed>
     */
    public function loadGlobalConfig(): array
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath())
            ->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return [];
        }

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = (array) ($documentResult->getValue()['global_config'] ?? []);

        return $globalConfig;
    }

    /** @param array<string, mixed> $globalConfig */
    private function isFileBackedIn(string $key, array $globalConfig): bool
    {
        if (SettingsRegistry::storeFor($key) === SettingsRegistry::STORE_FILE) {
            return true;
        }

        return array_key_exists($key, $globalConfig);
    }

    /**
     * Format a raw `global_config` value for a form field, matching the shape the database
     * path produces. A bool becomes '1' or '0', and everything else becomes a string.
     *
     * @param array<string, mixed> $globalConfig
     */
    private function readFileSetting(string $key, array $globalConfig): string
    {
        if (!array_key_exists($key, $globalConfig)) {
            return SettingsRegistry::defaultFor($key);
        }

        $raw = $globalConfig[$key];
        if (is_bool($raw)) {
            return $raw ? '1' : '0';
        }

        $value = Cast::toString($raw);

        return $value !== '' ? $value : SettingsRegistry::defaultFor($key);
    }

    private function readDbSetting(string $key): string
    {
        $result = $this->appSettingsRepository->getByKey($key);
        $row = $result->isFailure() ? [] : $result->getValue();
        $value = $row['value'] ?? '';

        return $value !== '' ? Cast::toString($value) : SettingsRegistry::defaultFor($key);
    }
}
