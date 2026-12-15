<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;

use function DI\autowire;

use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A long-lived worker that read config.json before a person edited it by hand syncs what the file
 * holds now. The worker's registries keep the libraries and connections they parsed until a cache
 * version moves, and nothing moves one when a person edits the file, so a sync that read them
 * before it bumped their caches synced the worker's old parse and stamped the new file's signature,
 * which left the hand edit out of the database for good.
 */
final class HandEditedConfigSyncTest extends ControllerDatabaseTest
{
    protected function definitionOverrides(): array
    {
        $supervisor = self::createStub(BackgroundSupervisor::class);
        $supervisor->method('ensureRunning')->willReturn(Result::successWithArray([]));

        return [
            BackgroundSupervisor::class => $supervisor,
            LibraryRegistry::class => autowire(),
            ConnectionRegistry::class => autowire(),
        ];
    }

    public function testAWorkerThatReadTheFileBeforeAHandEditSyncsTheEdit(): void
    {
        $this->writeLibraries([$this->library('small', 'Small library', 'Library')]);
        $sync = $this->service(LibraryConfigSyncService::class);
        $first = $sync->syncFromConfigIfNeeded();
        self::assertTrue($first->isSuccess(), $first->getMessage());

        // The worker answers a request, which parses config.json into its registries.
        $cache = $this->service(VersionedCache::class);
        $cache->beginRequest();
        self::assertSame(['Small library'], array_map(static fn($library): string => $library->name, $this->service(LibraryRegistry::class)->getLibrariesAndWorkFolders()));

        // A person adds a library to config.json by hand, and the worker's next request syncs.
        $this->writeLibraries([$this->library('small', 'Small library', 'Library'), $this->library('added', 'Added by hand', 'Added')]);
        $cache->beginRequest();
        $synced = $sync->syncFromConfigIfNeeded();

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        $names = array_values($this->service(LibraryRepository::class)->loadNameMap());
        sort($names);
        self::assertSame(['Added by hand', 'Small library'], $names);
    }

    /** @return array<string, mixed> */
    private function library(string $id, string $name, string $folder): array
    {
        $path = $this->root . '/' . $folder;
        if (!is_dir($path)) {
            mkdir($path);
        }

        return ['id' => $id, 'name' => $name, 'paths' => [['path' => $path, 'media_type' => 'series', 'media_servers' => []]]];
    }

    /** @param list<array<string, mixed>> $libraries */
    private function writeLibraries(array $libraries): void
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['libraries'] = $libraries;
        file_put_contents($this->root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));
    }
}
