<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\DifferingFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the part of a folder's path that tells a title from the same one elsewhere. */
final class DifferingFolderTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, string}> */
    public static function folders(): iterable
    {
        yield 'another library' => ['/media/Movies/The X (2001)', ['/media/Movies 4K/The X (2001)'], 'Movies'];
        yield 'another folder of one library' => ['/media/Movies/The X (2001) 4K', ['/media/Movies/The X (2001)'], 'The X (2001) 4K'];
        yield 'two parts' => ['/a/one/two/X', ['/a/three/X'], 'one/two'];
        yield 'three folders' => ['/a/HD/Movies/X', ['/a/4K/Movies/X', '/a/HD/Films/X'], 'HD/Movies'];
        yield 'another inside it' => ['/m/X', ['/m/X/X'], 'X'];
        yield 'a share path' => ['//nas/Movies/X', ['//nas2/Movies/X'], 'nas'];
        yield 'a Windows path' => ['C:\\Movies\\X', ['D:\\Movies\\X'], 'C:'];
        yield 'none elsewhere' => ['/m/X', [], ''];
        yield 'itself alone' => ['/m/X', ['/m/X/'], ''];
    }

    /** @param list<string> $others */
    #[DataProvider('folders')]
    public function testThePartThatDiffersIsNamed(string $path, array $others, string $expected): void
    {
        self::assertSame($expected, DifferingFolder::of($path, $others));
    }
}
