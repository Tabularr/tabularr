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

/** Preserves media server notification choices before retiring their former settings. */
final class MediaServerScanRequestsMigration
{
    private const string MARKER_KEY = 'connections.migration.scan_requests_v1';

    private const array RETIRED_KEYS = [
        'library.watch_notify_media_servers',
        'library.scan_notify_media_servers',
        'tasks.default_notify_media_servers',
        'ui.media_server_notify_on_file_ops',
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

        $scanChanges = false;
        foreach (array_slice(self::RETIRED_KEYS, 0, 2) as $key) {
            $setting = $this->settings->getByKey($key)->log($this->resultHandler, __METHOD__);
            if ($setting->isFailure()) {
                return $setting;
            }
            $scanChanges = $scanChanges || Cast::toBool($setting->getValue()['value'] ?? false);
        }

        $written = $this->store->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($scanChanges): array {
                if (!is_array($document['connections'] ?? null)) {
                    return $document;
                }
                foreach ($document['connections'] as &$connection) {
                    if (!is_array($connection)
                        || ConnectionTypes::find(strtolower(trim(Cast::toString($connection['type'] ?? ''))))?->role !== ConnectionRole::MediaServer) {
                        continue;
                    }
                    // A retry keeps a choice already written before the marker could be saved.
                    $choice = ScanRequests::tryFrom(Cast::toString($connection['scan_requests'] ?? ''));
                    $choice ??= Cast::toBool($connection['notify_on_changes'] ?? false)
                        ? ($scanChanges ? ScanRequests::All : ScanRequests::App)
                        : ScanRequests::Off;
                    unset($connection['notify_on_changes'], $connection['scan_requests']);
                    if ($choice !== ScanRequests::Off) {
                        $connection['scan_requests'] = $choice->value;
                    }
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
            if (ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer) {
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

        return Result::success('Media server scan requests migrated.', LogLevel::Debug);
    }
}
