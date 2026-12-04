<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\LibraryIds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LibraryIdsTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, string}> */
    public static function names(): iterable
    {
        yield 'a free name' => ['Kids Movies', ['movies'], 'kids-movies'];
        yield 'a taken name gets 2' => ['Movies', ['movies'], 'movies-2'];
        yield 'the next free number' => ['Movies', ['movies', 'movies-2', 'movies-3'], 'movies-4'];
        yield 'no letter or digit' => ['!!!', [], 'library'];
        yield 'no letter or digit, taken' => ['', ['library'], 'library-2'];
    }

    /** @param list<string> $taken */
    #[DataProvider('names')]
    public function testFromNameMakesAnIdNoLibraryHas(string $name, array $taken, string $id): void
    {
        self::assertSame($id, LibraryIds::fromName($name, $taken));
    }
}
