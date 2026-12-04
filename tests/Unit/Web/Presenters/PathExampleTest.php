<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\ClientFilesystem;
use App\Web\Presenters\PathExample;
use PHPUnit\Framework\TestCase;

/**
 * The Path Translation examples describe the reader's own machines, so their shape
 * has to be derived rather than written down: the copy previously hard-coded one
 * developer's mount (`/srv/library/media/Movies`), which told every Windows install
 * that its server's paths were POSIX.
 */
final class PathExampleTest extends TestCase
{
    public function testTheServerExampleFollowsTheMachineRunningTheApp(): void
    {
        self::assertSame('D:\\Media', PathExample::serverDirectory('\\'));
        self::assertSame('D:\\Media\\Movies', PathExample::serverPath('\\'));

        self::assertSame('/mnt/media', PathExample::serverDirectory('/'));
        self::assertSame('/mnt/media/Movies', PathExample::serverPath('/'));
    }

    /**
     * A field whose example reads better as the thing it is about still takes its
     * root from the host. Only the leaf is the caller's to choose.
     */
    public function testANamedFolderKeepsTheHostShapedRoot(): void
    {
        self::assertSame('D:\\Media\\Videos', PathExample::serverPathTo('Videos', '\\'));
        self::assertSame('/mnt/media/TV', PathExample::serverPathTo('TV', '/'));
    }

    /**
     * The client side is the independent axis. It follows the configured client
     * filesystem, because the browsing machine cannot be observed from the server.
     */
    public function testTheClientExampleFollowsTheConfiguredClientFilesystem(): void
    {
        self::assertSame('Z:', PathExample::clientRoot(ClientFilesystem::Windows));
        self::assertSame('Z:\\Movies', PathExample::clientPath(ClientFilesystem::Windows));

        self::assertSame('/mnt/media', PathExample::clientRoot(ClientFilesystem::Posix));
        self::assertSame('/mnt/media/Movies', PathExample::clientPath(ClientFilesystem::Posix));
    }

    /**
     * Every example is self-consistent about slashes for the same reason real paths
     * are. A mixed example is exactly the thing the display rule exists to remove.
     */
    public function testEveryExampleUsesOneSeparatorStyle(): void
    {
        $examples = [
            PathExample::serverPath('\\'),
            PathExample::serverPath('/'),
            PathExample::clientPath(ClientFilesystem::Windows),
            PathExample::clientPath(ClientFilesystem::Posix),
        ];

        foreach ($examples as $example) {
            self::assertFalse(
                str_contains($example, '\\') && str_contains($example, '/'),
                sprintf('example "%s" mixes separators', $example),
            );
        }
    }
}
