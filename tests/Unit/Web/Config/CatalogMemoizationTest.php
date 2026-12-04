<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The column and filter catalogs hold their built answer in a `static …Memo` for the
 * life of the process. Which under FrankenPHP worker mode means across every request
 * that worker ever serves.
 *
 * {@see \Tests\PHPStan\Rules\ConstantFoldedCatalogMustStayPureRule} guards the input side
 * (nothing in those classes may read the request, the clock, config or the environment).
 * This guards the output side: a caller that mutates what it was handed must not be able
 * to corrupt what the next caller gets. PHP arrays are copy-on-write, so this holds today
 * But "today" is a property of the return type, and switching any of these to return by
 * reference, or to hand back an object, would break it silently and only under load.
 */
final class CatalogMemoizationTest extends TestCase
{
    public function testMutatingTheReturnedColumnCatalogDoesNotAffectTheNextCaller(): void
    {
        $first = MediaColumnReferenceCatalog::columns();
        self::assertArrayHasKey('file.filename', $first);

        unset($first['file.filename']);
        $first['injected.key'] = ['key' => 'injected.key'];

        $second = MediaColumnReferenceCatalog::columns();
        self::assertArrayHasKey('file.filename', $second, 'a caller deleted a column for everyone else');
        self::assertArrayNotHasKey('injected.key', $second, 'a caller injected a column for everyone else');
    }

    public function testRepeatedCallsReturnTheSameCatalog(): void
    {
        self::assertSame(
            MediaColumnReferenceCatalog::columns(),
            MediaColumnReferenceCatalog::columns(),
        );
        self::assertSame(
            MediaColumnReferenceCatalog::sqlSelectExpressions(),
            MediaColumnReferenceCatalog::sqlSelectExpressions(),
        );
        self::assertSame(
            MediaColumnReferenceCatalog::groupedBuilderOptions(),
            MediaColumnReferenceCatalog::groupedBuilderOptions(),
        );
        self::assertSame(
            MediaTableMetadata::filterFields(),
            MediaTableMetadata::filterFields(),
        );
    }

    public function testMutatingTheReturnedBuilderOptionsDoesNotAffectTheNextCaller(): void
    {
        $first = MediaColumnReferenceCatalog::groupedBuilderOptions();
        self::assertNotEmpty($first);

        $expected = count($first);
        array_pop($first);

        self::assertCount($expected, MediaColumnReferenceCatalog::groupedBuilderOptions());
    }

    public function testMutatingTheReturnedFilterCatalogDoesNotAffectTheNextCaller(): void
    {
        // filterFields() derives from the memoized master catalog; a shallow copy of a
        // nested array is still a copy, so dropping a group must not persist.
        $first = MediaTableMetadata::filterFields();
        self::assertArrayHasKey('file.filename', $first);

        unset($first['file.filename']);

        self::assertArrayHasKey('file.filename', MediaTableMetadata::filterFields());
    }

    /**
     * A second call returns the memo instead of rebuilding. The sentinel proves it:
     * a rebuild would return the real catalog rather than the planted value.
     */
    #[DataProvider('memoizedFilterCatalogs')]
    public function testTheFilterCatalogIsComputedOncePerProcess(string $method, string $memo): void
    {
        $property = new ReflectionProperty(MediaTableMetadata::class, $memo);
        $property->setValue(null, null);

        $built = MediaTableMetadata::{$method}();
        self::assertNotEmpty($built);
        self::assertSame($built, $property->getValue(), 'the first call stores what it returns');

        $sentinel = ['sentinel' => ['key' => 'sentinel']];
        $property->setValue(null, $sentinel);
        try {
            self::assertSame($sentinel, MediaTableMetadata::{$method}(), 'the second call rebuilt the catalog');
        } finally {
            $property->setValue(null, null);
        }
        self::assertSame($built, MediaTableMetadata::{$method}());
    }

    /** @return array<string, array{string, string}> */
    public static function memoizedFilterCatalogs(): array
    {
        return [
            'filterFields'         => ['filterFields', 'filterFieldsMemo'],
            'filterBuilderCatalog' => ['filterBuilderCatalog', 'filterBuilderCatalogMemo'],
        ];
    }

    public function testMutatingTheReturnedBuilderCatalogDoesNotAffectTheNextCaller(): void
    {
        $first = MediaTableMetadata::filterBuilderCatalog();
        self::assertNotEmpty($first);

        $expected = count($first);
        $first[0]['fields'] = [];
        array_pop($first);

        $second = MediaTableMetadata::filterBuilderCatalog();
        self::assertCount($expected, $second);
        self::assertNotEmpty($second[0]['fields']);
    }
}
