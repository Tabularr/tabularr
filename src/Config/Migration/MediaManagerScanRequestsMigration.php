<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/** Preserves media manager choices and retires their global notification preferences. */
final class MediaManagerScanRequestsMigration
{
    private const string MARKER_KEY = 'connections.migration.media_manager_scan_requests_v1';

    private const array RETIRED_KEYS = [
        'ui.media_manager_update_on_file_ops',
        'tasks.default_update_media_manager',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly ConfigJsonStore $store,
        private readonly AppSettingsRepository $settings,
        private readonly VersionedCache $cache,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    public function run(): Result
    {
        $marker = $this->settings->getByKey(self::MARKER_KEY)->log($this->resultHandler, __METHOD__);
        if ($marker->isFailure()) {
            return $marker;
        }
        if ($marker->getValue() !== []) {
            return Result::success('Scan requests migration already applied.', LogLevel::Debug);
        }

        $written = $this->store->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document): array {
                if (!is_array($document['connections'] ?? null)) {
                    return $document;
                }
                foreach ($document['connections'] as &$connection) {
                    if (!is_array($connection)) {
                        continue;
                    }
                    $role = ConnectionTypes::find(strtolower(trim(Cast::toString($connection['type'] ?? ''))))?->role;
                    if ($role !== ConnectionRole::MediaManager) {
                        if ($role === ConnectionRole::Processing) {
                            unset($connection['notify_on_changes']);
                        }
                        continue;
                    }
                    // A retry keeps a choice already written before the marker could be saved.
                    $choice = ScanRequests::tryFrom(Cast::toString($connection['scan_requests'] ?? ''));
                    $choice ??= Cast::toBool($connection['notify_on_changes'] ?? true)
                        ? ScanRequests::All
                        : ScanRequests::Off;
                    unset($connection['notify_on_changes']);
                    $connection['scan_requests'] = $choice->value;
                }
                unset($connection);
                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }
        $this->cache->bump(CacheNamespace::CONFIG_CONNECTIONS)->log($this->resultHandler, __METHOD__);

        foreach ($written->getValue()['connections'] as $connection) {
            if (ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager) {
                $this->logger->info(LogText::name($connection->name) . ': Scan requests set to ' . $connection->scanRequests->value . '.', LogCategory::forClass(self::class));
            }
        }

        $retired = $this->settings->softDeleteKeys(self::RETIRED_KEYS)->log($this->resultHandler, __METHOD__);
        if ($retired->isFailure()) {
            return $retired;
        }

        $marked = $this->settings->upsertRaw(self::MARKER_KEY, '1')->log($this->resultHandler, __METHOD__);
        if ($marked->isFailure()) {
            return $marked;
        }

        return Result::success('Media manager scan requests migrated.', LogLevel::Debug);
    }
}
