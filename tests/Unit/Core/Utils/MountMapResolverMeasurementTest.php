<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Path measurement uses client mounts only on hosts that are not Windows. */
final class MountMapResolverMeasurementTest extends TestCase
{
    private function resolver(LoggerInterface $logger, MountMap $map, ?HostPlatform $platform = null): MountMapResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn($map);

        return new MountMapResolver($config, $logger, $platform);
    }

    /** @return iterable<string, array{string, int}> */
    public static function lengths(): iterable
    {
        yield 'empty' => ['', 0];
        yield 'ASCII' => ['Z:/title.mkv', 12];
        yield 'BMP' => ['語é', 2];
        yield 'supplementary' => ['語😀𝄞', 5];
    }

    #[DataProvider('lengths')]
    public function testUtf16Units(string $path, int $expected): void
    {
        self::assertSame($expected, MountMapResolver::utf16Length($path));
    }

    public function testWindowsUsesTheRealPathEvenWhenAMappingMatches(): void
    {
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');
        $resolver = $this->resolver($logger, new MountMap(['Z:' => 'C:/server']), HostPlatform::Windows);
        self::assertSame('C:/server/語😀.mkv', $resolver->clientPathForMeasurement('C:/server/語😀.mkv'));
        self::assertSame(17, $resolver->clientPathLength('C:/server/語😀.mkv'));
    }

    public function testEachOtherPlatformUsesTheMappedPath(): void
    {
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');
        foreach ([HostPlatform::Linux, HostPlatform::MacOs, HostPlatform::Other] as $platform) {
            $resolver = $this->resolver($logger, new MountMap(['Z:' => '/media', 'X:' => '/media/nested']), $platform);
            self::assertSame('X:\\語😀.mkv', $resolver->clientPathForMeasurement('/media/nested/語😀.mkv'));
            self::assertSame(10, $resolver->clientPathLength('/media/nested/語😀.mkv'));
        }
    }

    public function testAnUnmappedRootIsLoggedOnceWhileEachPathIsMeasured(): void
    {
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('debug')->with(self::stringContains('No client-mount mapping covers server root'));
        $resolver = $this->resolver($logger, new MountMap([]), HostPlatform::Linux);
        self::assertSame('/media/語😀.mkv', $resolver->clientPathForMeasurement('/media/語😀.mkv'));
        self::assertSame(14, $resolver->clientPathLength('/media/語😀.mkv'));
        self::assertSame(12, $resolver->clientPathLength('/media/b.mkv'));
        self::assertSame(14, $resolver->clientPathLength('/another/a.mkv'));
    }

    public function testTheDefaultPlatformIsTheCurrentHost(): void
    {
        $resolver = $this->resolver(self::createStub(LoggerInterface::class), new MountMap([]));
        self::assertSame(8, $resolver->clientPathLength('/abc.mkv'));
    }

    public function testTheMountMapIsReadAgainAfterAConfigurationChange(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturnOnConsecutiveCalls(new MountMap([]), new MountMap(['Z:' => '/media']), new MountMap(['Z:' => '/media']));
        $resolver = new MountMapResolver($config, self::createStub(LoggerInterface::class), HostPlatform::Linux);
        self::assertSame('/media/a.mkv', $resolver->clientPathForMeasurement('/media/a.mkv'));
        self::assertSame('Z:\\a.mkv', $resolver->clientPathForMeasurement('/media/a.mkv'));
    }
}
