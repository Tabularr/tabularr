<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Held;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;

use function DI\autowire;

use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The state a restore of another installation's database leaves: the tables hold the library
 * "Small library" with two live files, and config.json names "Mine" and a work folder instead.
 */
abstract class HeldLibrariesTestCase extends ControllerDatabaseTest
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

    /** Runs the sync every start runs, which the guard stops. */
    protected function holdTheRemoval(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->writeConfig($this->mine());

        $synced = $this->service(LibraryConfigSyncService::class)->syncFromConfigIfNeeded();

        self::assertTrue($synced->isNoOp(), $synced->getMessage());
        self::assertNotNull($this->held()->assessment()->getValue());
        self::assertSame(2, $this->liveFiles());
    }

    /** @return list<array<string, mixed>> the entries config.json has */
    protected function mine(): array
    {
        return [
            ['id' => 'mine', 'name' => 'Mine', 'paths' => [['path' => $this->folder('Mine'), 'media_type' => 'movie', 'read_only' => true, 'media_servers' => []]]],
            ['id' => 'mine-work', 'name' => 'Mine Work', 'kind' => 'work_folder', 'paths' => [['path' => $this->folder('MineWork'), 'media_type' => 'unknown', 'media_servers' => []]]],
        ];
    }

    /** @param list<array<string, mixed>> $libraries */
    protected function writeConfig(array $libraries): void
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['libraries'] = $libraries;
        $document['connections'] = ['plex' => ['name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'http://127.0.0.1:1', 'api_key' => 'key']];
        file_put_contents($this->root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> the ids config.json names, work folders included */
    protected function configIds(): array
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);

        return array_map(Cast::toString(...), array_column($document['libraries'], 'id'));
    }

    protected function folder(string $name): string
    {
        $path = $this->root . '/' . $name;
        if (!is_dir($path)) {
            mkdir($path);
        }

        return $path;
    }

    protected function liveFiles(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL');
    }

    /** @return list<string> */
    protected function libraryNames(): array
    {
        return array_values($this->service(LibraryRepository::class)->loadNameMap());
    }

    protected function held(): HeldConfigRemoval
    {
        return $this->service(HeldConfigRemoval::class);
    }
}
