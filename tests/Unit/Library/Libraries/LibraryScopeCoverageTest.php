<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Library\Libraries\LibraryScopeCoverage;
use PHPUnit\Framework\TestCase;

/** A library is covered when every one of its paths lies at or under a scope folder. */
final class LibraryScopeCoverageTest extends TestCase
{
    public function testALibraryIsCoveredOnlyWhenEveryPathLiesUnderTheScope(): void
    {
        $libraries = [
            7 => ['id' => 7, 'paths' => [['path' => '/m/Movies'], ['path' => '/n/Movies']]],
            8 => ['id' => 8, 'paths' => [['path' => '/s']]],
            9 => ['id' => 9, 'paths' => []],
        ];

        self::assertSame([7 => true, 8 => true], LibraryScopeCoverage::covered($libraries, null), 'no scope covers every library with a path');
        self::assertSame([8 => true], LibraryScopeCoverage::covered($libraries, ['/m', '/s']), 'library 7 has a path outside the scope');
        self::assertSame([7 => true], LibraryScopeCoverage::covered($libraries, ['/m/Movies', '/n']));
        self::assertSame([], LibraryScopeCoverage::covered($libraries, ['/s/Show']), 'a folder inside a library does not cover it');
    }

    /** A library a folder touches has a path that is the folder, lies inside it, or holds it. */
    public function testALibraryIsTouchedByAFolderOnAnyOfItsPaths(): void
    {
        $libraries = [
            7 => ['id' => 7, 'paths' => [['path' => '/m/Movies'], ['path' => '/n/Movies']]],
            8 => ['id' => 8, 'paths' => [['path' => '/s']]],
        ];

        self::assertSame([7 => true], LibraryScopeCoverage::touched($libraries, ['/n/Movies/Inside']), 'a folder inside one of its paths');
        self::assertSame([7 => true, 8 => true], LibraryScopeCoverage::touched($libraries, ['/m', '/s/Inside']), 'a folder that holds one path and a folder inside the other');
        self::assertSame([], LibraryScopeCoverage::touched($libraries, ['/m/Shows']));
        self::assertSame([], LibraryScopeCoverage::touched($libraries, []));
    }
}
