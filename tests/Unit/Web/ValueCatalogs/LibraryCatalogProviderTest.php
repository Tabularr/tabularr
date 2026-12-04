<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\References\ReferenceDirectory;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LibraryCatalogProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;

final class LibraryCatalogProviderTest extends TestCase
{
    public function testTheEntriesAreTheLibrariesByNameValuedByTheirIds(): void
    {
        $provider = new LibraryCatalogProvider(
            ReferenceDirectories::holding([RowReference::Library->value => [
                ['id' => 4, 'key' => 'movies', 'name' => 'Movies'],
                ['id' => 2, 'key' => '1984', 'name' => '1984'],
            ]]),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        self::assertSame(ValueCatalog::Library, $provider->catalog());
        self::assertSame([
            ['value' => '4', 'label' => 'Movies', 'aliases' => []],
            ['value' => '2', 'label' => '1984', 'aliases' => []],
        ], array_map(static fn(CatalogEntry $entry): array => $entry->toArray(), $provider->supplied()));
        self::assertNull($provider->library());
    }

    public function testAFailedReadOffersNothing(): void
    {
        $references = self::createStub(ReferenceDirectory::class);
        $references->method('index')->willReturn(Result::databaseFailure('locked'));

        self::assertSame([], (new LibraryCatalogProvider($references, new ResultHandler(self::createStub(LoggerInterface::class))))->supplied());
    }
}
