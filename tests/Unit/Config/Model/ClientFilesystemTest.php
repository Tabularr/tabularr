<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\ClientFilesystem;
use PHPUnit\Framework\TestCase;

/** Verifies the declared client filesystem syntax independently of the host. */
final class ClientFilesystemTest extends TestCase
{
    public function testEachFilesystemKeepsItsRootSyntaxCaseAndSeparators(): void
    {
        self::assertSame('Z:/Media', ClientFilesystem::Windows->normalizeRoot('z:\\Media\\'));
        self::assertSame('/mnt/media', ClientFilesystem::Posix->normalizeRoot('/mnt/media/'));
        foreach (['Z:', 'Z:/Media', '//nas/media'] as $root) {
            self::assertTrue(ClientFilesystem::Windows->acceptsRoot($root));
        }
        foreach (['z:', 'relative', '/mnt/media', '//nas'] as $root) {
            self::assertFalse(ClientFilesystem::Windows->acceptsRoot($root));
        }
        self::assertTrue(ClientFilesystem::Posix->acceptsRoot('/mnt/media'));
        self::assertFalse(ClientFilesystem::Posix->acceptsRoot('//nas/media'));
        self::assertFalse(ClientFilesystem::Posix->acceptsRoot('relative'));
        self::assertSame('z:/media', ClientFilesystem::Windows->comparisonKey('Z:/Media'));
        self::assertSame('/Media', ClientFilesystem::Posix->comparisonKey('/Media'));
        self::assertSame('Z:\\Media', ClientFilesystem::Windows->display('Z:/Media'));
        self::assertSame('/Media', ClientFilesystem::Posix->display('/Media'));
        self::assertSame('\\', ClientFilesystem::Windows->separator());
        self::assertSame('/', ClientFilesystem::Posix->separator());
    }
}
