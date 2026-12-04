<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FilesystemLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Link detection covers junctions whose PHP type is unknown. */
final class FilesystemLinkTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    #[DataProvider('directoryLinkKinds')]
    public function testRecognizesADirectoryLink(string $kind): void
    {
        $root = $this->createTemporaryDirectory('filesystem-link');
        mkdir($root . '/target');
        $this->createDirectoryLink($kind, $root . '/target', $root . '/link');

        self::assertTrue(FilesystemLink::isLink($root . '/link'));
        self::assertFalse(FilesystemLink::isLink($root . '/target'));
    }

    public function testOrdinaryAndMissingFilesAreNotLinks(): void
    {
        $root = $this->createTemporaryDirectory('filesystem-link');
        file_put_contents($root . '/file', 'x');

        self::assertFalse(FilesystemLink::isLink($root . '/file'));
        self::assertFalse(FilesystemLink::isLink($root . '/missing'));
    }
}
