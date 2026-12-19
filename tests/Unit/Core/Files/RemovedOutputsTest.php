<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\RemovedOutputs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a stop removed, named by what each removed thing is, with its singular or plural. */
final class RemovedOutputsTest extends TestCase
{
    /** @return iterable<string, array{int, int, string}> */
    public static function counts(): iterable
    {
        yield 'one file' => [1, 0, '1 output file'];
        yield 'two files' => [2, 0, '2 output files'];
        yield 'one folder of pictures' => [0, 1, '1 folder of pictures'];
        yield 'two folders of pictures' => [0, 2, '2 folders of pictures'];
        yield 'a file and a folder' => [1, 1, '1 output file and 1 folder of pictures'];
        yield 'files and folders' => [3, 2, '3 output files and 2 folders of pictures'];
    }

    #[DataProvider('counts')]
    public function testItNamesEachThingItRemoved(int $files, int $folders, string $phrase): void
    {
        $removed = new RemovedOutputs(files: $files, pictureFolders: $folders);

        self::assertSame($phrase, $removed->phrase());
        self::assertSame($files + $folders, $removed->count());
    }

    public function testNothingRemovedCountsNothing(): void
    {
        self::assertSame(0, new RemovedOutputs()->count());
    }
}
