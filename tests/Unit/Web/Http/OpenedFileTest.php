<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Platform\HostPlatform;
use App\Web\Http\FileHandoff;
use App\Web\Http\OpenedFile;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A response sends the file it opened and proved, never what its path names later, so a link
 * swapped into the path after the caller checked it sends nothing else.
 */
final class OpenedFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('opened-file');
        file_put_contents($this->folder . '/film.mkv', 'film bytes');
        file_put_contents($this->folder . '/secret', 'secret bytes');
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
    }

    public function testAFileOpensWithItsSize(): void
    {
        $file = OpenedFile::open($this->folder . '/film.mkv', resolved: true);

        self::assertInstanceOf(OpenedFile::class, $file);
        self::assertSame(10, $file->size);
        self::assertNull(OpenedFile::open($this->folder . '/missing.mkv'));
        self::assertNotInstanceOf(OpenedFile::class, OpenedFile::open($this->folder), 'A folder is not a file to send.');
    }

    /** The bytes come from the proved handle, up to a length when one is given. */
    public function testTheContentsOfAFileAreReadFromTheProvedHandle(): void
    {
        self::assertSame('film bytes', OpenedFile::contentsOf($this->folder . '/film.mkv', true));
        self::assertSame('film', OpenedFile::contentsOf($this->folder . '/film.mkv', true, 4));
        self::assertFalse(OpenedFile::contentsOf($this->folder . '/missing.mkv'));
        $this->link($this->folder . '/secret', $this->folder . '/linked.mkv');
        self::assertFalse(OpenedFile::contentsOf($this->folder . '/linked.mkv', true));
        self::assertSame('secret bytes', OpenedFile::contentsOf($this->folder . '/linked.mkv'));
    }

    /** A path the caller resolved holds no link, so one found at its end means it changed. */
    public function testALinkIsRefusedOnlyWhereTheCallerResolvedThePath(): void
    {
        $this->link($this->folder . '/secret', $this->folder . '/linked.mkv');

        self::assertFalse(OpenedFile::open($this->folder . '/linked.mkv', resolved: true));
        self::assertInstanceOf(OpenedFile::class, OpenedFile::open($this->folder . '/linked.mkv'));
        self::assertSame(404, Response::serveFile($this->folder . '/linked.mkv', 'video/x-matroska', resolved: true)->getStatusCode());
    }

    /**
     * The bytes streamed are the file opened when the response was built, even once the path
     * names another file. A Windows file open for reading cannot be renamed over.
     */
    public function testTheBytesSentAreTheFileOpenedNotWhatThePathNamesLater(): void
    {
        if (HostPlatform::current()->isWindows()) {
            self::markTestSkipped('Windows refuses to rename over a file this process holds open.');
        }
        $response = Response::serveFile($this->folder . '/film.mkv', 'video/x-matroska', resolved: true);
        unlink($this->folder . '/film.mkv');
        $this->link($this->folder . '/secret', $this->folder . '/film.mkv');

        // The stream flushes each chunk on, so the buffer keeps what reaches its handler.
        $sent = '';
        ob_start(static function (string $chunk) use (&$sent): string {
            $sent .= $chunk;

            return '';
        });
        $response->send();
        ob_end_flush();

        self::assertSame('film bytes', $sent);
    }

    /**
     * On Linux the hand-off names descriptor 3 of the holder started for the handle PHP proved,
     * and a handle no holder keeps is streamed by PHP.
     */
    public function testTheLinuxHandOffNamesTheHoldersDescriptor(): void
    {
        $file = OpenedFile::open($this->folder . '/film.mkv', resolved: true);
        self::assertInstanceOf(OpenedFile::class, $file);
        $given = null;

        $handoff = FileHandoff::forOpened($file, HostPlatform::Linux, static function ($handle) use (&$given): int {
            $given = $handle;

            return 4242;
        });

        self::assertSame($file->handle, $given, 'The holder keeps the handle PHP proved.');
        self::assertSame('/', $handoff?->root);
        self::assertSame('/proc/4242/fd/3', $handoff->path);
        self::assertNull(FileHandoff::forOpened($file, HostPlatform::Linux, static fn(): ?int => null));
    }

    /** Off Windows a proved handle closes on exec, so a child started meanwhile does not keep it open. */
    public function testAChildDoesNotInheritTheProvedHandle(): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('This host has no /proc.');
        }
        $file = OpenedFile::open($this->folder . '/film.mkv', resolved: true);
        self::assertInstanceOf(OpenedFile::class, $file);
        $plain = fopen($this->folder . '/secret', 'rb');
        self::assertIsResource($plain);

        $listing = (string) shell_exec('ls -l /proc/self/fd/ 2>/dev/null');

        self::assertStringContainsString($this->folder . '/secret', $listing, 'A handle opened without it is inherited, so the listing works.');
        self::assertStringNotContainsString($this->folder . '/film.mkv', $listing);
        fclose($plain);
    }

    /** Elsewhere the server opens the path PHP proved. */
    public function testOtherHostsHandOffThePath(): void
    {
        $file = OpenedFile::open($this->folder . '/film.mkv', resolved: true);
        self::assertInstanceOf(OpenedFile::class, $file);

        self::assertSame(FileHandoff::of($this->folder . '/film.mkv', true)?->path, FileHandoff::forOpened($file, HostPlatform::Windows)?->path);
        self::assertSame(FileHandoff::of($this->folder . '/film.mkv', false)?->path, FileHandoff::forOpened($file, HostPlatform::MacOs)?->path);
    }
}
