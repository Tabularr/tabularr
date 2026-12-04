<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Library\Extensions\FileTypeName;
use App\Library\Extensions\FileTypeService;
use App\Web\Repositories\FileExtensionCountRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\FileTypeCatalogProvider;
use PHPUnit\Framework\TestCase;

final class FileTypeCatalogProviderTest extends TestCase
{
    public function testTheCatalogOffersTheTypeOfEveryExtensionTabularrKnowsAndAFileWithNone(): void
    {
        $provider = new FileTypeCatalogProvider(self::files([]));
        $byValue = self::byValue($provider->supplied());

        self::assertSame(ValueCatalog::FileType, $provider->catalog());
        foreach (['mkv', 'mp4', 'flac', 'srt', 'jpg', 'nfo', 'torrent', 'iso', 'm3u'] as $extension) {
            self::assertArrayHasKey(FileTypeName::of($extension), $byValue, $extension);
        }
        self::assertSame(['mkv'], $byValue['MKV Video']->aliases, 'Typing the extension finds its type.');
        self::assertArrayHasKey(FileTypeName::NO_EXTENSION, $byValue);
        self::assertSame(count(FileTypeService::knownExtensions()) + 1, count($byValue));
    }

    public function testTheTypeOfAnExtensionOnlyTheLibraryHoldsIsOfferedAfterTheKnownOnes(): void
    {
        $provider = new FileTypeCatalogProvider(self::files([['extension' => 'bak', 'files' => 4], ['extension' => 'mkv', 'files' => 9]]));
        $values = array_map(static fn(CatalogEntry $entry): string => $entry->value, $provider->supplied());

        self::assertContains('BAK File', $values);
        self::assertSame('BAK File', $values[count($values) - 2], 'It comes after the known types and before File.');
        self::assertSame(FileTypeName::NO_EXTENSION, $values[count($values) - 1]);
    }

    public function testTheLibraryListsTheTypesOfItsFilesMostUsedFirst(): void
    {
        $provider = new FileTypeCatalogProvider(self::files([
            ['extension' => 'mkv', 'files' => 9],
            ['extension' => 'MKV', 'files' => 3],
            ['extension' => 'srt', 'files' => 5],
            ['extension' => 'bak', 'files' => 1],
        ]));

        self::assertSame(['MKV Video', 'SRT Subtitle', 'BAK File'], $provider->library()->getValue());
    }

    public function testAFailedExtensionReadIsTheLibraryResultAndLeavesTheKnownTypes(): void
    {
        $files = self::createStub(FileExtensionCountRepository::class);
        $files->method('extensions')->willReturn(Result::databaseFailure('locked'));
        $provider = new FileTypeCatalogProvider($files);

        self::assertTrue($provider->library()->isFailure());
        self::assertArrayHasKey('MKV Video', self::byValue($provider->supplied()));
    }

    /** @param list<array{extension: string, files: int}> $rows */
    private static function files(array $rows): FileExtensionCountRepository
    {
        $files = self::createStub(FileExtensionCountRepository::class);
        $files->method('extensions')->willReturn(Result::successWithArray($rows));

        return $files;
    }

    /**
     * @param list<CatalogEntry> $entries
     * @return array<string, CatalogEntry>
     */
    private static function byValue(array $entries): array
    {
        $byValue = [];
        foreach ($entries as $entry) {
            self::assertArrayNotHasKey($entry->value, $byValue, $entry->value . ' is offered twice.');
            $byValue[$entry->value] = $entry;
        }

        return $byValue;
    }
}
