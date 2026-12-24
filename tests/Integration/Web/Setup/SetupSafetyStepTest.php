<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerIdentityRefresh;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInventory;
use App\Web\Controllers\SetupController;
use App\Web\Setup\SetupSafetyStep;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The Safety step reads Library Access, Tasks Outside Libraries, Trash Directory, the media
 * tools and the media servers' Scan Requests from the settings of a disposable install.
 *
 * The tool probe looks at made-up paths and a trusting identity check, so no tool runs.
 */
final class SetupSafetyStepTest extends SettingsControllerFixture
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = [];
        foreach (['ffmpeg', 'ffprobe', 'mediainfo', 'mkvmerge', 'mkvextract', 'mkvpropedit'] as $tool) {
            $paths[$tool] = $this->root . '/missing/' . $tool . '.exe';
        }
        $this->replace(ToolInventory::class, new ToolInventory(
            new ToolDownloadCatalog(),
            ToolAvailabilityFactory::configured($paths),
            resultHandler: new ResultHandler(new SpyLogger()),
        ));
    }

    public function testAFreshInstallStartsReadOnlyWithMediaInfoAndFfmpegCheckedOnTheFirstRun(): void
    {
        $view = $this->service(SetupSafetyStep::class)->view(true);

        self::assertTrue($view['readOnly']);
        self::assertSame(['Read Only', 'Read and Write'], array_column($view['access'], 'label'));
        self::assertSame([true, false], array_column($view['access'], 'checked'));
        self::assertSame(['Refused', 'Allowed'], array_column($view['outside'], 'label'));
        self::assertSame(['Automatic' => true, 'Wait When Unsure' => false, 'Always Wait' => false], array_column($view['finishedOutput'], 'checked', 'label'));
        self::assertSame(['mediainfo', 'ffmpeg', 'mkvtoolnix'], array_column($view['tools'], 'package'));
        self::assertSame([false, false, false], array_column($view['tools'], 'installed'));
        self::assertSame([true, true, false], array_column($view['tools'], 'checked'));
        self::assertSame([false, false, true], array_column($view['tools'], 'followsAccess'));
        self::assertSame(
            [true, false, false],
            array_map(static fn(string $use): bool => $use === '', array_column($view['tools'], 'readOnlyUse')),
            'Read Only plays and checks files with FFmpeg and reads MKV files with MKVToolNix.',
        );
        self::assertSame(['5.07 MB', '34.97 MB', '30.26 MB'], array_column($view['tools'], 'size'));
        self::assertSame(HostPlatform::current()->isWindows(), $view['installable']);
        self::assertSame($view['installable'], $view['instruction'] === null);
    }

    public function testReadAndWriteChecksEveryMissingToolOnTheFirstRunAndNoneWhenOpenedAgain(): void
    {
        $this->changeConfig(static function (array $document): array {
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $global['library_read_only'] = false;
            $global['tasks_outside_libraries'] = true;
            $document['global_config'] = $global;

            return $document;
        });

        $first = $this->service(SetupSafetyStep::class)->view(true);
        $again = $this->service(SetupSafetyStep::class)->view(false);

        self::assertFalse($first['readOnly']);
        self::assertSame([false, true], array_column($first['access'], 'checked'));
        self::assertSame([false, true], array_column($first['outside'], 'checked'));
        self::assertSame([true, true, true], array_column($first['tools'], 'checked'));
        self::assertSame([false, false, false], array_column($again['tools'], 'checked'));
    }

    public function testAMissingToolIsLookedForAgainOnlyWhereThePackageManagerInstallsIt(): void
    {
        $cache = $this->service(VersionedCache::class);
        $loads = 0;
        $probe = static function () use (&$loads): int {
            return ++$loads;
        };
        $cache->get(CacheNamespace::CONFIG_GLOBAL, 'setup-safety-probe', $probe);

        $this->service(SetupSafetyStep::class)->view(true);
        $cache->get(CacheNamespace::CONFIG_GLOBAL, 'setup-safety-probe', $probe);

        // The installer downloads builds on Windows alone, where its own task drops the answer.
        self::assertSame(HostPlatform::current()->isWindows() ? 1 : 2, $loads);
    }

    public function testTheTrashFolderIsTheTrashPagesValue(): void
    {
        $folder = $this->root . '/trash_dir';

        self::assertSame($folder, $this->service(SetupSafetyStep::class)->view(true)['trashDir']);
    }

    public function testReadOnlyOffersScanRequestsOnEachEnabledMediaServerAtOff(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid',
                    'port' => 32400, 'ssl' => true, 'base_url' => '/plex', 'api_key' => 'plex-secret', 'web_url' => '', 'scan_requests' => 'off'],
                ['id' => 'jellyfin', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'enabled' => true, 'address' => 'jellyfin.invalid',
                    'port' => 8096, 'ssl' => false, 'base_url' => '', 'api_key' => 'jf-secret', 'scan_requests' => 'all'],
                ['id' => 'emby', 'name' => 'Emby', 'type' => 'emby', 'enabled' => false, 'address' => 'emby.invalid',
                    'port' => 8096, 'ssl' => false, 'base_url' => '', 'api_key' => 'emby-secret', 'scan_requests' => 'off'],
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'sonarr.invalid',
                    'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'sonarr-secret', 'scan_requests' => 'off'],
            ];

            return $document;
        });

        $servers = $this->service(SetupSafetyStep::class)->view(true)['scanRequestServers'];

        self::assertSame([['id' => 'plex', 'name' => 'Plex']], $servers);
    }

    /** The save writes Scan Requests alone, so an edit another tab made to the server stays. */
    public function testSavingScanRequestsKeepsTheRestOfTheServerAsAnotherTabLeftIt(): void
    {
        // The server is asked for its identity after a save, which no test may do.
        $this->replace(MediaServerIdentityRefresh::class, self::createStub(MediaServerIdentityRefresh::class));
        $plex = ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'moved.invalid',
            'port' => 32401, 'ssl' => true, 'base_url' => '/plex', 'api_key' => 'plex-secret', 'web_url' => 'https://plex.invalid', 'scan_requests' => 'off',
            'path_mappings' => [['remote' => '/data', 'local' => '/media']]];
        $sonarr = ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'sonarr.invalid',
            'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'sonarr-secret'];
        $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => [$plex, $sonarr]]);
        $before = $this->service(ConnectionRegistry::class)->getConnection('plex')?->toArray();

        $response = $this->service(SetupController::class)->saveScanRequests($this->post('/setup/safety/scan-requests', ['id' => 'plex']));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->changeConfig(static fn(array $document): array => $document);
        self::assertNotNull($before);
        self::assertSame([...$before, 'scan_requests' => 'app'], $this->service(ConnectionRegistry::class)->getConnection('plex')?->toArray());
        self::assertSame('sonarr-secret', $this->service(ConnectionRegistry::class)->getConnection('sonarr')?->apiKey);
    }

    public function testAServerThatNeedsNoScanRequestChangeIsNotWritten(): void
    {
        $server = ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid',
            'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'plex-secret', 'scan_requests' => 'all'];
        foreach ([$server, ['enabled' => false, 'scan_requests' => 'off'] + $server] as $stored) {
            $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => [$stored]]);
            $file = (string) file_get_contents($this->root . '/config.json');

            foreach (['plex', 'gone'] as $id) {
                self::assertSame(200, $this->service(SetupController::class)->saveScanRequests($this->post('/setup/safety/scan-requests', ['id' => $id]))->getStatusCode());
            }

            self::assertSame($file, (string) file_get_contents($this->root . '/config.json'));
        }
    }

    public function testReadAndWriteAlreadyStoredOffersNoScanRequestChange(): void
    {
        $this->changeConfig(static function (array $document): array {
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $global['library_read_only'] = false;
            $document['global_config'] = $global;
            $document['connections'] = [
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid',
                    'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'plex-secret', 'scan_requests' => 'off'],
            ];

            return $document;
        });

        self::assertSame([], $this->service(SetupSafetyStep::class)->view(false)['scanRequestServers']);
    }
}
