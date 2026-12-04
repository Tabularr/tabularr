<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPUnit\Framework\TestCase;
use Tests\PHPStan\Rules\SourceTree;

final class SourceTreeTest extends TestCase
{
    public function testAFileUnderTheSourceFolderGetsItsPathBelowIt(): void
    {
        self::assertSame('Web/Views/layout.php', SourceTree::relativePath('/repo/src/Web/Views/layout.php', '/repo'));
    }

    public function testAFileOutsideTheSourceFolderIsNull(): void
    {
        self::assertNull(SourceTree::relativePath('/repo/tests/Unit/FooTest.php', '/repo'));
        self::assertNull(SourceTree::relativePath('/repo/srcs/Foo.php', '/repo'));
    }

    public function testACheckoutInsideAFolderNamedSrcPutsOnlyItsSourceFolderInScope(): void
    {
        self::assertNull(SourceTree::relativePath('/home/me/src/repo/tests/Unit/FooTest.php', '/home/me/src/repo'));
        self::assertSame('Foo.php', SourceTree::relativePath('/home/me/src/repo/src/Foo.php', '/home/me/src/repo'));
    }

    public function testWindowsSeparatorsAreNormalized(): void
    {
        self::assertSame('Core/Result.php', SourceTree::relativePath('C:\\repo\\src\\Core\\Result.php', 'C:/repo'));
    }

    public function testTheDefaultRootIsThisRepository(): void
    {
        self::assertSame('Core/AppVersion.php', SourceTree::relativePath((string) realpath(__DIR__ . '/../../../src/Core/AppVersion.php')));
        self::assertDirectoryExists(SourceTree::repositoryRoot() . '/' . SourceTree::DIRECTORY);
    }
}
