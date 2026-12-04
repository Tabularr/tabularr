<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use PHPUnit\Framework\TestCase;

final class MountMapTest extends TestCase
{
    private function map(): MountMap
    {
        return new MountMap([
            'z:' => '/srv/library/media',
            'x:' => '/srv/library/downloads',
        ]);
    }

    public function testMapWindowsToUnixRewritesMappedDrive(): void
    {
        $this->assertSame('/srv/library/media/Show', $this->map()->mapClientToServer('z:\\Show'));
        // Drive-letter match is case-insensitive; back-slashes become forward slashes.
        $this->assertSame('/srv/library/downloads/x', $this->map()->mapClientToServer('X:\\x'));
    }

    public function testMapWindowsToUnixLeavesUnmappedPathsUntouched(): void
    {
        // No mapped drive prefix to returned unchanged, back-slashes preserved.
        $this->assertSame('C:\\Users\\foo', $this->map()->mapClientToServer('C:\\Users\\foo'));
        $this->assertSame('/media/tv', $this->map()->mapClientToServer('/media/tv'));
    }

    public function testMapUnixToWindowsIsInverse(): void
    {
        $this->assertSame('Z:\\Show', $this->map()->mapServerToClient('/srv/library/media/Show'));
        $this->assertSame('X:\\x', $this->map()->mapServerToClient('/srv/library/downloads/x'));
    }

    /**
 * The server to client direction is implemented twice. Here and in
 * `web/assets/js/app/client-paths.js`. So both are pinned against the one
 * fixture. Editing the rule means editing the fixture, which fails the other
 * side's suite until it is brought back in step.
 */
    public function testServerToClientMatchesTheSharedVectors(): void
    {
        $this->assertFixtureVectors('path-display-vectors.json', ClientFilesystem::Windows);
    }

    public function testServerToClientMatchesTheSharedPosixVectors(): void
    {
        $this->assertFixtureVectors('path-display-vectors-posix.json', ClientFilesystem::Posix);
    }

    private function assertFixtureVectors(string $fixtureFile, ClientFilesystem $filesystem): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../Fixtures/' . $fixtureFile),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($fixture);
        self::assertIsArray($fixture['mounts']);
        self::assertIsArray($fixture['cases']);
        self::assertNotSame([], $fixture['cases'], 'an empty vector file would pin nothing');

        /** @var array<string, string> $mounts */
        $mounts = $fixture['mounts'];
        self::assertSame($filesystem->value, $fixture['client_filesystem']);
        $map = new MountMap($mounts, $filesystem);
        /** @var array{why: string, server: string, client: string} $case */
        foreach ($fixture['cases'] as $case) {
            self::assertSame(
                $case['client'],
                $map->mapServerToClient($case['server']),
                $case['why'] . ' (' . $case['server'] . ')',
            );
        }
    }

    public function testServerMountForRejectsPartialSegmentAndPicksLongestRoot(): void
    {
        $map = new MountMap(['y:' => '/srv/library', 'z:' => '/srv/library/media']);
        $this->assertSame(['Z:', '/srv/library/media'], $map->serverMountFor('/srv/library/media/Show'));
        $this->assertSame(['Z:', '/srv/library/media'], $map->serverMountFor('/srv/library/media'));
        $this->assertSame(['Y:', '/srv/library'], $map->serverMountFor('/srv/library/mediaXYZ'));
        $this->assertNull($map->serverMountFor('/srv/other'));
    }

    public function testEmptyMapIsIdentity(): void
    {
        $empty = new MountMap([]);
        $this->assertTrue($empty->isEmpty());
        $this->assertSame('z:\\Show', $empty->mapClientToServer('z:\\Show'));
        $this->assertSame('/srv/library/media/Show', $empty->mapServerToClient('/srv/library/media/Show'));
    }

    public function testPosixClientUsesAbsoluteRootsAndCaseSensitiveMatching(): void
    {
        $map = new MountMap(['/mnt/media' => 'D:/Media'], ClientFilesystem::Posix);

        $this->assertSame('D:/Media/Show', $map->mapClientToServer('/mnt/media/Show'));
        $this->assertSame('/mnt/media/Show', $map->mapServerToClient('D:/Media/Show'));
        $this->assertSame('/MNT/media/Show', $map->mapClientToServer('/MNT/media/Show'));
    }

    public function testWindowsClientAcceptsNestedAndUncRootsCaseInsensitively(): void
    {
        $map = new MountMap([
            'z:/Media'           => '/srv/media',
            '\\\\nas\\downloads' => '/srv/downloads',
        ]);

        $this->assertSame('/srv/media/Show', $map->mapClientToServer('Z:\\MEDIA\\Show'));
        $this->assertSame('/srv/downloads/file.mkv', $map->mapClientToServer('\\\\NAS\\downloads\\file.mkv'));
        $this->assertSame('\\\\nas\\downloads\\file.mkv', $map->mapServerToClient('/srv/downloads/file.mkv'));
    }

    public function testUnmappedDriveDetection(): void
    {
        $this->assertSame('C:', $this->map()->unmappedPrefix('C:\\Users\\foo'));
        $this->assertNull($this->map()->unmappedPrefix('z:\\Show'), 'mapped drive is not "unmapped"');
        $nested = new MountMap(['z:/Media' => '/srv/media']);
        $this->assertNull($nested->unmappedPrefix('Z:\\Media\\Show'), 'a nested root still configures the drive');
        $this->assertNull($this->map()->unmappedPrefix('/media/tv'), 'no drive prefix');
    }

    public function testClientMappingChoosesTheLongestRootAndRejectsPartialSegments(): void
    {
        $map = new MountMap(['z:' => '/broad', 'z:/Media' => '/specific']);
        self::assertSame('/specific/Film', $map->mapClientToServer('Z:/Media/Film'));
        self::assertSame('/broad/MediaExtra/Film', $map->mapClientToServer('Z:/MediaExtra/Film'));
        self::assertSame('z:relative', $map->mapClientToServer('z:relative'));
        self::assertSame(['Z:' => '/broad', 'Z:/Media' => '/specific'], $map->all());
        self::assertSame(ClientFilesystem::Windows, $map->clientFilesystem());
        self::assertNull($map->unmappedPrefix('/folder/C:/Film'));
    }

}
