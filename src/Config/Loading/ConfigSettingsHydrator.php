<?php

declare(strict_types=1);

namespace App\Config\Loading;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

class ConfigSettingsHydrator
{
    /**
     * Whether this process has hydrated before. Process state, not request state: it
     * separates a cold first load from a genuine reload, and those are not the same
     * event even though both run the loaders.
     *
     * It is what makes the silence hold in BOTH execution models. Under FrankenPHP
     * workers the cache survives between requests, so the steady state is a cache hit.
     * Under the classic model the container is rebuilt per request, so every hydrate is
     * a cache miss. Without this flag one meaningless per-request line, "loaded into
     * Config", is swapped for another, "Reloaded config.json + app_settings".
     */
    private bool $hydratedBefore = false;

    public function __construct(
        private readonly AppSettingsRepository  $appSettingsRepository,
        private readonly ResultHandler          $resultHandler,
        private readonly VersionedCache         $versionedCache,
        private readonly ConfigDocumentLoader   $configDocumentLoader,
    ) {}

    /**
     * Refresh both of Config's runtime overlays. Cheap to call per request: each
     * underlying read only reruns when its namespace version has been bumped,
     * otherwise the cached value is reused, which is what makes a settings change in one
     * FrankenPHP worker reach all of them.
     *
     * There are two stores and two namespaces, with no overlap. CONFIG_GLOBAL holds the
     * config.json document, bumped by ConfigJsonStore::mutate(), and APP_SETTINGS holds the
     * app_settings rows, bumped by AppSettingsRepository.
     *
     * @return Result<null>
     */
    public function hydrate(Config $config): Result
    {
        // A reload is worth logging and a call is not. The call happens on every request
        // and says nothing, while a reload means a settings save in this or another worker
        // has reached this process. VersionedCache reports no hit or miss to its caller, so
        // each loader records that it ran, and the loader body executes on the miss path
        // only.
        /** @var list<string> $reloaded */
        $reloaded = [];

        $document = $this->versionedCache->get(
            CacheNamespace::CONFIG_GLOBAL,
            'document',
            function () use (&$reloaded, $config): array {
                $reloaded[] = 'config.json';
                return $this->loadConfigDocument($config);
            },
        );
        // An empty document means the load failed; keep the values Config already
        // holds rather than resetting a live worker to defaults.
        if ($document !== []) {
            $config->refreshFromDocument($document);
        }

        $settings = $this->versionedCache->get(
            CacheNamespace::APP_SETTINGS,
            'all',
            function () use (&$reloaded): array {
                $reloaded[] = 'app_settings';
                return $this->loadSettings();
            },
        );
        $config->setDatabaseSettings($settings);

        // This is tier 2 of the task-option precedence chain. The `tasks.default_*` master
        // defaults are pushed into CliOptions here, so every later tier, a task's #[Task]
        // defaults, a preset and the Run Task panel's own values, wins by being applied
        // afterwards. Doing it lazily in the getters is what let /settings/tasks beat the
        // user's per-run choice. See RunOptions::applyMasterDefaults().
        $config->runOptions()->applyMasterDefaults($settings);

        $firstHydrate = !$this->hydratedBefore;
        $this->hydratedBefore = true;

        // It stays silent unless something changed. Two cases are uninteresting: nothing
        // reloaded, which is a settled worker's cache hit, and everything reloaded, which
        // is the process's first hydrate on a cold start that the startup banner already
        // announces. What is left is the event worth a line, a save in this or another
        // worker that bumped a namespace and has reached this process.
        if ($reloaded === [] || $firstHydrate) {
            return Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success(
            'Reloaded ' . implode(' + ', $reloaded) . ' into Config (cache version bumped).',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Read and decode config.json. On failure it logs and returns an empty array, the
     * sentinel that skips the refresh, so a transient read error never wipes a running
     * worker's config back to defaults.
     *
     * @return array<string, mixed>
     */
    private function loadConfigDocument(Config $config): array
    {
        $documentResult = $this->configDocumentLoader->load($config->getConfigJsonPath())
            ->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return [];
        }

        return $documentResult->getValue();
    }

    /**
     * Read all settings from app_settings. On failure, logs and returns an empty
     * array so Config falls back to its file-based defaults.
     *
     * @return array<string, mixed>
     */
    private function loadSettings(): array
    {
        $settingsResult = $this->appSettingsRepository->getAll()->log($this->resultHandler, __METHOD__);
        if ($settingsResult->isFailure()) {
            return [];
        }

        /** @var array<string, mixed> $settings */
        $settings = (array) $settingsResult->getValue();
        return $settings;
    }
}
