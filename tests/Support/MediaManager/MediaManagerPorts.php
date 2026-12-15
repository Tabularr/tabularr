<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Connections\Servarr\Services\ServarrReleaseEdits;
use App\Connections\Servarr\Services\ServarrReleasePayload;
use App\Connections\Servarr\Services\ServarrTitleCommands;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerReleaseEditors;
use App\MediaManager\MediaManagerReleases;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Builds the media manager port registries and routers a task test constructs its task with.
 *
 * A test that mocks a Servarr processor wraps it in the adapter's real port service and keys
 * that service by the types it declares, so the task reaches the mock through the same routing
 * as in production.
 */
final class MediaManagerPorts
{
    /**
     * @template T
     * @param \App\Core\Models\Result<T> $result
     * @return T
     */
    private static function assertSucceeded(\App\Core\Models\Result $result): mixed
    {
        \PHPUnit\Framework\Assert::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /** Path contexts that answer every path with one connection of `$type`, or with none when it is null. */
    public static function pathContexts(?string $type = 'sonarr'): MediaManagerPathContexts
    {
        return new readonly class ($type) implements MediaManagerPathContexts {
            public function __construct(private ?string $type) {}

            public function contextFor(string $titlePath): ?MediaManagerPathContext
            {
                return $this->type === null ? null : new MediaManagerPathContext($this->type, 'Main', true);
            }

            public function libraryPathsOf(string $type): array
            {
                return [];
            }
        };
    }

    public static function router(LoggerInterface $logger, ?string $type = 'sonarr'): MediaManagerPathRouter
    {
        return new MediaManagerPathRouter(self::pathContexts($type), $logger);
    }

    /**
     * @template T of ConnectionPort
     * @param T $service
     * @return array<string, T> the service under every type it declares
     */
    public static function keyed(ConnectionPort $service): array
    {
        return ConnectionsDefinitions::keyedByType([$service], static fn(ConnectionPort $port): array => $port->types());
    }

    /**
     * A test double of an adapter service under the types the real service declares, in its
     * order. A double answers `types()` with an empty list, so the types are read from an
     * instance built without its constructor.
     *
     * @template T of ConnectionPort
     * @param class-string<ConnectionPort> $adapter
     * @param T $double
     * @return array<string, T>
     */
    public static function keyedLike(string $adapter, ConnectionPort $double): array
    {
        return array_fill_keys((new \ReflectionClass($adapter))->newInstanceWithoutConstructor()->types(), $double);
    }

    /** Titles resolved and rescanned through Sonarr's and Radarr's port service over these processors. */
    public static function servarrTitles(ServarrTitleCommands $commands, LoggerInterface $logger, ?string $type = 'sonarr'): MediaManagerTitles
    {
        return new MediaManagerTitles(self::pathContexts($type), new MediaManagerTitleRescans(self::keyed($commands)), $logger);
    }

    /** The rename registry with Sonarr's and Radarr's port service. */
    public static function servarrRenamers(ServarrTitleCommands $commands): MediaManagerFileRenamers
    {
        return new MediaManagerFileRenamers(self::keyed($commands));
    }

    /** Sonarr's, Radarr's and Lidarr's title records over this processor, with the real language mapper. */
    public static function servarrRecords(ServarrProcessor $servarrProcessor): ServarrTitleRecords
    {
        return new ServarrTitleRecords($servarrProcessor, new ServarrLanguageMapper(new LanguageUtils()));
    }

    /**
     * Release edits routed to Sonarr's and Radarr's port service over this editor, with the real
     * payload builder. The router sends a file to it when its satellite row is Sonarr's or Radarr's.
     */
    public static function servarrReleases(ServarrReleaseEditor $editor, MediaManagerSatelliteRepository $satellites): MediaManagerReleases
    {
        return new MediaManagerReleases(
            new MediaManagerReleaseEditors(self::keyed(new ServarrReleaseEdits($editor, new ServarrReleasePayload()))),
            $satellites,
        );
    }

    /**
     * A satellite double that answers every media file with a Sonarr row, so the release router
     * sends each file to Sonarr's editor.
     */
    public static function sonarrRows(MediaManagerSatelliteRepository&Stub $satellites): MediaManagerSatelliteRepository
    {
        $satellites->method('findFileByMediaFileId')->willReturnCallback(
            static fn(int $id): MediaManagerFileRecord => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => $id, 'service' => 'sonarr'])),
        );

        return $satellites;
    }

    /** Sonarr's and Radarr's title commands over these processors. */
    public static function servarrCommands(
        ServarrProcessor           $servarrProcessor,
        ServarrCommandProcessor    $commandProcessor,
        ServarrFileRenameProcessor $fileRenameProcessor,
        ?\App\Connections\Servarr\Clients\SonarrManualImportClient $manualImport = null,
        ?\App\Connections\Servarr\Clients\ServarrNamingConfigClient $naming = null,
    ): ServarrTitleCommands {
        return new ServarrTitleCommands(
            $servarrProcessor,
            $commandProcessor,
            $fileRenameProcessor,
            $manualImport ?? (new \ReflectionClass(\App\Connections\Servarr\Clients\SonarrManualImportClient::class))->newInstanceWithoutConstructor(),
            new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
            $naming ?? (new \ReflectionClass(\App\Connections\Servarr\Clients\ServarrNamingConfigClient::class))->newInstanceWithoutConstructor(),
        );
    }
}
