<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileExtension;
use App\Core\Files\TrashDirectoryNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrashDirectoryNamesTest extends TestCase
{
    #[DataProvider('segments')]
    public function testSegmentMatching(string $path, bool $inside, bool $directory): void
    {
        self::assertSame($inside, TrashDirectoryNames::isInsideTrash($path));
        self::assertSame($directory, TrashDirectoryNames::isTrashDirectory($path));
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function segments(): array
    {
        return [
            'nested' => ['/media/.trash/Show/a.mkv', true, false],
            'directory' => ['/media/.trash/', true, true],
            'windows' => ['D:\\Media\\.trash\\Show\\a.mkv', true, false],
            'windows directory' => ['D:\\Media\\.trash\\', true, true],
            'prefix' => ['/media/.trash-old/a.mkv', false, false],
            'filename' => ['/media/a.trash', false, false],
        ];
    }

    public function testSuffixAndExtension(): void
    {
        self::assertSame('a.MKV.trashed', TrashDirectoryNames::withSuffix('a.MKV'));
        self::assertSame('a.MKV.trashed', TrashDirectoryNames::withSuffix('a.MKV.trashed'));
        self::assertSame('a.MKV', TrashDirectoryNames::withoutSuffix('a.MKV.trashed'));
        self::assertSame('a.MKV.TRASHED', TrashDirectoryNames::withoutSuffix('a.MKV.TRASHED'));
        self::assertSame('mkv', strtolower(FileExtension::of('a.MKV.trashed')));
        self::assertSame('srt', strtolower(FileExtension::of('a.srt')));
        self::assertSame('', strtolower(FileExtension::of('README.trashed')));
        self::assertSame('a.trashed', TrashDirectoryNames::withoutSuffix('a.trashed.trashed'));
    }
}
