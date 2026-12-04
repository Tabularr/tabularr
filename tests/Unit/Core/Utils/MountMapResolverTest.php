<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use PHPUnit\Framework\TestCase;

final class MountMapResolverTest extends TestCase
{
    private function resolver(LoggerInterface $logger): MountMapResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([
            'z:' => '/srv/library/media',
            'x:' => '/srv/library/downloads',
        ]));

        return new MountMapResolver($config, $logger);
    }

    public function testResolveForMatchAppliesMappingThenCanonicalises(): void
    {
        $resolver = $this->resolver(self::createStub(LoggerInterface::class));
        $this->assertSame('/srv/library/media/Show', $resolver->resolveForMatch('  z:\\Show\\  '));
        $this->assertSame('/media/tv', $resolver->resolveForMatch('/media/tv/'));
    }

    public function testMapUnixMountsToWindows(): void
    {
        $resolver = $this->resolver(self::createStub(LoggerInterface::class));
        $this->assertSame('Z:\\Show', $resolver->mapServerToClient('/srv/library/media/Show'));
    }

    public function testUnmappedClientPrefixIsLoggedAtDebug(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with($this->stringContains('No client-mount mapping configured for prefix "C:"'));

        // C: has no mapping → returned unchanged, and the miss is logged once.
        $this->assertSame('C:\\Users\\foo', $this->resolver($logger)->mapClientToServer('C:\\Users\\foo'));
    }

    public function testMappedDriveIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('debug');

        $this->assertSame('/srv/library/media/Show', $this->resolver($logger)->mapClientToServer('z:\\Show'));
    }
}
