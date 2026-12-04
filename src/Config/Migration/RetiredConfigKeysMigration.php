<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Removes the retired {@see KEYS} from config.json's `global_config`, whatever values they hold.
 *
 * Nothing reads any of them. Caddy's admin endpoint is a Unix socket in the runtime folder, the
 * browser reaches the Mercure hub at `mercure_subscribe_url`, and Tabularr publishes to the hub
 * on `server.port`, because the hub is served by the same Caddy site as the pages, so a port
 * changed in config.json moves the hub with it. Each key's own presence is the
 * marker, as it is for {@see AppRootKeyMigration}, so a config.json restored from an older
 * backup is cleaned on the next boot. A failure is logged and never fatal, because an unread
 * key changes nothing.
 */
final class RetiredConfigKeysMigration
{
    /** The retired keys, frozen as literals because nothing else spells them any more. */
    public const array KEYS = ['server.admin_port', 'mercure_public_host', 'mercure_hub_url'];

    public function __construct(
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly ConfigDocumentLoader $configDocumentLoader,
        private readonly Config               $config,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** @return Result<bool> true when a key was removed on this run */
    public function run(): Result
    {
        $documentResult = $this->configDocumentLoader->load($this->config->getConfigJsonPath());
        if ($documentResult->isFailure()) {
            return $documentResult;
        }

        if (self::retiredKeysIn($documentResult->getValue()) === []) {
            return Result::successWithBool(false, 'config.json carries no retired key.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<string> $removed */
        $removed = [];
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use (&$removed): array {
                /** @var array<string, mixed> $globalConfig */
                $globalConfig = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
                // Decided against the document `mutate()` re-read under its own lock, so a
                // second worker in the same boot finds the keys gone and writes nothing.
                $removed = self::retiredKeysIn($document);
                foreach ($removed as $key) {
                    unset($globalConfig[$key]);
                }
                $document['global_config'] = $globalConfig;

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($mutateResult->isFailure()) {
            return Result::runtimeFailure(
                'Could not remove the retired keys from config.json: ' . $mutateResult->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($removed === []) {
            return Result::successWithBool(false, 'Another worker removed the retired keys first.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(true, 'Removed the retired ' . implode(' and ', $removed) . ' from config.json.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The retired keys the document's `global_config` holds, in {@see KEYS} order.
     *
     * @param array<string, mixed> $document
     * @return list<string>
     */
    private static function retiredKeysIn(array $document): array
    {
        $globalConfig = $document['global_config'] ?? null;
        if (!is_array($globalConfig)) {
            return [];
        }

        return array_values(array_filter(self::KEYS, static fn(string $key): bool => array_key_exists($key, $globalConfig)));
    }
}
