<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Connections\Registry\ConnectionRole;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\MediaManagerQuickSyncRunner;
use App\Library\Scanner\NewTitleReads;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\Library\Services\LiveFileRegistrar;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A title folder is read as a library scan reads a title it finds: every file the scan's file
 * search finds in the folder is added first, because Sonarr imports the files of a series one by
 * one and a run is handed only the first, then the media manager's quick sync of the folder, because
 * the providers match by the ids it gives, then, for a title no scan has read, each metadata
 * provider's pass over the titles a scan found, inside the folder alone.
 */
final class NewTitleReadsTest extends TestCase
{
    private const string FOLDER = '/media/Series/Some Show';

    /** @var list<string> */
    private array $asked = [];

    #[DataProvider('providersRead')]
    public function testTheFolderIsReadAsAScanReadsATitleItFinds(bool $providers): void
    {
        $this->reads()->read(self::FOLDER, $providers);

        self::assertSame([
            'walk ' . self::FOLDER,
            'register ' . self::FOLDER . '/Season 02/S02E01.mkv in ' . self::FOLDER,
            'register ' . self::FOLDER . '/Season 02/S02E02.mkv in ' . self::FOLDER,
            'register ' . self::FOLDER . '/Season 02/S02E03.mkv in ' . self::FOLDER,
            'media managers ' . self::FOLDER,
            ...($providers ? array_map(static fn(string $type): string => $type . ' changed ' . self::FOLDER . ' fenced to ' . self::FOLDER, ConnectionRole::MetadataProvider->types()) : []),
        ], $this->asked);
    }

    /** @return iterable<string, array{bool}> */
    public static function providersRead(): iterable
    {
        yield 'a title no scan has read' => [true];
        yield 'a title a scan has read' => [false];
    }

    private function reads(): NewTitleReads
    {
        $walked = [];
        $search = self::createStub(FileSearch::class);
        $search->method('searchScope')->willReturnCallback(function (array $directories) use (&$walked): void {
            $this->asked[] = 'walk ' . implode(',', array_filter($directories, is_string(...)));
            $walked = array_map(static fn(int $episode): string => self::FOLDER . '/Season 02/S02E0' . $episode . '.mkv', [1, 2, 3]);
        });
        $search->method('getFiles')->willReturnCallback(static function () use (&$walked): array {
            return $walked;
        });
        $search->method('clear')->willReturnCallback(static function () use (&$walked): void {
            $walked = [];
        });
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(function (string $file, string $titlePath): array {
            $this->asked[] = 'register ' . $file . ' in ' . $titlePath;

            return [];
        });
        $managers = self::createStub(MediaManagerQuickSyncRunner::class);
        $managers->method('run')->willReturnCallback(function (?string $folder): void {
            $this->asked[] = 'media managers ' . $folder;
        });
        $providers = self::createStub(MetadataProviderScanPhases::class);
        $providers->method('run')->willReturnCallback(function (string $type, MetadataProviderPassKind $kind, ScanPaths $paths, ScanFence $fence): array {
            $this->asked[] = $type . ' ' . $kind->value . ' ' . implode(',', $paths->paths) . ' fenced to ' . implode(',', $fence->paths() ?? ['everything']);

            return [];
        });

        return new NewTitleReads($search, $registrar, $managers, $providers);
    }
}
