<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Web\Presenters\PathDisplay;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see PathDisplay}. The `ui.path_display` authority that decides whether a
 * path is shown as stored (server form) or rewritten through the client-mount map.
 *
 * The behavior that matters most here is the *identity* cases: server mode, an empty
 * map, and a path under no mapped mount must all return the input untouched, because
 * every view calls this unconditionally and relies on it being a no-op otherwise.
 */
final class PathDisplayTest extends TestCase
{
    /**
     * @param array<string, string> $mounts
     */
    private function pathDisplay(string $mode, array $mounts = ['z:' => '/srv/library/media']): PathDisplay
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($mounts));
        // Not every test reaches display()/isClientMode(), so the key is checked on
        // each call instead of the call itself being required.
        $config->method('settingString')->willReturnCallback(
            static function (string $key) use ($mode): string {
                self::assertSame('ui.path_display', $key);

                return $mode;
            },
        );

        return new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }

    public function testServerModeReturnsThePathUnchanged(): void
    {
        $display = $this->pathDisplay('server');

        self::assertSame('/srv/library/media/Movies/X', $display->display('/srv/library/media/Movies/X'));
        self::assertFalse($display->isClientMode());
    }

    public function testClientModeRewritesTheMountRootToItsPrefix(): void
    {
        $display = $this->pathDisplay('client');

        self::assertSame('Z:\\Movies\\X', $display->display('/srv/library/media/Movies/X'));
        self::assertTrue($display->isClientMode());
    }

    public function testClientFormUsesTheConfiguredNativeSeparator(): void
    {
        self::assertSame('Z:\\A\\B', $this->pathDisplay('client')->display('/srv/library/media/A/B'));
        self::assertSame('\\', $this->pathDisplay('client')->clientSeparator());
    }

    public function testPathOutsideEveryMountIsUnchangedInClientMode(): void
    {
        self::assertSame('/srv/other/X', $this->pathDisplay('client')->display('/srv/other/X'));
    }

    public function testEmptyMountMapMakesClientModeAnIdentity(): void
    {
        $display = $this->pathDisplay('client', []);

        self::assertSame('/srv/library/media/Movies/X', $display->display('/srv/library/media/Movies/X'));
    }

    public function testEmptyPathIsReturnedAsIs(): void
    {
        self::assertSame('', $this->pathDisplay('client')->display(''));
    }

    public function testClientMountForReportsThePrefixAndItsServerRoot(): void
    {
        self::assertSame(
            ['Z:', '/srv/library/media'],
            $this->pathDisplay('client')->clientMountFor('/srv/library/media/Movies/X'),
        );
    }

    public function testClientMountForMatchesTheMountRootItself(): void
    {
        self::assertSame(
            ['Z:', '/srv/library/media'],
            $this->pathDisplay('client')->clientMountFor('/srv/library/media'),
        );
    }

    /**
     * A segment-prefix collision must not count as being under the mount:
     * "/srv/library/mediaXYZ" is a sibling of "/srv/library/media", not a child.
     */
    public function testClientMountForRejectsAPartialSegmentMatch(): void
    {
        self::assertNull($this->pathDisplay('client')->clientMountFor('/srv/library/mediaXYZ/A'));
    }

    public function testClientMountForPrefersTheLongestMatchingMount(): void
    {
        $display = $this->pathDisplay('client', [
            'z:' => '/srv/library',
            'y:' => '/srv/library/media',
        ]);

        self::assertSame(['Y:', '/srv/library/media'], $display->clientMountFor('/srv/library/media/Movies'));
    }

    public function testClientMountForIsNullInServerMode(): void
    {
        self::assertNull($this->pathDisplay('server')->clientMountFor('/srv/library/media/Movies/X'));
    }
}
