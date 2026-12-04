<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * A Mac's on-disk key folds case and composes Unicode, because the default APFS volume finds a
 * name in any case and either form, measured on macOS 27.
 */
final class PathNormalizerMacOsTest extends TestCase
{
    public function testTwoCasesOfOneNameAreOneFileOnAMac(): void
    {
        self::assertSame(
            PathNormalizer::onDiskKey('/Users/media/Movies/Heat.mkv', HostPlatform::MacOs),
            PathNormalizer::onDiskKey('/users/media/movies/HEAT.mkv', HostPlatform::MacOs),
        );
    }

    public function testTheComposedAndDecomposedFormsAreOneFileOnAMac(): void
    {
        $composed = "/Users/media/Movies/Caf\u{e9}";
        $decomposed = "/Users/media/Movies/Cafe\u{301}";

        self::assertSame(PathNormalizer::onDiskKey($composed, HostPlatform::MacOs), PathNormalizer::onDiskKey($decomposed, HostPlatform::MacOs));
    }

    public function testLinuxStillComparesBytes(): void
    {
        self::assertNotSame(PathNormalizer::onDiskKey('/media/Heat.mkv', HostPlatform::Linux), PathNormalizer::onDiskKey('/media/heat.mkv', HostPlatform::Linux));
        self::assertNotSame(PathNormalizer::onDiskKey("/media/Caf\u{e9}", HostPlatform::Linux), PathNormalizer::onDiskKey("/media/Cafe\u{301}", HostPlatform::Linux));
        self::assertNotSame(PathNormalizer::onDiskKey("C:/Caf\u{e9}", HostPlatform::Windows), PathNormalizer::onDiskKey("C:/Cafe\u{301}", HostPlatform::Windows));
    }
}
