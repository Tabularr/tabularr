<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Held;

use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Core\Models\Result;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\WorkFolderService;
use App\Web\Setup\SetupLibraryCreation;
use App\Web\Setup\SetupSchedules;
use PHPUnit\Framework\Attributes\DataProvider;

/** Every write of the libraries is refused while the Bulk Delete Guard holds a removal of libraries. */
final class HeldLibraryWritesTest extends HeldLibrariesTestCase
{
    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        foreach (['a work folder', 'a removed work folder', 'libraries of guided setup', 'a media server on paths', 'monitoring of guided setup', 'an imported library', 'a save on the Libraries page', 'a location move'] as $write) {
            yield $write => [$write];
        }
    }

    #[DataProvider('writes')]
    public function testAWriteIsRefusedWhileARemovalIsHeld(string $write): void
    {
        $this->holdTheRemoval();
        $config = (string) file_get_contents($this->root . '/config.json');

        $result = $this->write($write);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString(SettingsPath::Status->value, $result->getMessage());
        self::assertSame(2, $this->liveFiles(), 'The held library keeps its files.');
        self::assertSame(['Small library'], $this->libraryNames());
        self::assertSame($config, (string) file_get_contents($this->root . '/config.json'));
        self::assertNotNull($this->held()->assessment()->getValue(), 'The removal stays held.');
    }

    /** A move stamps config.json as synced, so a removal no start has met is held by the move itself. */
    public function testALocationMoveHoldsARemovalNoStartHasMet(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->writeConfig($this->mine());
        self::assertNull($this->held()->assessment()->getValue());

        $moved = $this->write('a location move');

        self::assertTrue($moved->isFailure());
        self::assertStringContainsString(SettingsPath::Status->value, $moved->getMessage());
        self::assertNotNull($this->held()->assessment()->getValue());
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['mine', 'mine-work'], $this->configIds());
    }

    /**
     * A removal of a work folder is refused before its purge is queued, because the path the
     * purge needs is refused while a removal is held, so none of its rows are purged.
     */
    public function testARefusedRemovalOfAWorkFolderPurgesNothing(): void
    {
        $this->holdTheRemoval();
        $this->seedFile(90, 1, $this->folder('MineWork') . '/title/file.mkv');

        self::assertTrue($this->service(WorkFolderService::class)->removalPath('mine-work')->isFailure());

        self::assertSame(3, $this->liveFiles());
    }

    /** @return Result<mixed> */
    private function write(string $write): Result
    {
        $sync = $this->service(LibraryConfigSyncService::class);

        return match ($write) {
            'a work folder' => $this->service(WorkFolderService::class)->create([$this->folder('Work')]),
            'a removed work folder' => $this->service(WorkFolderService::class)->forget('mine-work'),
            'libraries of guided setup' => $this->service(SetupLibraryCreation::class)->create([['name' => 'New', 'paths' => [['key' => 'new', 'folder' => $this->folder('New'), 'local' => $this->folder('New'), 'media_type' => 'movie']]]], []),
            'a media server on paths' => $sync->addMediaServerToPaths('plex', [$this->root . '/Mine']),
            'monitoring of guided setup' => $this->service(SetupSchedules::class)->save(['watch_folders' => '1']),
            'an imported library' => $this->import(),
            'a save on the Libraries page' => $sync->saveLibraries([['config_key' => 'small', 'name' => 'Small library', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series']]]]),
            'a location move' => $this->service(MediaLocationMover::class)->move(MediaLocationMove::fromInput($this->libraryPath, $this->folder('Moved'))->getValue()),
            default => self::fail('No write ' . $write),
        };
    }

    /** @return Result<mixed> */
    private function import(): Result
    {
        $skipped = [];

        return $this->service(ConfigBundleSection::class)->import(['connections' => [['id' => 'sent', 'name' => 'Sent', 'type' => 'sonarr', 'address' => '127.0.0.1', 'port' => 2]], 'libraries' => [['id' => 'sent', 'name' => 'Sent', 'paths' => [['path' => $this->folder('Sent'), 'media_type' => 'movie']]]]], $skipped);
    }
}
