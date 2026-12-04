<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Removes the retired `server.app_root` key from config.json, whatever value it holds.
 *
 * The Caddyfile serves the directory the running code lives in, and no setting names another
 * one. The key once could, so a config.json copied from another install served that
 * install's code against this data root. Nothing reads the key now, and this step deletes it
 * so the file stops describing a choice that no longer exists.
 *
 * The key's own presence is the marker, as it is for {@see MercureLegacyKeyMigration}, so a
 * config.json restored from an older backup is cleaned on the next boot. It runs from
 * {@see \App\Kernel\Bootstrap::initialize()}, and a failure is logged and never fatal,
 * because an unread key surviving one boot changes nothing.
 */
final class AppRootKeyMigration
{
    /** The retired key, frozen as a literal because nothing else spells it any more. */
    private const string KEY = 'server.app_root';

    public function __construct(
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly ConfigDocumentLoader $configDocumentLoader,
        private readonly Config               $config,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** @return Result<bool> true when the key was removed on this run */
    public function run(): Result
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            // The loader's own Result is returned unwrapped, as the other config migrations
            // do, so malformed JSON and an unreadable file stay distinct in the log.
            return $documentResult;
        }

        if (!$this->hasKey($documentResult->getValue())) {
            // The outcome on every boot past the first, so it is Debug.
            return Result::successWithBool(false, 'config.json carries no server.app_root.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $removed = null;
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use (&$removed): array {
                /** @var array<string, mixed> $globalConfig */
                $globalConfig = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
                // Decided against the document `mutate()` re-read under its own lock, so a
                // second worker in the same boot finds the key gone and writes nothing.
                if (array_key_exists(self::KEY, $globalConfig)) {
                    $removed = trim(Cast::toString($globalConfig[self::KEY]));
                    unset($globalConfig[self::KEY]);
                }
                $document['global_config'] = $globalConfig;

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutateResult->isFailure()) {
            return Result::runtimeFailure(
                'Could not remove server.app_root from config.json: ' . $mutateResult->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($removed === null) {
            return Result::successWithBool(false, 'Another worker removed server.app_root first.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($removed === '') {
            return Result::successWithBool(true, 'Removed the retired server.app_root from config.json.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Notice, because the folder this install serves may have changed with this boot.
        return Result::successWithBool(
            true,
            sprintf(
                'Removed the retired server.app_root from config.json. It named %s, and Tabularr serves %s, the folder it runs from.',
                $removed,
                AppDataRoot::programRoot(),
            ),
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $document */
    private function hasKey(array $document): bool
    {
        $globalConfig = $document['global_config'] ?? null;

        return is_array($globalConfig) && array_key_exists(self::KEY, $globalConfig);
    }
}
